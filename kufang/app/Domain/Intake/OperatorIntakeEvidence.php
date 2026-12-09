<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Audit\EventRecords;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use stdClass;

final class OperatorIntakeEvidence
{
    private readonly EventRecords $events;

    public function __construct(private readonly Store $store, private readonly Access $access, string $now)
    {
        $this->events = new EventRecords($store, $access, $now);
    }

    /** @param array<string,mixed> $query
     * @return array{rows:list<array{observationId:string,revision:int,sourceClass:string,effectiveAt:string,eventHref:string}>,nextCursor:?string}
     */
    public function read(string $parentType, string $id, array $query): array
    {
        $filter = Wire::normalize((object) ($query + ['limit' => '50']), ['cursor' => '?nonempty', 'limit' => 'pageLimit']);
        ApiError::require(in_array($parentType, ['room', 'event'], true), 'NOT_FOUND');
        if ($parentType === 'room') {
            $this->access->visiblePlace($id);
            ApiError::require($this->access->places[$id]->kind === 'room', 'NOT_FOUND');
        } else {
            ApiError::require($this->events->readable($id), 'NOT_FOUND');
        }
        $resource = 'operator-intake-evidence:'.$parentType.':'.$id;
        $filter['_authorization'] = $this->access->authorizationRevision();
        $after = PageCursor::position($this->access, $resource, $filter);
        $opening = $parentType === 'room';
        $records = $this->linked($opening)->where($opening ? 'p.room_id' : 'e.id', $id);
        if ($after !== null) {
            [$effectiveAt, $event, $observation, $revision] = $after;
            $records->whereRaw('((e.effective_at, e.id) < (?, ?) OR ((e.effective_at, e.id) = (?, ?)
                AND (r.observation_id > ? OR (r.observation_id = ? AND r.revision < ?))))',
                [$effectiveAt, $event, $effectiveAt, $event, $observation, $observation, $revision]);
        }

        $rows = $readability = [];
        $last = [];
        foreach ($records->lazy(100) as $row) {
            $event = (string) $row->event_id;
            $readability[$event] ??= ! $opening || $this->events->readable($event);
            if (! $readability[$event] || ! $this->visible($row)) {
                continue;
            }
            if (count($rows) === $filter['limit']) {
                return ['rows' => $rows, 'nextCursor' => PageCursor::token($this->access, $resource, $filter, $last)];
            }
            $last = [Wire::instant($row->effective_at), $event, $row->observation_id, $row->revision];
            $rows[] = [
                'observationId' => $row->observation_id, 'revision' => $row->revision,
                'sourceClass' => $opening ? 'opening' : 'operation', 'effectiveAt' => $last[0],
                'eventHref' => '/events/'.$event,
            ];
        }

        return ['rows' => $rows, 'nextCursor' => null];
    }

    /** @return list<string> */
    public function itemEvents(string $id, ?string $place): array
    {
        $placed = $place === null ? null : $this->access->descendants($place, false);
        $rows = $this->linked(false)->whereExists($this->store->table('event_line as line')
            ->whereColumn('line.event_id', 'e.id')->where('line.item_id', $id));
        if ($placed !== null) {
            $rows->whereExists($this->store->table('event_place as scope')
                ->whereColumn('scope.event_id', 'e.id')->whereIn('scope.place_id', $placed));
        }
        $readability = $visible = [];
        foreach ($rows->lazy(100) as $row) {
            $event = (string) $row->event_id;
            $readability[$event] ??= $this->events->readable($event);
            if ($readability[$event] && ! isset($visible[$event]) && $this->visible($row)) {
                $visible[$event] = true;
                if (count($visible) === 10) {
                    break;
                }
            }
        }

        return array_map(strval(...), array_keys($visible));
    }

    private function linked(bool $opening): Builder
    {
        $table = $opening ? 'intake_opening' : 'intake_operation';
        $key = $opening ? 'room_id' : 'operation_id';
        $rows = $this->store->table($table.' as p')
            ->join($table.'_observation as link', static fn (JoinClause $join) => $join
                ->on('link.plan_id', 'p.plan_id')->on('link.version', 'p.version')->on('link.'.$key, 'p.'.$key))
            ->join('intake_plan_version as plan', static fn (JoinClause $join) => $join
                ->on('plan.plan_id', 'p.plan_id')->on('plan.version', 'p.version'))
            ->join('event as e', 'e.id', '=', 'p.event_id')
            ->join('intake_observation_revision as r', static fn (JoinClause $join) => $join
                ->on('r.observation_id', 'link.observation_id')->on('r.revision', 'link.observation_revision'))
            ->join('intake_collection_revision as c', static fn (JoinClause $join) => $join
                ->on('c.collection_id', 'r.collection_id')->on('c.revision', 'r.collection_revision'));
        if ($opening) {
            $rows->join('opening_revision as opening', static fn (JoinClause $join) => $join
                ->on('opening.event_id', 'e.id')->on('opening.room_id', 'p.room_id'));
        }

        return $rows->select('e.id as event_id', 'e.effective_at', 'r.observation_id', 'r.revision', 'r.place_id',
            'r.item_id', 'r.snapshot', 'c.place_id as collection_place_id')
            ->orderByDesc('e.effective_at')->orderByDesc('e.id')->orderBy('r.observation_id')->orderByDesc('r.revision');
    }

    private function visible(stdClass $row): bool
    {
        try {
            IntakeScope::visibleObservation($this->store, $this->access, $row);

            return true;
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return false;
        }
    }
}
