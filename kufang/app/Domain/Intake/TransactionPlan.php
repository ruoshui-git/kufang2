<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Counts\Counts;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Ledger;
use App\Domain\Stock\Posting;
use stdClass;

final class TransactionPlan
{
    /** @var array<array-key, mixed> */
    private array $evaluated = [];

    /** @var list<array{rank:int,error:ApiError}> */
    private array $errors = [];

    /** @var array<string, true> */
    private array $blockedPlaces = [];

    /** @var array<string, true> */
    private array $verifiedLots = [];

    /** @var array<string, array<array-key, mixed>> */
    private array $basis;

    private TransactionStock $stock;

    /** @param array<string, stdClass> $locks */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly IntakeInput $input,
        private array $locks,
        private readonly string $now,
    ) {
        $this->stock = new TransactionStock($store);
        $this->basis = array_column($input->plan['placeBasis'], null, 'placeId');
        foreach ($input->plan['catalog'] as $row) {
            if ($row['entity'] === 'lot' && $row['operation'] === 'verify') {
                $this->verifiedLots[$row['id']] = true;
            }
        }
    }

    public static function guardCounts(Store $store, IntakeInput $input): void
    {
        $ids = array_column(array_filter($input->plan['operations'], static fn ($row) => $row['kind'] === 'recount'), 'id');
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            $store->guard('count', $id);
        }
    }

    /** @param array<array-key, mixed> $row */
    public static function requireBasis(Access $access, array $row): void
    {
        $place = $access->places[$row['placeId'] ?? $row['roomId']];
        if (isset($row['placeId'])) {
            ApiError::require($place->room_id === $row['roomId'], 'STALE_VERSION');
        } else {
            ApiError::require($place->kind === 'room', 'STALE_VERSION');
        }
        ApiError::require($place->revision === $row['expectedRevision'], 'STALE_VERSION');
    }

    public function evaluate(): void
    {
        $revision = [];
        foreach ($this->input->plan['operations'] as $index => $operation) {
            $id = $operation['id'];
            $places = $this->input->operationDetails[$id]['places'];
            $rank = 7;
            $errorCount = count($this->errors);
            $this->evaluated[$id] = ['id' => $id, 'basisDigest' => null, 'review' => null];
            try {
                $prepared = $this->prepare($operation, $index, $rank);
                if (array_intersect_key(array_fill_keys($places, true), $this->blockedPlaces) !== []) {
                    continue;
                }
                $this->evaluated[$id] = $prepared;
                foreach (array_unique([...$places, ...array_column($prepared['review']['scope'], 'roomId')]) as $place) {
                    $revision[$place] ??= $this->locks[$place]->revision;
                    ApiError::require($revision[$place] < 2147483647, 'STALE_VERSION');
                    $revision[$place]++;
                }
                if (count($this->errors) === $errorCount) {
                    $this->stock->advance($prepared['legs'], $prepared['effective'], $prepared['review']['effects']['countBoundary']);
                }
            } catch (ApiError $error) {
                if ($error->error === 'NOT_FOUND' || $error->error === 'LIMIT') {
                    throw $error;
                }
                $this->error($error->error === 'STALE_VERSION' ? 5 : $rank, $error, $index);
            } finally {
                if (count($this->errors) !== $errorCount || $this->evaluated[$id]['basisDigest'] === null) {
                    $this->blockedPlaces += array_fill_keys($places, true);
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $operation
     * @return array<array-key, mixed>
     */
    private function prepare(array $operation, int $index, int &$rank): array
    {
        ['id' => $id, 'kind' => $kind, 'input' => $native] = $operation;
        $count = $kind === 'recount';
        $kind = match ($kind) {
            'recount' => 'count',
            'lot_issue' => 'issue',
            default => 'transfer',
        };
        $details = $this->input->operationDetails[$id];
        $places = $details['places'];
        $posting = new Posting($this->store, $this->access, $this->locks, $this->now, $details['damage']);
        $counts = new Counts($this->store, $this->access, $this->locks, $this->now);
        $time = $native[$count ? 'observedAt' : 'effectiveAt'];
        $baseline = $count ? $this->stock->baseline($counts, $places, min($time ?? $this->now, $this->now)) : [];
        try {
            if ($count) {
                $this->access->action('count', $places);
                if (array_any($native['observations'], static fn ($row) => $row['qty']
                    !== ($baseline[Wire::canonical($row['key'])]['baseline'] ?? '0'))) {
                    $this->access->action('adjust', $places);
                }
            } else {
                $posting->authorizeBasic($kind, $native, $places);
            }
        } catch (ApiError $error) {
            $this->error(6, $error, $index);
        }
        $posting->live($places);
        $rank = 8;
        [$effective, $explicit] = $posting->time($time, $places, false);
        try {
            $posting->authorizeBackdate($time, $places);
        } catch (ApiError $error) {
            $this->error($rank, $error, $index);
        }
        $rank = 9;
        $posting->boundary($places, $effective);
        $this->stock->boundary($places, $effective);

        $rank = 10;
        $rows = [];
        if ($count) {
            $submitted = $details['observations'];
            $observations = $native['observations'];
            usort($observations, static fn ($a, $b) => $submitted[Wire::canonical($a['key'])] <=> $submitted[Wire::canonical($b['key'])]);
            $rows = $counts->previewRows(array_replace($native, ['observations' => $observations]), $submitted, $baseline,
                $this->untracked(...));
            $lines = $counts->confirmationLines($rows, $baseline, $places, $effective, $explicit, $submitted, false);
            $posting->ledger->validateDamageAmounts($lines, $kind);
        } else {
            $posting->basicReferences($kind, $native, $places);
            $lines = $posting->basicLines($kind, $native, $effective, $kind === 'issue' ? $this->lot(...) : $this->untracked(...));
        }
        $rank = 12;
        $expired = $posting->checkExpiry($lines, $kind, $effective, true);
        [$legs] = Ledger::effects($lines);
        $rank = 13;
        $damage = $this->stock->damageSources($posting->ledger, $legs, $effective);
        $rank = 14;
        $holdings = $this->stock->gross($legs, $kind);
        $rank = 15;
        $this->stock->prefixes($posting->ledger, $holdings, $legs, $kind, $effective, $this->now);

        $review = [
            'scope' => array_map(fn ($place) => $this->basis[$place], $places),
            'time' => ['effectiveAt' => $time === null ? null : $effective, 'explicitBackdate' => $explicit],
            'before' => [
                'holdings' => $this->stock->before($count ? array_column($rows, 'key') : array_column($legs, 'key'),
                    $count ? $baseline + array_fill_keys(
                        array_map(static fn ($row) => Wire::canonical($row['key']), $rows), ['baseline' => '0']) : []),
                'damageSources' => $damage, 'countRows' => $rows,
            ],
            'effects' => [
                'legs' => array_map(static fn ($leg) => ['key' => $leg['key'], 'delta' => $leg['qty'],
                    'damageFrom' => $leg['damage'], 'factor' => $lines[$leg['line'] - 1]['factor']], $legs),
                'countBoundary' => $count ? $places : [], 'expiredLotIds' => $expired,
            ],
        ];
        $basisDigest = Wire::digest(['id' => $id, 'kind' => $operation['kind'], 'input' => $native] + $review);

        return compact('id', 'basisDigest', 'review', 'effective', 'explicit', 'legs');
    }

    /** @param array<array-key, mixed> $allocation */
    private function untracked(stdClass $item, array $allocation, string $path): void
    {
        ApiError::require($item->tracking === 'none' && $allocation['lotId'] === null && $allocation['unitId'] === null,
            'ALLOCATION_MISMATCH', $path);
    }

    /** @param array<array-key, mixed> $allocation */
    private function lot(stdClass $item, array $allocation, string $path): void
    {
        $lot = $allocation['lotId'];
        ApiError::require($item->tracking === 'lot' && $lot !== null && $allocation['unitId'] === null
            && $this->store->lot($lot)?->item_id === $item->id, 'ALLOCATION_MISMATCH', $path);
        ApiError::require(isset($this->verifiedLots[$lot]), 'INVALID_FIELD', $path.'/lotId');
    }

    private function error(int $rank, ApiError $error, int $index): void
    {
        $field = $error->field === null ? null : $this->input->base.'/operations/'.$index.'/input'.$error->field;
        $this->errors[] = ['rank' => $rank, 'error' => new ApiError($error->error, $field)];
    }

    /** @return array<array-key, mixed> */
    public function previews(): array
    {
        return array_map(static fn ($row) => array_intersect_key($row, array_flip(['id', 'basisDigest', 'review'])), array_values($this->evaluated));
    }

    public function computable(): bool
    {
        return array_all($this->evaluated, static fn ($row) => $row['basisDigest'] !== null);
    }

    public function matchingBasis(): bool
    {
        return array_all($this->input->plan['operations'], fn ($row) => $row['basisDigest'] !== null
            && $row['basisDigest'] === $this->evaluated[$row['id']]['basisDigest']);
    }

    /** @return list<ApiError> */
    public function basisErrors(): array
    {
        $errors = [];
        foreach ($this->input->plan['operations'] as $index => $row) {
            $actual = $this->evaluated[$row['id']]['basisDigest'];
            if ($actual !== null && $row['basisDigest'] !== null && $row['basisDigest'] !== $actual) {
                $errors[] = new ApiError('REVIEW_REQUIRED', $this->input->base.'/operations/'.$index.'/basisDigest');
            }
        }

        return $errors;
    }

    /** @return list<array{rank:int,error:ApiError}> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @param array<array-key, mixed> $observations
     * @return array<array-key, mixed>
     */
    public function publish(array $observations): array
    {
        $identity = ['plan_id' => $this->input->plan['planId'], 'version' => $this->input->plan['version']];
        $results = [];
        $byKey = [];
        foreach ($this->input->plan['observations'] as $row) {
            foreach ($row['reviewedTargets'] as $key) {
                $byKey[Wire::canonical($key)][$row['id']] = $observations[$row['id']]['revision'];
            }
        }
        foreach ($this->input->plan['operations'] as $index => $operation) {
            ['id' => $id, 'kind' => $kind, 'input' => $native, 'basisDigest' => $basisDigest] = $operation;
            $details = $this->input->operationDetails[$id];
            $placeIds = $details['places'];
            $this->stock = new TransactionStock($this->store);
            $rank = 7;
            $prepared = $this->prepare($operation, $index, $rank);
            ApiError::require($prepared['basisDigest'] === $basisDigest, 'REVIEW_REQUIRED',
                $this->input->base.'/operations/'.$index.'/basisDigest');
            $effectiveAt = $prepared['effective'];
            $countId = null;
            if ($kind === 'recount') {
                $countId = $id;
                $counts = new Counts($this->store, $this->access, $this->locks, $this->now);
                $review = $counts->persistPreview($id, $placeIds, $effectiveAt, $prepared['explicit'], $prepared['review']['before']['countRows']);
                $eventId = $counts->confirm($id, $review['reviewDigest']);
            } else {
                $posting = new Posting($this->store, $this->access, $this->locks, $this->now, $details['damage']);
                $eventId = $posting->basic($kind === 'lot_issue' ? 'issue' : $kind, $native, $placeIds);
            }
            $coordinate = $identity + ['operation_id' => $id];
            $this->store->table('intake_operation')->insert($coordinate + [
                'ordinal' => $index + 1, 'kind' => $kind, 'event_id' => $eventId, 'count_id' => $countId,
                'basis_digest' => $basisDigest, 'review' => Wire::canonical($prepared['review']),
            ]);
            $linked = [];
            foreach (TransactionInput::keys($operation) as $key) {
                $linked += $byKey[Wire::canonical($key)] ?? [];
            }
            foreach ($linked as $observation => $revision) {
                $this->store->table('intake_operation_observation')->insert($coordinate + [
                    'observation_id' => $observation, 'observation_revision' => $revision,
                ]);
            }
            $results[] = compact('id', 'kind', 'eventId', 'effectiveAt', 'placeIds', 'countId', 'basisDigest');
            foreach (array_unique([...$placeIds, ...array_column($prepared['review']['scope'], 'roomId')]) as $place) {
                $this->locks[$place]->revision++;
            }
        }

        return $results;
    }
}
