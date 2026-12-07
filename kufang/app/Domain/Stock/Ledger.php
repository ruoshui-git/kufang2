<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Notifications\Notifications;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use stdClass;

final class Ledger
{
    private const BATCH_SIZE = 250;

    /** @param array<string, array<string, int>> $damageIndices */
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly array $damageIndices = []) {}

    /** @return array<array-key, mixed> */
    public static function key(string $place, string $item, ?string $lot, ?string $unit, string $condition): array
    {
        return ['placeId' => $place, 'itemId' => $item, 'lotId' => $lot, 'unitId' => $unit, 'condition' => $condition];
    }

    /**
     * @param  array<array-key, mixed>  $damage
     * @param  array<array-key, mixed>  $key
     * @return array<array-key, mixed>
     */
    public static function leg(array $key, string|BigDecimal $qty, array $damage = [], ?string $damageField = null): array
    {
        return ['key' => $key, 'qty' => Wire::decimal($qty), 'damage' => $damage, 'damageField' => $damageField];
    }

    /**
     * @param  array<array-key, mixed>  $audit
     * @param  array<array-key, mixed>|null  $checkout
     * @param  array<array-key, mixed>  $event
     * @param  array<array-key, mixed>  $lines
     * @param  array<string, stdClass>  $locks
     * @param  array<array-key, mixed>|null  $opening
     * @param  list<string>  $places
     * @param  array<array-key, mixed>|null  $recovery
     */
    public function publish(array $event, array $places, array $lines, array $locks, array $audit = [], ?array $checkout = null, ?array $recovery = null, ?array $opening = null): string
    {
        [$legs, $serials, $loans] = self::effects($lines);
        $this->validateDamageSources($legs, $event['effective_at']);
        $holdings = $this->holdings($legs, $event['kind'], $event['effective_at'], $event['recorded_at']);
        $id = (string) $this->store->table('event')->insertGetId($event + ['actor_id' => $this->access->actor]);
        foreach ($places as $place) {
            $this->store->table('event_place')->insert([
                'event_id' => $id, 'place_id' => $place,
                'path_at_post' => Wire::canonical(array_map(fn ($id) => $locks[$id]->code, array_reverse($this->access->path($place)))),
            ]);
        }
        if ($checkout !== null) {
            $this->store->table('loan')->insert(['checkout_id' => $id, 'member_id' => $checkout['memberId'], 'due_on' => $checkout['dueOn']]);
        }

        $lineRows = $allocations = $checkoutRows = $loanDeltas = [];
        foreach ($lines as $lineIndex => $line) {
            $lineNo = $lineIndex + 1;
            $lineRows[] = [
                'event_id' => $id, 'line_no' => $lineNo, 'item_id' => $line['itemId'],
                'entry_unit' => $line['entryUnit'], 'entered_qty' => $line['entered'],
                'factor' => $line['factor'], 'base_qty' => $line['base'],
                'purpose' => $line['purpose'], 'expiry_confirmed' => $line['confirmExpired'],
            ];
            foreach ($line['allocations'] as $allocationIndex => $allocation) {
                $allocationNo = $allocationIndex + 1;
                $coordinate = ['event_id' => $id, 'line_no' => $lineNo, 'allocation_no' => $allocationNo];
                $allocations[] = $coordinate + [
                    'item_id' => $line['itemId'], 'lot_id' => $allocation['lotId'], 'lot_revision' => $allocation['lotRevision'],
                    'tracked_unit_id' => $allocation['unitId'], 'qty' => $allocation['qty'],
                ];
                $loan = $allocation['loan'];
                if ($loan !== null) {
                    if ($loan['outcome'] === 'checkout') {
                        $checkoutRows[] = [
                            'id' => $loan['id'], 'checkout_id' => $id, 'line_no' => $lineNo, 'allocation_no' => $allocationNo,
                            'source_place_id' => $loan['origin'], 'lent' => $loan['qty'], 'remaining' => 0,
                        ];
                    }
                    $loanDeltas[] = $coordinate + [
                        'loan_allocation_id' => $loan['id'], 'outcome' => $loan['outcome'], 'qty' => $loan['qty'],
                    ];
                }
            }
        }
        $this->insertRows('event_line', $lineRows);
        $this->insertRows('allocation', $allocations);
        $this->insertRows('loan_allocation', $checkoutRows);
        $this->insertRows('loan_delta', $loanDeltas);

        $arrivals = [];
        $deltas = [];
        foreach ($legs as $leg) {
            $holding = $holdings[Wire::canonical($leg['key'])]['id'];
            $row = [
                'event_id' => $id, 'line_no' => $leg['line'], 'allocation_no' => $leg['allocation'],
                'effective_at' => $event['effective_at'], 'holding_id' => $holding, 'qty' => $leg['qty'],
            ];
            if ($leg['damage'] === []) {
                $deltas[] = $row;
                if (count($deltas) === self::BATCH_SIZE) {
                    $this->store->table('stock_delta')->insert($deltas);
                    $deltas = [];
                }

                continue;
            }
            // Keep delta identity allocation in leg order, and obtain the exact ID for each damage use.
            $this->insertRows('stock_delta', $deltas);
            $deltas = [];
            $effect = $this->store->table('stock_delta')->insertGetId($row);
            foreach ($leg['damage'] as $use) {
                $this->store->table('damage_use')->insert([
                    'effect_id' => $effect, 'arrival_id' => $use['deltaId'], 'qty' => $use['qty'],
                    'reverses_debit_id' => $use['undoOf'] ?? null,
                ]);
                $arrivals[$use['deltaId']] = true;
            }
        }
        $this->insertRows('stock_delta', $deltas);
        if ($recovery !== null) {
            $this->store->table('custody_recovery')->insert(['event_id' => $id] + $recovery);
        }
        if ($opening !== null) {
            $this->store->table('opening_revision')->insert(['event_id' => $id] + $opening);
        }

        foreach (array_keys($serials) as $unit) {
            $this->rebuildSerial($unit);
        }
        $this->projectHoldings($holdings, $event['kind']);
        $this->projectLoans(array_keys($loans), $event['kind']);
        $this->checkDamagePrefixes(array_keys($arrivals));
        $revisionIds = $places;
        foreach ($places as $place) {
            $room = $locks[$place]->room_id;
            if ($room !== null) {
                $revisionIds[] = $room;
            }
        }
        if ($opening !== null) {
            $revisionIds[] = $opening['room_id'];
        }
        (new Places($this->store, $this->access))->bump($revisionIds, $locks);
        $this->store->audit($this->access->actor, $event['recorded_at'], 'event', $id, 'post', $audit, $id);
        Notifications::event($this->store, $id, $event['kind'], $this->access->actor, $event['recorded_at']);

        return $id;
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertRows(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
            $this->store->table($table)->insert($chunk);
        }
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<array-key, mixed>
     */
    public static function effects(array $lines): array
    {
        $legs = [];
        $serials = [];
        $loans = [];
        foreach ($lines as $lineIndex => $line) {
            foreach ($line['allocations'] as $allocationIndex => $allocation) {
                foreach ($allocation['legs'] as $leg) {
                    $legs[] = $leg + ['line' => $lineIndex + 1, 'allocation' => $allocationIndex + 1, 'pointer' => $line['pointer']];
                }
                if ($allocation['unitId'] !== null) {
                    $serials[$allocation['unitId']] = true;
                }
                if ($allocation['loan'] !== null) {
                    $loans[$allocation['loan']['id']] = true;
                }
            }
        }

        return [$legs, $serials, $loans];
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @return array<array-key, mixed>
     */
    private function holdings(array $legs, string $kind, string $effective, string $recorded): array
    {
        $keys = [];
        foreach ($legs as $leg) {
            $keys[Wire::canonical($leg['key'])] = $leg['key'];
        }
        uasort($keys, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a), Wire::keyTuple($b)));
        $holdings = [];
        foreach (array_chunk($keys, self::BATCH_SIZE, true) as $batch) {
            $rows = $this->lockHoldings($batch);
            // The place guards serialize creation of keys with no holding row to lock.
            $missing = array_diff_key($batch, $rows);
            if ($missing !== []) {
                $this->store->table('holding')->insert(array_values(array_map(static fn ($key) => [
                    'place_id' => $key['placeId'], 'item_id' => $key['itemId'], 'condition' => $key['condition'],
                    'lot_id' => $key['lotId'], 'tracked_unit_id' => $key['unitId'], 'qty' => 0,
                ], $missing)));
                $rows += $this->lockHoldings($missing);
            }
            foreach ($batch as $identity => $key) {
                $holding = $rows[$identity];
                $holdings[$identity] = [
                    'id' => $holding->id, 'qty' => BigDecimal::of($holding->qty), 'withdrawn' => BigDecimal::zero(),
                ];
            }
        }

        $holdings = self::withdrawals($legs, $holdings, $kind);

        // Same-event credits cannot fund a historical gross debit even when its net is zero.
        if ($effective < $recorded) {
            foreach ($holdings as $holding) {
                if ($holding['withdrawn']->isPositive()) {
                    $book = $this->stockAt($holding['id'], $effective);
                    ApiError::require($holding['withdrawn']->isLessThanOrEqualTo($book),
                        $kind === 'reverse' ? 'DEPENDENCY' : 'NEGATIVE_PREFIX');
                }
            }
        }

        return $holdings;
    }

    /**
     * @param  array<string, array<array-key, mixed>>  $keys
     * @return array<string, stdClass>
     */
    private function lockHoldings(array $keys): array
    {
        $requested = [];
        foreach ($keys as $key) {
            $requested[] = $key + ['ordinal' => count($requested)];
        }
        $rows = $this->store->db->select(
            'SELECT h.* FROM jsonb_to_recordset(?::jsonb) AS k(
                "placeId" uuid, "itemId" uuid, "lotId" uuid, "unitId" uuid, condition text, ordinal integer
            ) JOIN holding h ON h.item_id = k."itemId" AND h.place_id = k."placeId" AND h.condition = k.condition
                AND h.lot_id IS NOT DISTINCT FROM k."lotId" AND h.tracked_unit_id IS NOT DISTINCT FROM k."unitId"
            ORDER BY k.ordinal FOR UPDATE OF h',
            [json_encode($requested, JSON_THROW_ON_ERROR)],
        );
        $holdings = [];
        foreach ($rows as $row) {
            $holdings[Wire::canonical(Store::key($row))] = $row;
        }

        return $holdings;
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @param  array<array-key, mixed>  $holdings
     * @return array<array-key, mixed>
     */
    public static function withdrawals(array $legs, array $holdings, string $kind): array
    {
        foreach ($legs as $leg) {
            $qty = BigDecimal::of($leg['qty']);
            if ($qty->isNegative()) {
                $identity = Wire::canonical($leg['key']);
                $gross = $holdings[$identity]['withdrawn']->minus($qty);
                ApiError::require($gross->isLessThanOrEqualTo($holdings[$identity]['qty']),
                    $kind === 'reverse' ? 'DEPENDENCY' : 'INSUFFICIENT_STOCK', $kind === 'reverse' ? null : $leg['pointer']);
                $holdings[$identity]['withdrawn'] = $gross;
            }
        }

        return $holdings;
    }

    /** @param array<array-key, mixed> $holdings */
    private function projectHoldings(array $holdings, string $kind): void
    {
        $totals = [[], []];
        foreach (array_chunk(array_column($holdings, 'id'), self::BATCH_SIZE) as $ids) {
            $prefixes = array_column($this->stockPrefixes($ids), null, 'id');
            foreach ($ids as $id) {
                $total = self::checkedStockTotal($prefixes[$id], $kind);
                $totals[(int) $total->isPositive()][] = ['id' => $id, 'qty' => Wire::decimal($total)];
            }
        }
        // Clear outgoing physical serial keys before publishing their destination.
        foreach ($totals as $rows) {
            foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
                $this->store->db->update(
                    'UPDATE holding h SET qty = p.qty
                    FROM jsonb_to_recordset(?::jsonb) AS p(id bigint, qty numeric) WHERE h.id = p.id',
                    [json_encode($chunk, JSON_THROW_ON_ERROR)],
                );
            }
        }
    }

    public function stockAt(int|string|null $holding, string $effective): BigDecimal
    {
        return BigDecimal::of($this->store->table('stock_delta')->where('holding_id', $holding)
            ->where('effective_at', '<=', $effective)->sum('qty'));
    }

    /** @param list<array{time:string,qty:BigDecimal}> $planned */
    public function stockPrefix(int|string|null $holding, string $kind, array $planned = []): BigDecimal
    {
        return self::checkedStockTotal($this->stockPrefixes([$holding], $planned)[0], $kind);
    }

    /**
     * @param  list<int|string|null>  $ids
     * @param  list<array{time:string,qty:BigDecimal}>  $planned  Hypothetical effects for a single holding.
     * @return list<stdClass>
     */
    private function stockPrefixes(array $ids, array $planned = []): array
    {
        return $this->store->db->select(
            'SELECT k.id, p.floor, p.total FROM jsonb_array_elements_text(?::jsonb) AS k(id)
            CROSS JOIN LATERAL (
                SELECT min(running) AS floor, sum(qty) AS total FROM (
                    SELECT qty, sum(qty) OVER (ORDER BY effective_at, hypothetical, ordinal) AS running FROM (
                        SELECT effective_at, event_id AS ordinal, 0 AS hypothetical, sum(qty) AS qty
                        FROM stock_delta WHERE holding_id = k.id::bigint GROUP BY effective_at, event_id
                        UNION ALL
                        SELECT effective_at, ordinal, 1, qty
                        FROM jsonb_to_recordset(?::jsonb) AS planned(effective_at timestamptz, ordinal bigint, qty numeric)
                    ) effects
                ) prefix
            ) p',
            [json_encode($ids, JSON_THROW_ON_ERROR), self::plannedRows($planned)],
        );
    }

    private static function checkedStockTotal(stdClass $prefix, string $kind): BigDecimal
    {
        ApiError::require(BigDecimal::of($prefix->floor)->isGreaterThanOrEqualTo(0),
            $kind === 'reverse' ? 'DEPENDENCY' : 'NEGATIVE_PREFIX');
        $total = BigDecimal::of($prefix->total);
        ApiError::require($total->isLessThan('1000000000000000'), 'UNREPRESENTABLE_QTY');

        return $total;
    }

    /** @param list<array{time:string,qty:BigDecimal}> $planned */
    private static function plannedRows(array $planned): string
    {
        $rows = [];
        foreach ($planned as $index => $delta) {
            $rows[] = ['effective_at' => $delta['time'], 'ordinal' => $index, 'qty' => Wire::decimal($delta['qty'])];
        }

        return Wire::canonical($rows);
    }

    /** @param list<int|string> $loans */
    private function projectLoans(array $loans, string $kind): void
    {
        foreach ($loans as $id) {
            $prefix = $this->store->db->selectOne(
                'SELECT min(running) AS floor, max(running) AS peak, sum(delta) AS total FROM (
                    SELECT sum(sum(d.qty)) OVER (ORDER BY e.effective_at, e.id) AS running, sum(d.qty) AS delta
                    FROM loan_delta d JOIN event e ON e.id = d.event_id
                    WHERE d.loan_allocation_id = ? GROUP BY e.effective_at, e.id
                ) AS prefix', [$id],
            );
            $lent = $this->store->table('loan_allocation')->where('id', $id)->value('lent');
            ApiError::require(BigDecimal::of($prefix->floor)->isGreaterThanOrEqualTo(0) && BigDecimal::of($prefix->peak)->isLessThanOrEqualTo($lent),
                $kind === 'reverse' ? 'DEPENDENCY' : 'NEGATIVE_PREFIX');
            $this->store->table('loan_allocation')->where('id', $id)->update(['remaining' => $prefix->total]);
        }
    }

    /** @param array<array-key, mixed> $lines */
    public function validateDamageAmounts(array $lines, string $kind): void
    {
        foreach ($lines as $line) {
            foreach ($line['allocations'] as $allocation) {
                foreach ($allocation['legs'] as $leg) {
                    $qty = BigDecimal::of($leg['qty']);
                    $needsUses = $leg['key']['condition'] === 'damaged' && ($qty->isNegative() || $kind === 'reverse');
                    if (! $needsUses) {
                        ApiError::require($leg['damage'] === [], 'ALLOCATION_MISMATCH', $leg['damageField']);

                        continue;
                    }
                    $sum = BigDecimal::zero();
                    foreach ($leg['damage'] as $use) {
                        $sum = $sum->plus($use['qty']);
                    }
                    ApiError::require($sum->isEqualTo($qty->negated()),
                        $kind === 'reverse' ? 'DEPENDENCY' : 'ALLOCATION_MISMATCH', $leg['damageField']);
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @param  array<array-key, BigDecimal>  $priorConsumption
     */
    public function validateDamageSources(array $legs, string $effective, array $priorConsumption = []): void
    {
        $consumed = [];
        foreach ($legs as $leg) {
            foreach ($leg['damage'] as $use) {
                $id = $use['deltaId'];
                $field = $leg['damageField'];
                $index = $field === null ? null : ($this->damageIndices[$field][$id] ?? null);
                $pointer = $index === null ? null : $field.'/'.$index;
                $arrival = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
                    ->where('d.id', $id)->select('d.*', 'h.place_id', 'h.item_id', 'h.condition', 'h.lot_id', 'h.tracked_unit_id')->first();
                ApiError::require($arrival !== null && Store::key($arrival) == $leg['key']
                    && BigDecimal::of($arrival->qty)->isPositive() && Wire::instant($arrival->effective_at) <= $effective,
                    'DEPENDENCY', $pointer);
                ApiError::require(! $this->store->table('damage_use')->where('effect_id', $id)->where('qty', '<', 0)->exists(), 'DEPENDENCY', $pointer);

                $used = $consumed[$id] ?? BigDecimal::of($this->store->table('damage_use')->where('arrival_id', $id)->sum('qty'));
                if (! isset($consumed[$id])) {
                    $used = $used->plus($priorConsumption[$id] ?? '0');
                }
                $consumed[$id] = $used->plus($use['qty']);
                ApiError::require(! $consumed[$id]->isNegative() && $consumed[$id]->isLessThanOrEqualTo($arrival->qty),
                    'DEPENDENCY', $pointer);
            }
        }
    }

    /** @param array<array-key, mixed> $arrivals */
    private function checkDamagePrefixes(array $arrivals): void
    {
        foreach ($arrivals as $arrival) {
            $this->damagePrefix($arrival);
        }
    }

    /** @param list<array{time:string,qty:BigDecimal}> $planned */
    public function damagePrefix(int|string $arrival, array $planned = []): void
    {
        $violates = $this->store->db->selectOne(
            'SELECT 1 FROM (
                SELECT sum(qty) OVER (ORDER BY effective_at, hypothetical, ordinal) AS consumed FROM (
                    SELECT d.effective_at, d.event_id AS ordinal, 0 AS hypothetical, sum(u.qty) AS qty
                    FROM damage_use u JOIN stock_delta d ON d.id = u.effect_id
                    WHERE u.arrival_id = ? GROUP BY d.effective_at, d.event_id
                    UNION ALL
                    SELECT effective_at, ordinal, 1, qty
                    FROM jsonb_to_recordset(?::jsonb) AS planned(effective_at timestamptz, ordinal bigint, qty numeric)
                ) effects
            ) AS p WHERE consumed < 0 OR consumed > (SELECT qty FROM stock_delta WHERE id = ?) LIMIT 1',
            [$arrival, self::plannedRows($planned), $arrival],
        );
        ApiError::require($violates === null, 'DEPENDENCY');
    }

    private function rebuildSerial(string $unit): void
    {
        $effects = $this->store->db->select(
            'WITH effects AS (
                SELECT d.event_id, d.holding_id, NULL::uuid AS loan_id, d.qty
                FROM stock_delta d JOIN holding h ON h.id = d.holding_id WHERE h.tracked_unit_id = ?
                UNION ALL
                SELECT d.event_id, NULL::bigint, la.id, d.qty
                FROM loan_delta d JOIN loan_allocation la ON la.id = d.loan_allocation_id
                JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no) = (la.checkout_id,la.line_no,la.allocation_no)
                WHERE a.tracked_unit_id = ?
            )
            SELECT e.id, e.kind, e.original_id, o.room_id,
                   (extract(epoch FROM e.effective_at) * 1000000 * 10000000000000000000 + e.id)::numeric AS ord,
                   x.holding_id, x.loan_id, sum(x.qty) AS qty
            FROM effects x JOIN event e ON e.id = x.event_id LEFT JOIN opening_revision o ON o.event_id = e.id
            GROUP BY e.id, o.room_id, x.holding_id, x.loan_id ORDER BY e.effective_at, e.id', [$unit, $unit],
        );
        $groups = [];
        foreach ($effects as $effect) {
            $groups[$effect->id][] = $effect;
        }
        $this->store->table('serial_presence')->where('tracked_unit_id', $unit)->delete();
        $positions = [];
        $interval = null;
        $terminal = null;
        foreach ($groups as $group) {
            $event = $group[0];
            foreach ($group as $effect) {
                $position = $effect->loan_id ?? $effect->holding_id;
                $qty = ($positions[$position]['qty'] ?? 0) + (int) $effect->qty;
                ApiError::require($qty === 0 || $qty === 1, 'DEPENDENCY');
                if ($qty === 0) {
                    unset($positions[$position]);
                } else {
                    $positions[$position] = ['qty' => $qty, 'holding' => $effect->holding_id, 'loan' => $effect->loan_id];
                }
            }
            ApiError::require(count($positions) <= 1, 'DEPENDENCY');
            $current = reset($positions);
            if ($interval !== null && $current !== false && $interval['holding_id'] === $current['holding'] && $interval['loan_allocation_id'] === $current['loan']) {
                continue;
            }
            if ($interval !== null) {
                $this->saveInterval($interval, $event);
                $interval = null;
                if ($current === false) {
                    $terminal = $event;
                }
            }
            if ($current !== false) {
                if ($terminal !== null) {
                    ApiError::require(
                        ($event->kind === 'custody_recovery' && $event->original_id === $terminal->id)
                        || ($event->kind === 'reverse' && $event->original_id === $terminal->id)
                        || ($event->kind === 'opening' && $terminal->kind === 'opening' && $terminal->room_id === $event->room_id),
                        'DEPENDENCY',
                    );
                    $terminal = null;
                }
                $interval = [
                    'tracked_unit_id' => $unit, 'from_event_id' => $event->id, 'ord_span' => $event->ord,
                    'holding_id' => $current['holding'], 'loan_allocation_id' => $current['loan'],
                ];
            }
        }
        if ($interval !== null) {
            $this->saveInterval($interval, null);
        }
    }

    /** @param array<array-key, mixed> $interval */
    private function saveInterval(array $interval, ?stdClass $end): void
    {
        $interval['ord_span'] = '['.$interval['ord_span'].','.($end->ord ?? '').')';
        $this->store->table('serial_presence')->insert($interval + ['to_event_id' => $end->id ?? null]);
    }
}
