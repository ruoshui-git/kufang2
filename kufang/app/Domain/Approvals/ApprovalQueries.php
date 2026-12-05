<?php

namespace App\Domain\Approvals;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\MovementDisplay;
use App\Domain\Stock\WriteScope;
use Brick\Math\BigDecimal;

final class ApprovalQueries
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /**
     * @param  array<array-key, mixed>  $filter
     * @return array{rows: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function page(array $filter): array
    {
        $approvals = new Approvals($this->store, $this->access);
        $rows = [];
        foreach ($this->store->table('approval')->whereNull('event_id')->pluck('id') as $id) {
            try {
                $approval = $approvals->visible($id, new WriteScope($this->store, $this->access));
            } catch (ApiError $error) {
                if ($error->error !== 'NOT_FOUND') {
                    throw $error;
                }

                continue;
            }
            $rows[] = ['id' => $approval->id, 'command' => $approval->command, 'basisDigest' => $approval->basis_digest, 'status' => 'pending'];
        }

        return PageCursor::page($this->access, 'approvals:id-asc', $filter, $rows, static fn (array $row) => [$row['id']]);
    }

    /** @return array<string, mixed> */
    public function review(string $id): array
    {
        $scope = new WriteScope($this->store, $this->access);
        $approval = (new Approvals($this->store, $this->access))->visible($id, $scope);
        $basis = json_decode($approval->basis, true, 512, JSON_THROW_ON_ERROR);
        $input = json_decode($approval->input, true, 512, JSON_THROW_ON_ERROR);
        $reasons = [];
        if ($approval->command === 'count_confirm') {
            foreach ($this->store->table('count_row')->where('count_id', $input['countId'])->whereNotNull('reason')->get() as $row) {
                $reasons[Wire::canonical(Store::key($row))] = $row->reason;
            }
        }
        $rows = [];
        $totals = [];
        foreach ($basis['rows'] as $row) {
            $key = $row['key'];
            $scope->holdKey($key);
            $item = $this->store->table('item')->where('id', $key['itemId'])->first();
            $unit = $item->base_unit;
            $delta = BigDecimal::of($row['delta']);
            $totals[$unit] ??= ['increase' => BigDecimal::zero(), 'decrease' => BigDecimal::zero()];
            if ($delta->isNegative()) {
                $totals[$unit]['decrease'] = $totals[$unit]['decrease']->plus($delta->abs());
            } else {
                $totals[$unit]['increase'] = $totals[$unit]['increase']->plus($delta);
            }
            $rows[] = $row + ['baseUnit' => $unit, 'reason' => $reasons[Wire::canonical($key)] ?? null];
        }
        ksort($totals, SORT_STRING);
        $unitTotals = [];
        foreach ($totals as $unit => ['increase' => $increase, 'decrease' => $decrease]) {
            $unitTotals[] = [
                'baseUnit' => (string) $unit,
                'increase' => Wire::decimal($increase),
                'decrease' => Wire::decimal($decrease),
                'net' => Wire::decimal($increase->minus($decrease)),
                'touched' => Wire::decimal($increase->plus($decrease)),
            ];
        }

        return [
            'effectiveAt' => $basis['effectiveAt'],
            'placeIds' => array_column($basis['scope'], 'placeId'),
            'rows' => $rows,
            'totals' => $unitTotals,
            'display' => MovementDisplay::forKeys($this->store, $this->access, array_column($rows, 'key')),
            'reason' => $input['correction']['reason'] ?? $input['note'] ?? null,
            'canApprove' => $approval->event_id === null && $approval->proposer_id !== $this->access->actor,
        ];
    }
}
