<?php

namespace App;

use Brick\Math\BigDecimal;
use stdClass;

final class Workflows
{
    private readonly Posting $posting;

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

    public function preview(array $input, array $observationIndices): array
    {
        $places = $input['placeIds'];
        ApiError::require(! $this->store->table('count_session')->where('id', $input['id'])->exists(), 'IDENTITY_CONFLICT');
        $this->access->action('count', $places);
        $this->posting->live($places);
        [$observedAt, $explicit] = $this->posting->time($input['observedAt'], $places);
        ApiError::require($places !== [] && $input['observations'] !== [], 'INVALID_FIELD', '/observations');
        $rows = $this->baseline($places, $observedAt);
        foreach ($input['observations'] as $observation) {
            $key = $observation['key'];
            $identity = Wire::canonical($key);
            $path = '/observations/'.$observationIndices[$identity];
            $this->posting->allocation($this->posting->item($key['itemId'], true), $key + ['qty' => $observation['qty']], $path, true);
            $baseline = $rows[$identity]['baseline'] ?? '0';
            if ($key['unitId'] !== null && $observation['qty'] !== '0') {
                $this->checkSerialCustody($key, $path);
            }
            $rows[$identity] = [
                'key' => $key, 'baseline' => $baseline, 'observed' => $observation['qty'],
                'reason' => $observation['reason'], 'damageFrom' => $observation['damageFrom'],
            ];
        }
        $rows = $this->ordered($rows);
        $scope = array_map(fn ($id) => ['placeId' => $id, 'revision' => $this->locks[$id]->revision], $places);
        $digest = Wire::digest([
            'id' => $input['id'], 'observedAt' => $observedAt, 'explicitBackdate' => $explicit,
            'scope' => $scope, 'rows' => $rows,
        ]);
        $snapshot = $this->store->db->selectOne('SELECT pg_current_snapshot() AS snapshot')->snapshot;
        $this->store->table('count_session')->insert([
            'id' => $input['id'], 'actor_id' => $this->access->actor, 'observed_at' => $observedAt,
            'reviewed_at' => $this->posting->now, 'explicit_backdate' => $explicit,
            'review_snapshot' => $snapshot, 'review_digest' => $digest,
        ]);
        foreach ($scope as $place) {
            $this->store->table('count_scope')->insert([
                'count_id' => $input['id'], 'place_id' => $place['placeId'], 'place_revision' => $place['revision'],
            ]);
        }
        foreach ($rows as $index => $row) {
            $key = $row['key'];
            $this->store->table('count_row')->insert([
                'count_id' => $input['id'], 'place_id' => $key['placeId'], 'row_no' => $index + 1,
                'item_id' => $key['itemId'], 'lot_id' => $key['lotId'], 'tracked_unit_id' => $key['unitId'],
                'condition' => $key['condition'], 'baseline' => $row['baseline'], 'observed' => $row['observed'],
                'reason' => $row['reason'], 'damage_from' => Wire::canonical($row['damageFrom']),
            ]);
        }

        return ['id' => $input['id'], 'reviewDigest' => $digest, 'observedAt' => $observedAt, 'rows' => $rows];
    }

    private function baseline(array $places, string $observed): array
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

    private function ordered(array $rows): array
    {
        usort($rows, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));

        return $rows;
    }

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
        if ($this->pin === null) {
            ApiError::require(self::countIsPending($this->store, $session), 'STALE_VERSION');
        } else {
            ApiError::require($session->event_id === null && hash_equals($session->review_digest, $digest), 'REVIEW_REQUIRED');
        }
        $scope = $this->store->table('count_scope')->where('count_id', $id)->orderBy('place_id')->get();
        $places = $scope->pluck('place_id')->all();
        foreach ($scope as $place) {
            ApiError::require($this->locks[$place->place_id]->revision === $place->place_revision, 'REVIEW_REQUIRED');
        }
        ApiError::require(hash_equals($session->review_digest, $digest), 'REVIEW_REQUIRED', '/reviewDigest');
        $observedAt = Wire::instant($session->observed_at);
        $baseline = $this->baseline($places, $observedAt);
        $this->access->action('count', $places);
        $lines = [];
        $deltas = [];
        $serialObservations = [];
        foreach ($this->store->table('count_row')->where('count_id', $id)->orderBy('row_no')->get() as $index => $row) {
            $key = Store::key($row);
            $identity = Wire::canonical($key);
            ApiError::require(Wire::decimal($row->baseline) === ($baseline[$identity]['baseline'] ?? '0'), 'REVIEW_REQUIRED');
            unset($baseline[$identity]);
            if ($key['unitId'] !== null && $row->observed !== null && Wire::decimal($row->observed) !== '0') {
                $serialObservations[] = $key;
            }
            $damage = json_decode($row->damage_from, true, 512, JSON_THROW_ON_ERROR);
            $delta = $row->observed === null ? BigDecimal::zero() : BigDecimal::of($row->observed)->minus($row->baseline);
            if (! $delta->isZero()) {
                $deltas[] = ['key' => $key, 'qty' => $delta, 'damage' => $damage, 'index' => $index];
            } else {
                ApiError::require($damage === [], 'ALLOCATION_MISMATCH', '/observations/'.$index.'/damageFrom');
            }
        }
        ApiError::require($baseline === [], 'REVIEW_REQUIRED');
        if ($deltas !== []) {
            $this->access->action('adjust', $places, $this->pin !== null);
        }
        $this->posting->live($places);
        ApiError::require($observedAt <= $this->posting->now, 'INVALID_TIME');
        if ($session->explicit_backdate) {
            $this->access->action('backdate', $places);
        }
        $this->posting->boundary($places, $observedAt);
        foreach ($serialObservations as $key) {
            $this->checkSerialCustody($key);
        }
        foreach ($deltas as $delta) {
            $lines[] = $this->posting->adjustment($delta['key'], $delta['qty'], $delta['damage'], 'count', '/observations/'.$delta['index']);
        }
        $event = $this->posting->count(['id' => $id, 'observedAt' => $observedAt, 'reviewDigest' => $digest], $places, $lines);
        $this->store->table('count_session')->where('id', $id)->update(['event_id' => $event]);

        return $event;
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

    private function room(string $id, int $expected, array $places): stdClass
    {
        $room = $this->locks[$id];
        ApiError::require($room->revision === $expected && $expected < 2147483647, 'STALE_VERSION');
        $this->access->action('commission', array_values(array_unique([$id, ...$places])));
        ApiError::require($room->kind === 'room' && $this->posting->active($id), 'PLACE_INELIGIBLE');
        ApiError::require($room->phase === 'commissioning', 'ROOM_PHASE');

        return $room;
    }

    public function opening(array $input, array $places, array $submittedIndices): array
    {
        $id = $input['roomId'];
        $room = $this->room($id, $input['expectedRevision'], $places);
        foreach ($places as $place) {
            ApiError::require($this->posting->active($place) && $this->locks[$place]->room_id === $id, 'PLACE_INELIGIBLE');
        }
        $eventHistory = $this->store->table('event_place as ep')->join('event as e', 'e.id', '=', 'ep.event_id')
            ->whereIn('ep.place_id', $places)->where('e.kind', '!=', 'opening')->exists();
        $stockHistory = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->join('event as e', 'e.id', '=', 'd.event_id')
            ->whereIn('h.place_id', $places)->where('e.kind', '!=', 'opening')->exists();
        $loans = $this->store->table('loan_allocation')->whereIn('source_place_id', $places)->exists();
        $counts = $this->store->table('count_scope as s')->join('count_session as c', 'c.id', '=', 's.count_id')
            ->whereIn('s.place_id', $places)->whereNotNull('c.event_id')->exists();
        ApiError::require(! ($eventHistory || $stockHistory || $loans || $counts), 'ROOM_PHASE');
        $before = [];
        foreach ($this->store->table('holding')->whereIn('place_id', $places)->where('qty', '>', 0)->get() as $row) {
            $key = Store::key($row);
            $before[Wire::canonical($key)] = ['key' => $key, 'qty' => Wire::decimal($row->qty)];
        }
        $after = [];
        foreach ($input['targets'] as $row) {
            $key = $row['key'];
            ApiError::require(in_array($key['placeId'], $places, true), 'PLACE_INELIGIBLE');
            $identity = Wire::canonical($key);
            $this->posting->allocation($this->posting->item($key['itemId']), $key + ['qty' => $row['qty']], '/targets/'.$submittedIndices[$identity], true);
            if ($row['qty'] !== '0') {
                $after[$identity] = $row;
            }
        }
        $lines = [];
        foreach ($this->ordered($before + $after) as $row) {
            $key = $row['key'];
            $identity = Wire::canonical($key);
            $delta = BigDecimal::of($after[$identity]['qty'] ?? 0)->minus($before[$identity]['qty'] ?? 0);
            if ($delta->isZero()) {
                continue;
            }
            $damage = $key['condition'] === 'damaged' && $delta->isNegative() ? $this->oldest($key, $delta->negated()) : [];
            $path = isset($submittedIndices[$identity]) ? '/targets/'.$submittedIndices[$identity] : '/targets';
            $lines[] = $this->posting->adjustment($key, $delta, $damage, 'opening', $path);
        }
        $event = $this->posting->opening($places, $lines, [
            'room_id' => $id, 'basis_revision' => $room->revision,
            'before_rows' => Wire::canonical($this->ordered($before)), 'target_rows' => Wire::canonical($this->ordered($after)),
        ]);

        return ['roomId' => $id, 'revision' => $room->revision + 1, 'eventId' => $event, 'effectiveAt' => $this->posting->now];
    }

    private function oldest(array $key, BigDecimal $qty): array
    {
        $id = $this->store->holding($key)->value('id');
        $arrivals = $this->store->table('stock_delta as d')->where('d.holding_id', $id)->where('d.qty', '>', 0)
            ->where('d.effective_at', '<=', $this->posting->now)
            ->whereNotExists($this->store->table('damage_use as u')->whereColumn('u.effect_id', 'd.id')->where('u.qty', '<', 0))
            ->orderBy('d.effective_at')->orderBy('d.event_id')->orderBy('d.id')->get();
        $uses = [];
        foreach ($arrivals as $arrival) {
            $consumed = $this->store->table('damage_use')->where('arrival_id', $arrival->id)->sum('qty');
            $available = BigDecimal::of($arrival->qty)->minus($consumed);
            $take = $qty->isLessThan($available) ? $qty : $available;
            if ($take->isPositive()) {
                $uses[] = ['deltaId' => (string) $arrival->id, 'qty' => Wire::decimal($take)];
                $qty = $qty->minus($take);
            }
            if ($qty->isZero()) {
                break;
            }
        }
        ApiError::require($qty->isZero(), 'DEPENDENCY');

        return $uses;
    }

    public function goLive(string $id, int $expected, array $places): array
    {
        $this->room($id, $expected, $places);
        $review = $this->store->table('opening_revision as o')->join('event as e', 'e.id', '=', 'o.event_id')
            ->where('o.room_id', $id)->orderByDesc('o.event_id')->first(['e.effective_at']);
        ApiError::require($review !== null, 'ROOM_PHASE');
        ApiError::require(Wire::instant($review->effective_at) <= $this->posting->now, 'INVALID_TIME');
        $this->store->table('place')->where('id', $id)->update(['phase' => 'live', 'live_at' => $this->posting->now, 'revision' => $expected + 1]);
        (new Catalog($this->store, $this->access))->bump(array_values(array_diff($places, [$id])), $this->locks);
        $this->store->audit($this->access->actor, $this->posting->now, 'place', $id, 'go_live', ['revision' => $expected + 1]);

        return ['id' => $id, 'revision' => $expected + 1, 'phase' => 'live', 'liveAt' => $this->posting->now];
    }
}
