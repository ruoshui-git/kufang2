<?php

namespace App\Domain\People;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;

final class Attribution
{
    public const ROLES = ['activity', 'recorder', 'handler', 'witness'];

    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @param list<string> $places */
    public function visible(string $role, string $id, array $places): void
    {
        $people = new People($this->store, $this->access);
        $visible = $role === 'activity'
            ? $places !== [] && array_diff($places, $people->scope('activity', $id)) === []
            : $people->assigned($id, $places);
        ApiError::require($visible, 'NOT_FOUND');
    }

    /**
     * @param  array<array-key,mixed>  $input
     * @param  list<string>  $places
     * @return array<string,array{id:string,label:string}>
     */
    public function snapshots(array $input, array $places): array
    {
        $people = new People($this->store, $this->access);
        $snapshots = [];
        foreach (self::ROLES as $role) {
            $id = $input[$role.'Id'] ?? null;
            if ($id === null) {
                continue;
            }
            $this->visible($role, $id, $places);
            if ($role === 'activity') {
                $activity = $this->store->table('activity as a')->join('activity_type as t', 't.id', '=', 'a.type_id')
                    ->where('a.id', $id)->first(['a.label', 'a.archived', 't.active']);
                ApiError::require($activity !== null && ! $activity->archived && $activity->active, 'DEPENDENCY', '/activityId');
                $label = $activity->label;
            } else {
                $person = $this->store->table('person')->where('id', $id)->first();
                ApiError::require($person !== null && $person->active && $people->assigned($id, $places, $role), 'DEPENDENCY', '/'.$role.'Id');
                $label = $person->display_name;
            }
            $snapshots[$role] = ['id' => $id, 'label' => $label];
        }

        return $snapshots;
    }

    /** @param array<string,array{id:string,label:string}> $snapshots */
    public function save(string $event, array $snapshots): void
    {
        foreach ($snapshots as $role => $value) {
            $this->store->table('event_attribution')->insert([
                'event_id' => $event, 'role' => $role,
                'activity_id' => $role === 'activity' ? $value['id'] : null,
                'person_id' => $role === 'activity' ? null : $value['id'],
                'label' => $value['label'],
            ]);
        }
    }

    /** @return array<array-key,mixed> */
    public function read(string $event): array
    {
        $this->access->visibleEvent($event);
        $result = array_fill_keys(self::ROLES, null);
        foreach ($this->store->table('event_attribution')->where('event_id', $event)->get() as $row) {
            $result[$row->role] = ['id' => $row->activity_id ?? $row->person_id, 'label' => $row->label];
        }
        if ($result['activity'] === null) {
            // Settlement may span several loans. Only propagate a single visible checkout activity.
            $checkouts = $this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
                ->where('d.event_id', $event)->where('d.outcome', '<>', 'checkout')->distinct()->pluck('la.checkout_id')->all();
            $activity = null;
            foreach ($checkouts as $checkout) {
                if (! array_all($this->access->eventScope((string) $checkout), $this->access->placeVisible(...))) {
                    return $result;
                }
                $row = $this->store->table('event_attribution')->where(['event_id' => $checkout, 'role' => 'activity'])->first();
                $value = $row === null ? null : ['id' => $row->activity_id, 'label' => $row->label];
                if ($value === null || ($activity !== null && $activity !== $value)) {
                    return $result;
                }
                $activity = $value;
            }
            $result['activity'] = $activity;
        }

        return $result;
    }
}
