<?php

namespace App\Domain\Notifications;

use App\Domain\Access\Access;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\WriteScope;
use Illuminate\Database\Query\Builder;

final class InboxEventVisibility
{
    /** @var list<string> */
    private readonly array $readablePlaces;

    private readonly UnitVisibility $units;

    public function __construct(private readonly Store $store, private readonly Access $access)
    {
        $this->readablePlaces = array_values(array_filter($access->descendants(null, false), $access->placeVisible(...)));
        $this->units = new UnitVisibility($store, $access);
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    public function visible(array $ids): array
    {
        // The allocation and count-row foreign keys already guarantee existence of their item and lot references.
        $hiddenAllocation = $this->store->table('allocation as a')->whereColumn('a.event_id', 'e.id')
            ->whereNotNull('a.tracked_unit_id')
            ->whereNot(fn (Builder $visible) => $this->units->apply($visible, 'a.tracked_unit_id'));
        $events = $this->store->table('event as e')->leftJoin('opening_revision as o', 'o.event_id', '=', 'e.id')
            ->whereIn('e.id', $ids)
            ->whereNotExists($this->store->table('event_place as p')->whereColumn('p.event_id', 'e.id')
                ->whereNotIn('p.place_id', $this->readablePlaces))
            ->whereNotExists($this->store->table('loan_delta as d')->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
                ->whereColumn('d.event_id', 'e.id')->whereNotIn('la.source_place_id', $this->readablePlaces))
            ->whereNotExists($hiddenAllocation)
            ->whereNotExists($this->hiddenCountRow())
            ->get(['e.id', 'o.event_id as opening_event_id']);

        $visible = [];
        foreach ($events as $event) {
            // Keep native authorization for retained opening sources, including the old room fallback
            // and the before/target JSON references.
            if ($event->opening_event_id !== null) {
                try {
                    (new WriteScope($this->store, $this->access))->wholeEvent((string) $event->id);
                } catch (ApiError $error) {
                    if ($error->error === 'NOT_FOUND') {
                        continue;
                    }
                    throw $error;
                }
            }
            $visible[] = (string) $event->id;
        }

        return $visible;
    }

    private function hiddenCountRow(): Builder
    {
        return $this->store->table('count_session as c')->join('count_row as r', 'r.count_id', '=', 'c.id')
            ->whereColumn('c.event_id', 'e.id')
            ->where(fn (Builder $hidden) => $hidden->whereNotIn('r.place_id', $this->readablePlaces)
                ->orWhere(fn (Builder $hiddenUnit) => $hiddenUnit->whereNotNull('r.tracked_unit_id')
                    ->whereNot($this->countUnitVisible(...))));
    }

    private function countUnitVisible(Builder $visible): void
    {
        // Count observations use both current custody and the native retained holding trace.
        $this->units->apply($visible, 'r.tracked_unit_id');
        $trace = $this->store->table('holding as trace')->whereColumn('trace.tracked_unit_id', 'r.tracked_unit_id')
            ->whereColumn('trace.item_id', 'r.item_id');
        $visible->where(function (Builder $scope) use ($trace): void {
            $scope->whereExists((clone $trace)->whereIn('trace.place_id', $this->readablePlaces));
            if ($this->access->mode('catalog_read') === 'direct') {
                $scope->orWhereNotExists($trace);
            }
        });
    }
}
