<?php

namespace App\Domain\Counts;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Posting;
use Brick\Math\BigDecimal;
use stdClass;

final class Counts
{
    private readonly Posting $posting;

    /**
     * @param  array<string, stdClass>  $locks
     * @param  array<array-key, mixed>  $pin
     */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly array $locks,
        string $now,
        ?string $reviewer = null,
        private readonly ?array $pin = null,
    ) {
        $this->posting = new Posting($store, $access, $locks, $now, reviewer: $reviewer, pin: $pin);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, int>  $observationIndices
     * @param  array<array-key, mixed>  $baseline
     * @return array<array-key, mixed>
     */
    public function preview(array $input, array $observationIndices, array $baseline): array
    {
        $places = $input['placeIds'];
        ApiError::require(! $this->store->table('count_session')->where('id', $input['id'])->exists(), 'IDENTITY_CONFLICT');
        $this->access->action('count', $places);
        $this->posting->live($places);
        [$observedAt, $explicit] = $this->posting->time($input['observedAt'], $places);
        $rows = $this->previewRows($input, $observationIndices, $baseline);

        return $this->persistPreview($input['id'], $places, $observedAt, $explicit, $rows);
    }

    /** @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    public function visibleBaseline(array $input): array
    {
        // Resolve references at the guarded cutoff before enforcing the time rule.
        $baseline = $this->baseline($input['placeIds'], $this->posting->appliedCutoff($input['observedAt']));
        $keys = array_column([...$baseline, ...$input['observations']], 'key');
        foreach (array_unique(array_filter(array_column($keys, 'unitId'))) as $unit) {
            $this->access->visibleUnit($unit);
        }

        return $baseline;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, int>  $observationIndices
     * @param  array<array-key, mixed>  $rows
     * @param  (callable(stdClass, array<array-key, mixed>, string): void)|null  $subset
     * @return array<array-key, mixed>
     */
    public function previewRows(array $input, array $observationIndices, array $rows, ?callable $subset = null): array
    {
        ApiError::require($input['placeIds'] !== [] && $input['observations'] !== [], 'INVALID_FIELD', '/observations');
        foreach ($input['observations'] as $observation) {
            $key = $observation['key'];
            $identity = Wire::canonical($key);
            $path = '/observations/'.$observationIndices[$identity];
            $item = $this->posting->item($key['itemId'], true);
            if ($subset !== null) {
                $subset($item, $key, $path);
            }
            $this->posting->allocation($item, $key + ['qty' => $observation['qty']], $path, true);
            $baseline = $rows[$identity]['baseline'] ?? '0';
            if ($key['unitId'] !== null && $observation['qty'] !== '0') {
                $this->checkSerialCustody($key, $path);
            }
            $rows[$identity] = [
                'key' => $key, 'baseline' => $baseline, 'observed' => $observation['qty'],
                'reason' => $observation['reason'], 'damageFrom' => $observation['damageFrom'],
            ];
        }

        return $this->ordered($rows);
    }

    /**
     * @param  list<string>  $places
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    public function persistPreview(string $id, array $places, string $observedAt, bool $explicit, array $rows): array
    {
        $scope = array_map(fn ($id) => ['placeId' => $id, 'revision' => $this->locks[$id]->revision], $places);
        $digest = Wire::digest([
            'id' => $id, 'observedAt' => $observedAt, 'explicitBackdate' => $explicit,
            'scope' => $scope, 'rows' => $rows,
        ]);
        $snapshot = $this->store->db->selectOne('SELECT pg_current_snapshot() AS snapshot')->snapshot;
        $this->store->table('count_session')->insert([
            'id' => $id, 'actor_id' => $this->access->actor, 'observed_at' => $observedAt,
            'reviewed_at' => $this->posting->now, 'explicit_backdate' => $explicit,
            'review_snapshot' => $snapshot, 'review_digest' => $digest,
        ]);
        foreach ($scope as $place) {
            $this->store->table('count_scope')->insert([
                'count_id' => $id, 'place_id' => $place['placeId'], 'place_revision' => $place['revision'],
            ]);
        }
        foreach ($rows as $index => $row) {
            $key = $row['key'];
            $this->store->table('count_row')->insert([
                'count_id' => $id, 'place_id' => $key['placeId'], 'row_no' => $index + 1,
                'item_id' => $key['itemId'], 'lot_id' => $key['lotId'], 'tracked_unit_id' => $key['unitId'],
                'condition' => $key['condition'], 'baseline' => $row['baseline'], 'observed' => $row['observed'],
                'reason' => $row['reason'], 'damage_from' => Wire::canonical($row['damageFrom']),
            ]);
        }

        return ['id' => $id, 'reviewDigest' => $digest, 'observedAt' => $observedAt, 'rows' => $rows];
    }

    /**
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function baseline(array $places, string $observed): array
    {
        $rows = [];
        $quantities = $this->store->table('holding as h')->join('stock_delta as d', 'd.holding_id', '=', 'h.id')
            ->whereIn('h.place_id', $places)->where('d.effective_at', '<=', $observed)
            ->selectRaw('h.*, sum(d.qty) AS baseline')->groupBy('h.id')->get();
        foreach ($quantities as $holding) {
            $key = Store::key($holding);
            $rows[Wire::canonical($key)] = [
                'key' => $key, 'baseline' => Wire::decimal($holding->baseline), 'observed' => null,
                'reason' => null, 'damageFrom' => [],
            ];
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private function ordered(array $rows): array
    {
        usort($rows, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));

        return $rows;
    }

    /** @param array<array-key, mixed> $key */
    private function checkSerialCustody(array $key, ?string $field = null): void
    {
        $unit = $key['unitId'];
        $current = $this->store->table('holding')->where('tracked_unit_id', $unit)->where('qty', '>', 0)->first();
        if ($current !== null) {
            ApiError::require(Store::key($current) == $key, 'DEPENDENCY', $field);

            return;
        }
        ApiError::require(! $this->store->table('allocation')->where('tracked_unit_id', $unit)->exists(), 'DEPENDENCY', $field);
    }

    /** @return array<array-key, mixed> */
    public function review(string $id): array
    {
        $session = $this->store->table('count_session')->where('id', $id)->first();
        ApiError::require($session !== null && $session->actor_id === $this->access->actor, 'NOT_FOUND');
        foreach ($this->store->table('count_scope')->where('count_id', $id)->pluck('place_id') as $place) {
            $this->access->visiblePlace($place);
        }
        $rows = [];
        foreach ($this->store->table('count_row')->where('count_id', $id)->orderBy('row_no')->get() as $row) {
            $this->access->visibleCatalogReference($row->item_id);
            $rows[] = [
                'key' => Store::key($row), 'baseline' => Wire::decimal($row->baseline),
                'observed' => $row->observed === null ? null : Wire::decimal($row->observed),
                'reason' => $row->reason, 'damageFrom' => json_decode($row->damage_from, true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        return ['id' => $id, 'reviewDigest' => $session->review_digest, 'observedAt' => Wire::instant($session->observed_at), 'rows' => $rows];
    }

    public function confirm(string $id, string $digest): string
    {
        $session = $this->store->table('count_session')->where('id', $id)->first();
        ApiError::require($session !== null && $session->actor_id === $this->access->actor, 'NOT_FOUND');
        $places = self::requireCurrentReview($this->store, $session, $this->locks, $digest);
        $observedAt = Wire::instant($session->observed_at);
        $baseline = $this->baseline($places, $observedAt);
        $this->access->action('count', $places);
        $rows = [];
        foreach ($this->store->table('count_row')->where('count_id', $id)->orderBy('row_no')->get() as $row) {
            $rows[] = [
                'key' => Store::key($row), 'baseline' => Wire::decimal($row->baseline),
                'observed' => $row->observed === null ? null : Wire::decimal($row->observed),
                'damageFrom' => json_decode($row->damage_from, true, 512, JSON_THROW_ON_ERROR),
            ];
        }
        $lines = $this->confirmationLines($rows, $baseline, $places, $observedAt, $session->explicit_backdate);
        $event = $this->posting->count(['id' => $id, 'observedAt' => $observedAt, 'reviewDigest' => $digest], $places, $lines);
        $this->store->table('count_session')->where('id', $id)->update(['event_id' => $event]);

        return $event;
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @param  array<array-key, mixed>  $baseline
     * @param  list<string>  $places
     * @param  array<string, int>  $observationIndices
     * @return array<array-key, mixed>
     */
    public function confirmationLines(array $rows, array $baseline, array $places, string $observedAt, bool $explicit, array $observationIndices = [], bool $checkPolicy = true): array
    {
        $lines = [];
        $deltas = [];
        $serialObservations = [];
        foreach ($rows as $index => $row) {
            $key = $row['key'];
            $identity = Wire::canonical($key);
            $index = $observationIndices[$identity] ?? $index;
            ApiError::require($row['baseline'] === ($baseline[$identity]['baseline'] ?? '0'), 'REVIEW_REQUIRED');
            unset($baseline[$identity]);
            if ($key['unitId'] !== null && $row['observed'] !== null && $row['observed'] !== '0') {
                $serialObservations[] = $key;
            }
            $damage = $row['damageFrom'];
            $delta = $row['observed'] === null ? BigDecimal::zero() : BigDecimal::of($row['observed'])->minus($row['baseline']);
            if (! $delta->isZero()) {
                $deltas[] = ['key' => $key, 'qty' => $delta, 'damage' => $damage, 'index' => $index];
            } else {
                ApiError::require($damage === [], 'ALLOCATION_MISMATCH', '/observations/'.$index.'/damageFrom');
            }
        }
        ApiError::require($baseline === [], 'REVIEW_REQUIRED');
        if ($checkPolicy) {
            if ($deltas !== []) {
                $this->access->action('adjust', $places, $this->pin !== null);
            }
            $this->posting->live($places);
            ApiError::require($observedAt <= $this->posting->now, 'INVALID_TIME');
            if ($explicit) {
                $this->access->action('backdate', $places);
            }
            $this->posting->boundary($places, $observedAt);
        }
        foreach ($serialObservations as $key) {
            $this->checkSerialCustody($key);
        }
        foreach ($deltas as $delta) {
            $lines[] = $this->posting->adjustment($delta['key'], $delta['qty'], $delta['damage'], 'count', '/observations/'.$delta['index']);
        }

        return $lines;
    }

    /**
     * @param  array<string, stdClass>  $locks
     * @return list<string>
     */
    public static function requireCurrentReview(Store $store, stdClass $session, array $locks, string $digest): array
    {
        ApiError::require(self::countIsPending($store, $session), 'STALE_VERSION');
        $scope = $store->table('count_scope')->where('count_id', $session->id)->orderBy('place_id')->get();
        foreach ($scope as $place) {
            ApiError::require($locks[$place->place_id]->revision === $place->place_revision, 'REVIEW_REQUIRED');
        }
        ApiError::require(hash_equals($session->review_digest, $digest), 'REVIEW_REQUIRED', '/reviewDigest');

        return $scope->pluck('place_id')->all();
    }

    public static function countIsPending(Store $store, stdClass $count): bool
    {
        return $count->event_id === null && ! $store->table('count_scope as pending')
            ->join('count_scope as newer', 'newer.place_id', '=', 'pending.place_id')
            ->join('count_session as confirmed', 'confirmed.id', '=', 'newer.count_id')
            ->where('pending.count_id', $count->id)->whereNotNull('confirmed.event_id')
            ->whereColumn('newer.place_revision', '>=', 'pending.place_revision')
            ->where('confirmed.observed_at', '>=', $count->observed_at)->exists();
    }
}
