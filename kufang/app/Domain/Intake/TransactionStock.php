<?php

namespace App\Domain\Intake;

use App\Domain\Counts\Counts;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Ledger;
use Brick\Math\BigDecimal;

final class TransactionStock
{
    /** @var array<array-key, mixed> */
    private array $stock = [];

    /** @var array<array-key, mixed> */
    private array $damage = [];

    /** @var array<string, string> */
    private array $boundaries = [];

    /** @var array<array-key, mixed> */
    private array $balances = [];

    /** @var array<array-key, mixed> */
    private array $arrivals = [];

    public function __construct(private readonly Store $store) {}

    /** @param list<string> $places */
    public function boundary(array $places, string $effective): void
    {
        foreach ($places as $place) {
            ApiError::require($effective >= ($this->boundaries[$place] ?? ''), 'COUNT_BOUNDARY');
        }
    }

    /**
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function baseline(Counts $counts, array $places, string $effective): array
    {
        $rows = $counts->baseline($places, $effective);
        foreach ($places as $place) {
            foreach ($this->stock[$place] ?? [] as $id => $stock) {
                foreach ($stock['deltas'] as $delta) {
                    if ($delta['time'] > $effective) {
                        continue;
                    }
                    $rows[$id] ??= ['key' => $stock['key'], 'baseline' => '0', 'observed' => null, 'reason' => null, 'damageFrom' => []];
                    $rows[$id]['baseline'] = Wire::decimal(BigDecimal::of($rows[$id]['baseline'])->plus($delta['qty']));
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $keys
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    public function before(array $keys, array $rows): array
    {
        $unique = [];
        foreach ($keys as $key) {
            $unique[Wire::canonical($key)] = $key;
        }
        uasort($unique, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a), Wire::keyTuple($b)));
        $holdings = [];
        foreach ($unique as $id => $key) {
            $lot = $key['lotId'];
            $holdings[] = [
                'key' => $key, 'qty' => $rows[$id]['baseline'] ?? Wire::decimal($this->current($key, $id)),
                'lotRevision' => $lot === null ? null : $this->store->lot($lot)->revision,
            ];
        }

        return $holdings;
    }

    /** @param array<array-key, mixed> $key */
    private function current(array $key, string $id): BigDecimal
    {
        return $this->balances[$id] ??= BigDecimal::of($this->store->holding($key)->value('qty') ?? '0');
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @return array<array-key, mixed>
     */
    public function damageSources(Ledger $ledger, array $legs, string $effective): array
    {
        $ids = [];
        $prior = [];
        foreach ($legs as $leg) {
            foreach ($leg['damage'] as $use) {
                $id = $use['deltaId'];
                $ids[$id] = true;
                $prior[$id] ??= $this->sum($this->damage[$id] ?? []);
            }
        }
        $ledger->validateDamageSources($legs, $effective, $prior);
        $ids = array_keys($ids);
        usort($ids, static fn ($a, $b) => Wire::compareTuple([strlen((string) $a), (string) $a], [strlen((string) $b), (string) $b]));
        $before = [];
        foreach ($ids as $id) {
            $this->arrivals[$id] ??= BigDecimal::of($this->store->table('stock_delta')->where('id', $id)->value('qty'));
            $used = $this->store->table('damage_use')->where('arrival_id', $id)->sum('qty');
            $remaining = $this->arrivals[$id]->minus($used)->minus($prior[$id]);
            $before[] = ['deltaId' => (string) $id, 'remaining' => Wire::decimal($remaining)];
        }

        return $before;
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @return array<array-key, mixed>
     */
    public function gross(array $legs, string $kind): array
    {
        $holdings = [];
        foreach ($legs as $leg) {
            $key = $leg['key'];
            $id = Wire::canonical($key);
            $holdings[$id] ??= ['key' => $key, 'qty' => $this->current($key, $id), 'withdrawn' => BigDecimal::zero()];
        }
        uasort($holdings, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));

        return Ledger::withdrawals($legs, $holdings, $kind);
    }

    /**
     * Durable histories are grouped by native event. Hypothetical events sort
     * after durable events at the same instant and keep their plan order.
     *
     * @param  array<array-key, mixed>  $holdings
     * @param  array<array-key, mixed>  $legs
     */
    public function prefixes(Ledger $ledger, array $holdings, array $legs, string $kind, string $effective, string $now): void
    {
        [$stock, $damage] = $this->net($legs);
        foreach ($holdings as $id => $holding) {
            $key = $holding['key'];
            $entry = $this->store->holding($key)->value('id');
            $prior = $this->stock[$key['placeId']][$id]['deltas'] ?? [];
            if ($effective < $now && $holding['withdrawn']->isPositive()) {
                $book = $ledger->stockAt($entry, $effective)->plus($this->sum($prior, $effective));
                ApiError::require($holding['withdrawn']->isLessThanOrEqualTo($book), 'NEGATIVE_PREFIX');
            }
            $ledger->stockPrefix($entry, $kind, [...$prior, ['time' => $effective, 'qty' => $stock[$id]['qty']]]);
        }
        foreach ($damage as $id => $qty) {
            $ledger->damagePrefix($id, [...($this->damage[$id] ?? []), ['time' => $effective, 'qty' => $qty]]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @param  list<string>  $countPlaces
     */
    public function advance(array $legs, string $effective, array $countPlaces): void
    {
        [$stock, $damage] = $this->net($legs);
        foreach ($stock as $id => $effect) {
            $key = $effect['key'];
            $this->balances[$id] = $this->current($key, $id)->plus($effect['qty']);
            $entry = &$this->stock[$key['placeId']][$id];
            $entry['key'] = $key;
            $entry['deltas'][] = ['time' => $effective, 'qty' => $effect['qty']];
            unset($entry);
        }
        foreach ($damage as $id => $qty) {
            $this->damage[$id][] = ['time' => $effective, 'qty' => $qty];
        }
        foreach ($countPlaces as $place) {
            $this->boundaries[$place] = $effective;
        }
    }

    /**
     * @param  array<array-key, mixed>  $legs
     * @return array<array-key, mixed>
     */
    private function net(array $legs): array
    {
        $stock = $damage = [];
        foreach ($legs as $leg) {
            $id = Wire::canonical($leg['key']);
            $stock[$id] ??= ['key' => $leg['key'], 'qty' => BigDecimal::zero()];
            $stock[$id]['qty'] = $stock[$id]['qty']->plus($leg['qty']);
            foreach ($leg['damage'] as $use) {
                $id = $use['deltaId'];
                $damage[$id] = ($damage[$id] ?? BigDecimal::zero())->plus($use['qty']);
            }
        }

        return [$stock, $damage];
    }

    /** @param array<array-key, mixed> $rows */
    private function sum(array $rows, ?string $cutoff = null): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($rows as $row) {
            if ($cutoff === null || $row['time'] <= $cutoff) {
                $total = $total->plus($row['qty']);
            }
        }

        return $total;
    }
}
