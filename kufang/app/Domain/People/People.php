<?php

namespace App\Domain\People;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use stdClass;

final class People
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return 'member'|'person'|'activity_type'|'activity' */
    public static function table(string $command): string
    {
        return match (true) {
            str_contains($command, '/people/members') => 'member',
            str_contains($command, '/people/attributions') => 'person',
            str_contains($command, '/activities/types') => 'activity_type',
            default => 'activity',
        };
    }

    /** @return list<string> */
    public function scope(string $table, string $id): array
    {
        return match ($table) {
            'person' => $this->store->table('person_place')->where('person_id', $id)->distinct()->pluck('place_id')->all(),
            'activity' => $this->store->table('activity_place')->where('activity_id', $id)->pluck('place_id')->all(),
            default => [],
        };
    }

    /** @param array<array-key,mixed> $input
     * @return array<array-key,mixed>
     */
    public function write(string $command, string $id, array $input, string $now): array
    {
        $table = self::table($command);
        $query = $this->store->table($table)->where('id', $id);
        $row = $query->first();
        $create = str_starts_with($command, 'POST ');
        $delete = str_starts_with($command, 'DELETE ');
        if ($create) {
            ApiError::require($row === null && ! $this->store->table('deleted_identity')->where(['kind' => $table, 'id' => $id])->exists(),
                'IDENTITY_CONFLICT');
        } else {
            ApiError::require($row !== null, 'NOT_FOUND');
            ApiError::require($row->version === $input['expectedVersion'] && ($delete || $row->version < 2147483647), 'STALE_VERSION');
        }
        $this->access->action('manage_people');
        if ($delete) {
            $this->delete($table, $id);
        } else {
            $values = ['version' => ($row->version ?? 0) + 1] + match ($table) {
                'member', 'person' => ['display_name' => $input['displayName'], 'active' => $input['active']],
                'activity_type' => ['label' => $input['label'], 'position' => $input['position'], 'active' => $input['active']],
                'activity' => ['type_id' => $input['typeId'], 'label' => $input['label'], 'starts_on' => $input['startsOn'],
                    'ends_on' => $input['endsOn'], 'archived' => $input['archived']],
            };
            if ($create) {
                $this->store->table($table)->insert($values + ['id' => $id]);
            } else {
                $query->update($values);
            }
            $this->replaceScope($table, $id, $input);
        }
        $this->store->audit($this->access->actor, $now, $table, $id, $delete ? 'delete' : ($create ? 'create' : 'edit'), $input);

        return $delete ? ['id' => $id, 'deleted' => true] : $this->result($table, $this->store->table($table)->where('id', $id)->first(), true);
    }

    private function delete(string $table, string $id): void
    {
        if ($table === 'activity') {
            ApiError::require(! $this->store->table('event_attribution')->where('activity_id', $id)->exists()
                && ! $this->store->table('retained_reference')->where(['target_kind' => 'activity', 'target_id' => $id])->exists(),
                'REFERENCE_IN_USE');
            $this->store->table('activity_place')->where('activity_id', $id)->delete();
        } else {
            ApiError::require(! $this->store->table('activity')->where('type_id', $id)->exists(), 'REFERENCE_IN_USE');
        }
        $this->store->table($table)->where('id', $id)->delete();
        $this->store->table('deleted_identity')->insert(['kind' => $table, 'id' => $id]);
    }

    /** @param array<array-key,mixed> $input */
    private function replaceScope(string $table, string $id, array $input): void
    {
        if ($table === 'person') {
            $this->store->table('person_place')->where('person_id', $id)->delete();
            foreach ($input['scopes'] as $scope) {
                $this->store->table('person_place')->insert(['person_id' => $id, 'place_id' => $scope['placeId'], 'role' => $scope['role']]);
            }
        } elseif ($table === 'activity') {
            $this->store->table('activity_place')->where('activity_id', $id)->delete();
            foreach ($input['placeIds'] as $place) {
                $this->store->table('activity_place')->insert(['activity_id' => $id, 'place_id' => $place]);
            }
        }
    }

    /** @param array<array-key,mixed> $filter
     * @return array<array-key,mixed>
     */
    public function browse(string $command, array $filter): array
    {
        $table = self::table($command);
        $suggest = ($filter['placeId'] ?? null) !== null || ($filter['operation'] ?? null) !== null
            || ($filter['placeIds'] ?? null) !== null || ($filter['role'] ?? null) !== null;
        $places = $filter['placeIds'] ?? (isset($filter['placeId']) ? [$filter['placeId']] : []);
        if ($suggest) {
            ApiError::require($places !== [], 'INVALID_FIELD', $table === 'member' ? '/placeId' : '/placeIds');
            if ($table === 'person') {
                ApiError::require($filter['role'] !== null, 'INVALID_FIELD', '/role');
            }
            $operation = $table === 'member' ? 'lend' : ($filter['operation'] ?? null);
            ApiError::require($operation !== null, 'INVALID_FIELD', '/operation');
            foreach ($places as $place) {
                $this->access->visiblePlace($place);
                ApiError::require($this->access->mode($operation, $place) === 'direct', 'NOT_FOUND');
            }
        } else {
            $this->access->action('manage_people');
        }
        $query = $this->store->table($table);
        $name = in_array($table, ['person', 'member'], true) ? 'display_name' : 'label';
        if ($filter['q'] !== null) {
            $query->whereRaw('strpos(lower('.$name.'), lower(?)) > 0', [$filter['q']]);
        }
        if ($suggest && in_array($table, ['person', 'member'], true)) {
            $query->where('active', true);
        }
        if ($table === 'activity') {
            if ($suggest || ! $filter['includeArchived']) {
                $query->where('archived', false);
            }
            if ($suggest) {
                $query->whereIn('type_id', $this->store->table('activity_type')->where('active', true)->select('id'));
            }
            if ($filter['from'] !== null) {
                $query->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $filter['from']));
            }
            if ($filter['through'] !== null) {
                $query->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $filter['through']));
            }
        }
        $rows = [];
        foreach ($query->get() as $row) {
            if (! $suggest && in_array($table, ['person', 'activity'], true)) {
                $scope = $this->scope($table, $row->id);
                if ($scope !== [] && ! array_any($scope, $this->access->placeVisible(...))) {
                    continue;
                }
            }
            if ($table === 'person' && $suggest) {
                if (! $this->assigned($row->id, $places, $filter['role'])) {
                    continue;
                }
            }
            if ($table === 'activity' && $suggest && array_diff($places, $this->scope('activity', $row->id)) !== []) {
                continue;
            }
            $rows[] = $this->result($table, $row, ! $suggest);
        }
        $key = match ($table) {
            'activity_type' => static fn ($row) => [$row['position'], $row['label'], $row['id']],
            'activity' => static fn ($row) => [$row['label'], $row['id']],
            default => static fn ($row) => [$row['displayName'], $row['id']],
        };

        return PageCursor::page($this->access, $table, $filter, $rows, $key);
    }

    /** @return array<array-key,mixed> */
    private function result(string $table, stdClass $row, bool $admin): array
    {
        $common = ['id' => $row->id, 'version' => $row->version];
        if ($table === 'member' || $table === 'person') {
            $details = $common + ['displayName' => $row->display_name, 'active' => $row->active];
            if ($admin && $table === 'person') {
                $details['scopes'] = $this->store->table('person_place')->where('person_id', $row->id)->orderBy('place_id')->orderBy('role')
                    ->get()->filter(fn ($scope) => $this->access->placeVisible($scope->place_id))->values()
                    ->map(static fn ($scope) => ['placeId' => $scope->place_id, 'role' => $scope->role])->all();
            }

            return $details;
        }
        if ($table === 'activity_type') {
            return $common + ['label' => $row->label, 'position' => $row->position, 'active' => $row->active];
        }

        $details = $common + ['label' => $row->label, 'typeId' => $row->type_id,
            'startsOn' => $row->starts_on, 'endsOn' => $row->ends_on, 'archived' => $row->archived];
        if ($admin) {
            $details['placeIds'] = array_values(array_filter($this->scope('activity', $row->id), $this->access->placeVisible(...)));
            sort($details['placeIds'], SORT_STRING);
        }

        return $details;
    }

    /** @param list<string> $places */
    public function assigned(string $person, array $places, ?string $role = null): bool
    {
        $query = $this->store->table('person_place')->where('person_id', $person);
        if ($role !== null) {
            $query->where('role', $role);
        }

        return $places !== [] && array_diff($places, $query->distinct()->pluck('place_id')->all()) === [];
    }
}
