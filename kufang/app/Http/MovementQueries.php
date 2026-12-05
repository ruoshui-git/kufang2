<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Approvals\ApprovalQueries;
use App\Domain\Commissioning\GoLiveQueries;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\DamageArrivals;
use App\Domain\Stock\MovementDisplay;
use App\Domain\Stock\Posting;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class MovementQueries
{
    /**
     * @param  array<string, string>  $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $page = ['limit' => 'pageLimit', 'cursor' => '?text'];
        $query = InventoryQueries::query($request);
        $query['limit'] ??= '50';

        return match ($command) {
            'GET /damage/pending' => (new DamageArrivals($store, $access, $now))->page(
                Wire::normalize((object) $query, $page + ['placeId' => '?uuid', 'itemId' => '?uuid']),
            ),
            'GET /approvals' => (new ApprovalQueries($store, $access))->page(Wire::normalize((object) $query, $page)),
            'GET /rooms/{id}/go-live-status' => (new GoLiveQueries($store, $access))->status($target['id']),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @return array<string, mixed> */
    public static function starter(Store $store, Access $access, Request $request, string $kind, string $now): array
    {
        $query = InventoryQueries::query($request);
        $action = Wire::normalize($query['action'] ?? null, '?damage|repair|loss|dispose', '/action');
        $operation = $kind === 'damage' ? ($action ?? 'damage') : $kind;
        $kind = in_array($operation, ['loss', 'dispose'], true) ? 'issue' : $operation;
        $input = ['effectiveAt' => null, 'lines' => []];
        if ($kind === 'issue') {
            $input['purpose'] = $kind === $operation ? 'distribution' : $operation;
        }
        $requested = $query['arrival'] ?? null;
        if ($requested !== null) {
            ApiError::require(is_string($requested) && in_array($operation, ['repair', 'loss', 'dispose'], true), 'INVALID_FIELD', '/arrival');
            $ids = Wire::normalize(explode(',', $requested), ['list', 'event', 100], '/arrival');
            ApiError::require(count(array_unique($ids)) === count($ids), 'INVALID_FIELD', '/arrival');
            $arrivals = array_column((new DamageArrivals($store, $access, $now))->rows(arrivals: $ids), null, 'arrivalDeltaId');
            foreach ($ids as $id) {
                $row = $arrivals[$id] ?? null;
                ApiError::require($row !== null, 'NOT_FOUND');
                $key = $row['key'];
                $place = $key['placeId'];
                $capability = Posting::operation($kind, $input['purpose'] ?? $kind);
                $access->action($capability, [$place], $kind === 'issue');
                $allocation = [
                    'lotId' => $key['lotId'], 'unitId' => $key['unitId'], 'qty' => $row['remaining'],
                    'damageFrom' => [['deltaId' => $id, 'qty' => $row['remaining']]],
                ];
                $input['lines'][] = [
                    'itemId' => $key['itemId'], 'entryUnit' => $row['baseUnit'], 'qty' => $row['remaining'], 'allocations' => [$allocation],
                    'from' => $place,
                ] + ($kind === 'repair' ? ['to' => $place] : ['condition' => 'damaged']);
            }
        }
        $options = self::editorOptions($store, $access, $kind, $input);
        ApiError::require($options['places'] !== [], 'FORBIDDEN');

        return [
            'initial' => ['id' => (string) Str::uuid(), 'kind' => $kind, 'input' => $input],
            'movementOptions' => $options,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    public static function editorOptions(Store $store, Access $access, string $kind, array $input): array
    {
        $operation = Posting::operation($kind, $input['purpose'] ?? $kind);
        $approval = in_array($operation, ['adjust', 'dispose'], true);
        $places = self::places($store, $access, [$operation], $approval);
        $keys = [];
        $itemIds = [];
        foreach ($input['lines'] as $line) {
            $itemIds[] = $line['itemId'];
            foreach ($line['allocations'] as $allocation) {
                foreach (array_unique(array_filter([$line['from'] ?? null, $line['to'] ?? null])) as $place) {
                    $keys[] = ['placeId' => $place, 'itemId' => $line['itemId'], 'lotId' => $allocation['lotId'], 'unitId' => $allocation['unitId']];
                }
            }
        }

        return [
            'places' => $places,
            'display' => MovementDisplay::forKeys($store, $access, $keys),
            'lotExpiries' => (object) $store->table('lot_revision')
                ->whereIn('lot_id', array_unique(array_filter(array_column($keys, 'lotId'))))
                ->orderBy('revision')->pluck('expiry_last', 'lot_id')->all(),
            'conversions' => (object) $store->table('conversion')->whereIn('item_id', $itemIds)->get()
                ->groupBy('item_id')->map(static fn ($rows) => $rows->map(static fn ($row) => [
                    'entryUnit' => $row->entry_unit, 'factor' => Wire::decimal($row->factor),
                ])->all())->all(),
            'unitScales' => $access->mode('catalog_read') === 'direct'
                ? (object) $store->table('unit')->pluck('quantity_scale', 'code')->all() : (object) [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function damageOptions(Store $store, Access $access, array $rows): array
    {
        $keys = array_column($rows, 'key');
        $actions = [];
        foreach (array_unique(array_column($keys, 'placeId')) as $place) {
            $actions[$place] = self::damageActions($access, $place);
        }
        $places = self::places($store, $access, []);
        $available = [];
        foreach ($places as $place) {
            array_push($available, ...self::damageActions($access, $place['id']));
        }

        return [
            'display' => MovementDisplay::forKeys($store, $access, $keys), 'actions' => (object) $actions,
            'places' => $places, 'available' => array_values(array_unique($available)),
        ];
    }

    /** @return list<string> */
    private static function damageActions(Access $access, string $place): array
    {
        return array_keys(array_filter([
            'repair' => $access->mode('repair', $place) === 'direct',
            'loss' => $access->mode('adjust', $place) !== 'deny',
            'dispose' => $access->mode('dispose', $place) !== 'deny',
        ]));
    }

    /**
     * @param  list<string>  $operations
     * @return list<array<array-key, mixed>>
     */
    private static function places(Store $store, Access $access, array $operations, bool $approval = false): array
    {
        $places = new Places($store, $access);
        $options = [];
        foreach ($access->readableStorablePlaces() as $id) {
            $room = $access->places[$id]->room_id;
            if (! $access->active($id) || ($access->places[$room]->phase ?? null) !== 'live') {
                continue;
            }
            if (array_all($operations, fn (string $operation) => in_array($access->mode($operation, $id), $approval ? ['direct', 'approval'] : ['direct'], true))) {
                $options[] = $places->summary($id) + ['selectable' => true];
            }
        }
        usort($options, static fn ($a, $b) => strcmp($a['codePath'], $b['codePath']));

        return $options;
    }

    /** @return array<string, mixed> */
    public static function approvalReview(Store $store, Access $access, string $id): array
    {
        return (new ApprovalQueries($store, $access))->review($id);
    }

    /** @return list<string> */
    public static function goLiveRoomIds(Store $store, Access $access): array
    {
        return (new GoLiveQueries($store, $access))->linkIds();
    }
}
