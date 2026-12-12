<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Catalog\Identifiers;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\StockDependencies;
use App\Domain\Stock\WriteScope;
use stdClass;

final class PlaceMaintenance
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @param array<array-key, mixed> $input */
    public function discover(WriteScope $scope, string $command, string $id, array $input): void
    {
        if ($command === 'POST /places') {
            $scope->place($input['parentId']);

            return;
        }
        $scope->place($id);
        if ($command === 'DELETE /places/{id}') {
            return;
        }
        if (isset($input['parentId'])) {
            $this->access->visiblePlace($input['parentId']);
        }
        foreach ($this->affected($id, $input) as $affected) {
            $scope->place($affected);
        }
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return list<string>
     */
    public function affected(string $id, array $input): array
    {
        $old = $this->access->places[$id];
        $affected = [$id];
        $newParent = array_key_exists('parentId', $input) ? $input['parentId'] : $old->parent_id;
        $move = $old->parent_id !== $newParent;
        if ($move || $old->code !== $input['code']) {
            $affected = $this->access->descendants($id, false);
        }
        if ($move) {
            $newRoom = $newParent === null ? null : ($this->access->places[$newParent]->room_id ?? null);
            $affected = [...$affected, $old->parent_id, $newParent, $old->room_id, $newRoom];
        }

        return array_values(array_unique(array_filter($affected)));
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, stdClass>  $locks
     * @return array<array-key, mixed>
     */
    public function write(string $command, string $id, array $input, array $locks, string $now): array
    {
        $old = $locks[$id] ?? null;
        $create = $command === 'POST /places';
        $delete = $command === 'DELETE /places/{id}';
        if ($create) {
            ApiError::require(! isset($this->access->places[$id])
                && ! $this->store->table('deleted_identity')->where(['kind' => 'place', 'id' => $id])->exists(), 'IDENTITY_CONFLICT');
        } else {
            ApiError::require($old !== null && $old->revision === $input['expectedRevision']
                && ($delete || $old->revision < 2147483647), 'STALE_VERSION');
        }
        $parentId = array_key_exists('parentId', $input) ? $input['parentId'] : $old?->parent_id;
        $affected = $create ? ($parentId === null ? [] : [$parentId]) : ($delete ? [$id] : $this->affected($id, $input));
        $this->access->action('manage_places', $affected);
        if ($delete) {
            return $this->delete($id, $now);
        }

        $kind = $old->kind ?? $input['kind'];
        $parent = $parentId === null ? null : $locks[$parentId];
        $moved = $old !== null && $old->parent_id !== $parentId;
        if ($moved && $parentId !== null) {
            $this->authorizeTempleChange($id, $parentId);
        }
        $this->validateTree($id, $kind, $input['storable'], $parent, $old);
        $newRoom = $kind === 'room' ? $id : $parent?->room_id;
        $changedPath = $old === null || $moved || $old->code !== $input['code'];
        $subtree = $old !== null && $changedPath ? $this->access->descendants($id, false) : [$id];
        if ($old !== null && $old->storable && ! $input['storable']) {
            $this->requireNoStockHistory([$id]);
        }
        if ($moved && $kind === 'shelf' && $old->room_id !== $newRoom) {
            $this->requireNoStockHistory($subtree);
        }

        $paths = $this->paths($id, $parentId, $input['code'], $subtree, $changedPath, $moved);
        $values = ['parent_id' => $parentId, 'room_id' => $newRoom, 'code' => $input['code'],
            'label' => $input['label'], 'storable' => $input['storable']];
        if ($create) {
            $this->store->table('place')->insert($values + ['id' => $id, 'kind' => $kind,
                'phase' => $kind === 'room' ? 'commissioning' : null]);
        } else {
            $this->store->table('place')->where('id', $id)->update($values + ['revision' => $old->revision + 1]);
        }

        $changed = array_diff($subtree, [$id]);
        $roomChanged = $old !== null && $kind === 'shelf' && $old->room_id !== $newRoom;
        foreach ($changed as $child) {
            $row = $locks[$child];
            ApiError::require($row->revision < 2147483647, 'STALE_VERSION');
            $values = $roomChanged ? ['room_id' => $newRoom] : [];
            $this->store->table('place')->where('id', $child)->update($values + ['revision' => $row->revision + 1]);
        }
        $rooms = array_filter([$old?->room_id, $newRoom]);
        (new Places($this->store, $this->access))->bump(array_values(array_diff($rooms, $subtree)), $locks);
        foreach ($paths as $place => [$before, $after]) {
            if ($before !== null && $before !== $after) {
                $this->savePath($place, $before, false);
            }
            $this->savePath($place, $after, true);
        }
        $this->store->audit($this->access->actor, $now, 'place', $id, $create ? 'create' : 'edit', $input);
        $this->access->refreshPlaces();

        return (new Places($this->store, $this->access))->editingResult($id);
    }

    private function authorizeTempleChange(string $id, string $parent): void
    {
        $fromPath = $this->access->path($id);
        $toPath = $this->access->path($parent);
        $from = end($fromPath);
        $to = end($toPath);
        if ($from !== false && $to !== false && $from !== $to) {
            $this->access->action('manage_places', [$from, $to]);
        }
    }

    public function validateTree(string $id, string $kind, bool $storable, ?stdClass $parent, ?stdClass $old): void
    {
        ApiError::require(self::allowsParent($kind, $parent?->kind)
            && ! in_array($id, $this->access->path($parent?->id), true), 'INVALID_FIELD', '/parentId');
        ApiError::require(! $storable || in_array($kind, ['shelf', 'room'], true), 'INVALID_FIELD', '/storable');
        ApiError::require(($old === null || $this->access->active($id))
            && ($parent === null || $this->access->active($parent->id)), 'PLACE_INELIGIBLE');
    }

    public static function allowsParent(string $kind, ?string $parentKind): bool
    {
        return in_array($parentKind, match ($kind) {
            'temple' => [null],
            'area', 'room' => ['temple', 'area'],
            'shelf' => ['room', 'shelf'],
            default => [],
        }, true);
    }

    /**
     * @param  list<string>  $subtree
     * @return array<string, array{?string, string}>
     */
    private function paths(string $id, ?string $parent, string $code, array $subtree, bool $changed, bool $moved): array
    {
        if (! $changed) {
            return [];
        }
        $places = new Places($this->store, $this->access);
        $newRoot = $parent === null ? $code : $places->codePath($parent, false).'/'.$code;
        $oldRoot = isset($this->access->places[$id]) ? $places->codePath($id, false) : null;
        $live = [];
        foreach (array_keys($this->access->places) as $place) {
            $live[$places->codePath($place, false)] = $place;
        }
        $paths = [];
        foreach ($subtree as $place) {
            $before = $oldRoot === null ? null : $places->codePath($place, false);
            $after = $newRoot.($before === null ? '' : substr($before, strlen($oldRoot)));
            $owner = $this->store->table('scan_identifier')->where(['kind' => 'place_path', 'code' => $after])->value('target_id');
            ApiError::require(($owner === null || $owner === $place) && (! isset($live[$after]) || $live[$after] === $place)
                && ! $this->store->table('scan_reservation')->where(['kind' => 'place_path', 'code' => $after])->exists(),
                'IDENTITY_CONFLICT', $moved ? '/parentId' : '/code');
            $paths[$place] = [$before, $after];
        }

        return $paths;
    }

    private function savePath(string $id, string $path, bool $current): void
    {
        // Before refresh, the cached tree still represents the path being retired.
        $ancestors = $current ? [] : array_slice($this->access->path($id), 1);
        $this->store->table('scan_identifier')->upsert([
            'code' => $path, 'target_kind' => 'place', 'target_id' => $id,
            'kind' => 'place_path', 'current' => $current, 'path_ancestors' => '{'.implode(',', $ancestors).'}',
        ], ['code', 'target_kind', 'target_id', 'kind'], ['current', 'path_ancestors']);
    }

    /** @param list<string> $ids */
    public function requireNoStockHistory(array $ids): void
    {
        (new StockDependencies($this->store))->requireEmpty([], $ids);
        foreach (['holding' => 'place_id', 'event_place' => 'place_id', 'count_scope' => 'place_id',
            'opening_revision' => 'room_id', 'loan_allocation' => 'source_place_id'] as $table => $column) {
            ApiError::require(! $this->store->table($table)->whereIn($column, $ids)->exists(), 'REFERENCE_IN_USE');
        }
    }

    /** @return array{id:string, deleted:true} */
    private function delete(string $id, string $now): array
    {
        $this->requireNoStockHistory([$id]);
        foreach (['place' => 'parent_id', 'person_place' => 'place_id', 'activity_place' => 'place_id',
            'capability' => 'place_id', 'attachment' => 'place_id'] as $table => $column) {
            ApiError::require(! $this->store->table($table)->where($column, $id)->exists(), 'REFERENCE_IN_USE');
        }
        ApiError::require(! $this->store->table('retained_reference')->where(['target_kind' => 'place', 'target_id' => $id])->exists(),
            'REFERENCE_IN_USE');
        $places = new Places($this->store, $this->access);
        $this->savePath($id, $places->codePath($id, false), false);
        $scope = $this->access->path($id);
        $this->store->table('deleted_identity')->insert(['kind' => 'place', 'id' => $id,
            'place_scope' => '{'.implode(',', $scope).'}']);
        (new Identifiers($this->store, $this->access))->removeForDeletion('place', $id);
        $this->store->table('remembered_destination')->where('place_id', $id)->delete();
        $this->store->table('place')->where('id', $id)->delete();
        $this->store->audit($this->access->actor, $now, 'place', $id, 'delete', ['codePath' => $places->codePath($id, false)]);

        return ['id' => $id, 'deleted' => true];
    }
}
