<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

final class UnitVisibility
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public function exists(string $id): bool
    {
        $query = $this->store->table('tracked_unit as unit')->where('unit.id', $id);
        $this->apply($query, 'unit.id');

        return $query->exists();
    }

    public function apply(Builder $query, string $unitColumn): void
    {
        $custody = $this->custody()->whereColumn('s.tracked_unit_id', 'candidate.id');
        $visible = $this->store->table('tracked_unit as candidate')
            ->whereColumn('candidate.id', $unitColumn)->leftJoinLateral($custody, 'custody')
            ->where(function (Builder $scope): void {
                $scope->whereIn('custody.place_id', $this->access->readableStorablePlaces());
                if ($this->access->mode('catalog_read') === 'direct') {
                    $scope->orWhere(function (Builder $neverStocked): void {
                        $neverStocked->whereNull('custody.place_id')
                            ->whereNotExists($this->store->table('serial_presence as history')
                                ->whereColumn('history.tracked_unit_id', 'candidate.id'));
                    });
                }
            });
        $query->whereExists($visible);
    }

    public function custody(): Builder
    {
        // The open interval records current custody. With no open interval,
        // the last physical interval supplies the scope of a terminal unit.
        return $this->store->table('serial_presence as s')
            ->leftJoin('holding as h', 'h.id', '=', 's.holding_id')
            ->leftJoin('loan_allocation as la', 'la.id', '=', 's.loan_allocation_id')
            ->leftJoin('event as inverse', static fn (JoinClause $join) => $join->on('inverse.id', '=', 's.to_event_id')
                ->where('inverse.kind', 'reverse'))
            ->leftJoin('custody_recovery as cr', static fn (JoinClause $join) => $join->on('cr.event_id', '=', 'inverse.original_id')
                ->on('cr.event_id', '=', 's.from_event_id')->on('cr.tracked_unit_id', '=', 's.tracked_unit_id'))
            ->where(static fn (Builder $states) => $states->whereNull('s.to_event_id')->orWhereNotNull('s.holding_id'))
            ->selectRaw('coalesce(cr.origin_id, h.place_id, la.source_place_id) AS place_id, s.to_event_id, s.holding_id')
            ->orderByRaw('(s.to_event_id IS NULL) DESC, lower(s.ord_span) DESC')
            ->limit(1);
    }
}
