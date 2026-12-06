<?php

namespace App\Domain\Loans;

use App\Domain\Access\Access;
use App\Domain\People\Attribution;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;

final class LoanQuery
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /** @return array<array-key, mixed> */
    public function loan(string $id): array
    {
        (new WriteScope($this->store, $this->access))->wholeEvent($id);
        $loan = $this->store->table('loan as l')->join('event as e', 'e.id', '=', 'l.checkout_id')
            ->where('l.checkout_id', $id)->where('e.effective_at', '<=', $this->now)->first(['l.*']);
        ApiError::require($loan !== null, 'NOT_FOUND');

        $result = [
            'checkoutId' => $id, 'memberId' => $loan->member_id, 'dueOn' => $loan->due_on,
            'allocations' => $this->store->loan()->where('la.checkout_id', $id)->orderBy('la.line_no')->orderBy('la.allocation_no')
                ->addSelect(['remaining_at_cutoff' => $this->store->table('loan_delta as d')
                    ->join('event as effect', 'effect.id', '=', 'd.event_id')
                    ->whereColumn('d.loan_allocation_id', 'la.id')->where('effect.effective_at', '<=', $this->now)
                    ->selectRaw('coalesce(sum(d.qty),0)')])->get()->map(static fn ($row) => [
                        'id' => $row->id, 'origin' => $row->source_place_id, 'itemId' => $row->item_id,
                        'lotId' => $row->lot_id, 'unitId' => $row->tracked_unit_id,
                        'lent' => Wire::decimal($row->lent), 'remaining' => Wire::decimal($row->remaining_at_cutoff),
                    ])->all(),
        ];

        $activity = (new Attribution($this->store, $this->access))->read($id)['activity'];
        if ($activity !== null) {
            $result['activity'] = $activity;
        }

        return $result;
    }
}
