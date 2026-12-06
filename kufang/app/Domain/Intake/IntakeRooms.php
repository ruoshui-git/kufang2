<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Commissioning\Commissioning;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Posting;
use stdClass;

final class IntakeRooms
{
    /** @var array<array-key, mixed> */
    private array $roomStates = [];

    /** @var array<array-key, mixed> */
    private array $itemChanges;

    /** @var array<array-key, mixed> */
    private array $lotChanges;

    /** @var array<array-key, mixed> */
    private array $unitChanges;

    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly IntakeInput $input,
        private readonly IntakeScope $scope,
    ) {
        $byEntity = [];
        foreach ($input->plan['catalog'] as $row) {
            if (in_array($row['operation'], ['create', 'update'], true)) {
                $byEntity[$row['entity']][$row['id']] = (array) $row['values'];
            }
        }
        $this->itemChanges = $byEntity['item'] ?? [];
        $this->lotChanges = $byEntity['lot'] ?? [];
        $this->unitChanges = $byEntity['unit'] ?? [];
    }

    /**
     * @param  array<array-key, mixed>  $places
     * @return array<array-key, mixed>
     */
    public static function currentRows(Store $store, array $places, int $limit = 1000): array
    {
        $query = $store->table('holding')->whereIn('place_id', $places)->where('qty', '>', 0)->limit($limit + 1);
        $rows = $query->get()->map(static fn ($row) => ['key' => Store::key($row), 'qty' => Wire::decimal($row->qty)])->all();
        ApiError::require(count($rows) <= $limit, 'LIMIT', '/targets');
        usort($rows, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));

        return $rows;
    }

    public static function latest(Store $store, string $room): ?stdClass
    {
        return $store->table('opening_revision as o')->join('event as e', 'e.id', '=', 'o.event_id')
            ->where('o.room_id', $room)->orderByDesc('o.event_id')->first(['o.*', 'e.effective_at']);
    }

    /**
     * @param  array<array-key, mixed>  $room
     * @return array<array-key, mixed>
     */
    private function current(array $room): array
    {
        $id = $room['roomId'];
        if (isset($this->roomStates[$id])) {
            return $this->roomStates[$id];
        }
        $limits = $this->access->descendants($id, true, true);
        try {
            $before = self::currentRows($this->store, $limits);
        } catch (ApiError $error) {
            throw new ApiError($error->error, $this->input->path('rooms', $room).'/targets');
        }
        $target = array_values(array_filter($room['targets'], static fn ($row) => $row['qty'] !== '0'));
        $native = self::latest($this->store, $id);
        $previous = $native === null ? null : (string) $native->event_id;
        $prior = $previous === null ? null : $this->store->table('intake_opening')->where('event_id', $previous)->first();

        return $this->roomStates[$id] = [
            'roomId' => $id, 'revision' => $this->access->places[$id]->revision ?? 0,
            'previousOpeningEventId' => $previous, 'beforeDigest' => Wire::digest($before), 'targetDigest' => Wire::digest($target),
            'outcome' => $room['action'] === 'replace' ? 'replace' : 'unchanged', 'native' => $native, 'prior' => $prior,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public function preview(array $row): array
    {
        $state = $this->current($row);
        unset($state['native'], $state['prior']);

        return $state;
    }

    /** @param array<array-key, mixed> $room */
    public function baseline(array $room): void
    {
        $state = $this->current($room);
        ApiError::require($state['revision'] === $room['expectedRevision']
            && $state['previousOpeningEventId'] === $room['previousOpeningEventId']
            && ($room['action'] === 'verify' || $state['revision'] < 2147483647), 'STALE_VERSION');
        if ($room['action'] === 'replace') {
            foreach ($this->scope->projected->descendants($room['roomId'], true, true) as $leaf) {
                ApiError::require(($this->access->places[$leaf]->revision ?? 0) < 2147483647, 'STALE_VERSION');
            }
        }
    }

    /** @param array<array-key, mixed> $row */
    public function authority(array $row): void
    {
        if ($row['action'] === 'verify') {
            return;
        }
        $room = $row['roomId'];
        $current = $this->access->descendants($room, true, true);
        if (isset($this->access->places[$room])) {
            $this->access->action('commission', array_values(array_unique([$room, ...$current])));
        }
        $proposed = $this->scope->projected->descendants($room, true, true);
        $this->scope->projected->action('commission', array_values(array_unique([$room, ...$proposed])));
    }

    /** @param array<array-key, mixed> $row */
    public function phase(array $row, string $now): void
    {
        $id = $row['roomId'];
        $access = $this->scope->projected;
        $place = $access->places[$id];
        ApiError::require($place->kind === 'room' && $access->active($id), 'PLACE_INELIGIBLE');
        $places = $access->descendants($id, true, true);
        if ($row['action'] === 'replace') {
            (new Commissioning($this->store, $access, $access->places, $now))
                ->checkOpening($id, $place->revision, $places);
        }
        foreach ($row['targets'] as $target) {
            ApiError::require(in_array($target['key']['placeId'], $places, true), 'PLACE_INELIGIBLE');
        }
    }

    /** @param array<array-key, mixed> $row */
    public function comparison(array $row, string $now): void
    {
        $state = $this->current($row);
        if ($row['action'] === 'verify') {
            ApiError::require($state['beforeDigest'] === $state['targetDigest'], 'REVIEW_REQUIRED', $this->input->path('rooms', $row).'/targets');

            return;
        }
        if ($state['native'] === null) {
            $source = $this->input->plan['source']['approvedBatchAt'];
            $path = $this->input->base.'/source/approvedBatchAt';
            ApiError::require($source !== null, 'INVALID_FIELD', $path);
            ApiError::require($source <= $now, 'INVALID_TIME', $path);
        }
    }

    /**
     * @param  array<array-key, mixed>  $room
     * @param  array<array-key, mixed>  $target
     */
    public function quantity(array $target, array $room): void
    {
        $item = $this->item($target['key']['itemId']);
        Posting::quantity($target['qty'], $item->quantity_scale, $this->input->targetPath($room, $target['key']).'/qty');
    }

    private function item(string $id): stdClass
    {
        $old = $this->store->table('item')->where('id', $id)->first();
        $changes = $this->itemChanges[$id] ?? [];
        $baseUnit = $changes['baseUnit'] ?? $old?->base_unit;
        $scale = $this->store->table('unit')->where('code', $baseUnit)->value('quantity_scale');
        ApiError::require($scale !== null, 'NOT_FOUND');

        return (object) [
            'id' => $id, 'tracking' => $changes['tracking'] ?? $old->tracking,
            // A plan-local retirement follows the opening and checks zero stock.
            'retired' => $old?->retired && ($changes['retired'] ?? true), 'quantity_scale' => $scale,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $room
     * @param  array<array-key, mixed>  $target
     */
    public function allocation(array $target, array $room): void
    {
        $key = $target['key'];
        $item = $this->item($key['itemId']);
        ApiError::require(! $item->retired, 'PLACE_INELIGIBLE');
        $lot = $this->trace('lot', $key['lotId'], $this->lotChanges);
        $unit = $this->trace('tracked_unit', $key['unitId'], $this->unitChanges);
        Posting::checkAllocation($item, $key + ['qty' => $target['qty']], $lot, $unit, $this->input->targetPath($room, $key), true);
    }

    /** @param array<array-key, mixed> $changes */
    private function trace(string $table, ?string $id, array $changes): ?stdClass
    {
        if ($id === null) {
            return null;
        }
        $createdItem = $changes[$id]['itemId'] ?? null;

        return $createdItem !== null ? (object) ['item_id' => $createdItem]
            : $this->store->table($table)->where('id', $id)->first(['item_id']);
    }

    /**
     * @param  array<array-key, mixed>  $room
     * @param  array<array-key, mixed>  $target
     */
    public function custody(array $target, array $room): void
    {
        $unit = $target['key']['unitId'];
        if ($room['action'] !== 'replace' || $target['qty'] === '0' || $unit === null) {
            return;
        }
        $custody = (new UnitVisibility($this->store, $this->access))->custody()->where('s.tracked_unit_id', $unit)->first();
        if ($custody === null) {
            return;
        }
        if ($custody->to_event_id === null) {
            ApiError::require($custody->holding_id !== null && ($this->access->places[$custody->place_id]->room_id ?? null) === $room['roomId'],
                'DEPENDENCY');

            return;
        }
        ApiError::require($this->store->table('opening_revision')->where([
            'event_id' => $custody->to_event_id, 'room_id' => $room['roomId'],
        ])->exists(), 'DEPENDENCY');
    }

    /** @param array<array-key, mixed> $evidence */
    public function guardDigests(array $evidence): void
    {
        $digests = array_column($evidence, 'digest');
        $media = new IntakeEvidence($this->store, $this->access);
        foreach ($this->input->plan['media'] as $row) {
            if ($row['role'] === 'cover') {
                $cover = $media->cover($row['itemId'], $row['placeId']);
                if ($cover !== null) {
                    $digests[] = $cover;
                }
            }
        }
        foreach ($this->input->plan['rooms'] ?? [] as $row) {
            $previous = $this->current($row)['previousOpeningEventId'];
            if ($previous !== null && $row['action'] === 'replace') {
                $digests = [...$digests, ...$this->scope->eventDigests($previous)];
            }
        }
        sort($digests, SORT_STRING);
        foreach (array_unique($digests) as $digest) {
            $this->store->guard('blob', $digest);
        }
    }

    /** @param array<array-key, mixed> $room */
    public function predecessor(array $room): void
    {
        $state = $this->current($room);
        if ($room['action'] !== 'replace' || $state['native'] === null) {
            return;
        }
        $path = $this->input->path('rooms', $room).'/previousOpeningEventId';
        $prior = $state['prior'];
        if ($prior === null) {
            $acceptedIntake = $this->store->table('intake_plan_version')->whereRaw("result->'rooms' @> ?::jsonb",
                [Wire::canonical([['eventId' => $state['previousOpeningEventId']]])])->exists();
            ApiError::require(! $acceptedIntake, 'FILE_REQUIRED', $path);

            return;
        }
        $native = $state['native'];
        foreach (['before' => $prior->before_digest, 'target' => $prior->target_digest] as $kind => $digest) {
            ApiError::require(Wire::digest(json_decode($native->{$kind.'_rows'}, true, 512, JSON_THROW_ON_ERROR)) === $digest,
                'FILE_REQUIRED', $path);
        }
        foreach ($this->scope->eventDigests($state['previousOpeningEventId']) as $digest) {
            ApiError::require(Media::read($digest) !== null, 'FILE_REQUIRED', $path);
        }
    }

    /**
     * @param  array<array-key, mixed>  $observation
     * @return array<array-key, mixed>|null
     */
    public function reviewedRoom(array $observation): ?array
    {
        $id = $this->scope->projected->places[$observation['placeId']]->room_id ?? null;
        $room = array_find($this->input->plan['rooms'], static fn ($candidate) => $candidate['roomId'] === $id);
        if ($room === null) {
            return null;
        }
        $targets = [];
        foreach ($room['targets'] as $target) {
            if ($target['qty'] !== '0') {
                $targets[Wire::canonical($target['key'])] = true;
            }
        }
        if (array_any($observation['reviewedTargets'], static fn ($key) => $key['itemId'] !== $observation['itemId']
            || ! isset($targets[Wire::canonical($key)]))) {
            return null;
        }

        return $room;
    }

    /**
     * @param  array<array-key, mixed>  $observations
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public function write(array $row, array $observations, string $now, ExecutionContext $hooks): array
    {
        $id = $row['roomId'];
        $state = $this->current($row);
        $previous = $state['previousOpeningEventId'];
        $native = $state['native'];
        $prior = $state['prior'];
        // A verify can retain the source time of a native opening before any intake replacement.
        $anchor = $this->store->table('intake_opening')->where('room_id', $id)->whereNotNull('reviewed_opening_at')
            ->orderByRaw('coalesce(event_id, previous_event_id)')->value('reviewed_opening_at');
        $source = $anchor ?? $native->effective_at ?? null;
        $reviewed = $source === null ? null : Wire::instant($source);
        $effective = $event = null;
        $revision = $this->access->places[$id]->revision;
        $outcome = 'unchanged';
        if ($row['action'] === 'replace') {
            $places = $this->access->descendants($id, true, true);
            $command = new Commissioning($this->store, $this->access, $this->access->places, $now);
            try {
                $result = $command->opening(['roomId' => $id, 'expectedRevision' => $revision, 'targets' => $row['targets']],
                    $places, $this->input->targetIndices[$id] ?? []);
            } catch (ApiError $error) {
                throw new ApiError($error->error, $error->field === null ? null : $this->input->path('rooms', $row).$error->field);
            }
            $event = $result['eventId'];
            $effective = $result['effectiveAt'];
            $revision = $result['revision'];
            $outcome = 'replace';
            $reviewed ??= $this->input->plan['source']['approvedBatchAt'];
            $this->access->refreshPlaces();
        }
        $identity = ['plan_id' => $this->input->plan['planId'], 'version' => $this->input->plan['version'], 'room_id' => $id];
        $this->store->table('intake_opening')->insert($identity + [
            'event_id' => $event, 'previous_event_id' => $previous, 'reviewed_opening_at' => $reviewed,
            'legacy_predecessor' => $previous !== null && $prior === null,
            'before_digest' => $state['beforeDigest'], 'target_digest' => $state['targetDigest'],
        ]);
        foreach ($this->input->plan['observations'] as $observation) {
            if ($observation['status'] !== 'imported' || $observation['reviewedTargets'] === []) {
                continue;
            }
            if (($this->access->places[$observation['placeId']]->room_id ?? null) === $id) {
                $this->store->table('intake_opening_observation')->insert($identity + [
                    'observation_id' => $observation['id'], 'observation_revision' => $observations[$observation['id']]['revision'],
                ]);
            }
        }
        if ($event !== null) {
            $hooks->gate('After-Intake-Room');
        }

        return ['roomId' => $id, 'revision' => $revision, 'outcome' => $outcome, 'eventId' => $event, 'effectiveAt' => $effective,
            'reviewedOpeningAt' => $reviewed, 'beforeDigest' => $state['beforeDigest'], 'targetDigest' => $state['targetDigest']];
    }
}
