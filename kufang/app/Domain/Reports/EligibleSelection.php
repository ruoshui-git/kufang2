<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Catalog\ReceiptOptions;
use App\Domain\Counts\CountBrowse;
use App\Domain\Loans\LoanBrowse;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\DamageArrivals;
use Brick\Math\BigDecimal;

final class EligibleSelection
{
    private const ACTIONS = [
        'stock' => 'receipt|issue|transfer|lend',
        'expiry' => 'receipt|issue|transfer|lend',
        'damage' => 'repair|dispose',
        'loans' => 'settle',
    ];

    public const QUERY_BYTES = 6144;

    /** @var array<string,array<string,list<array<string,mixed>>>> */
    private array $damage = [];

    /** @var array<string,array<string,mixed>|null> */
    private array $loans = [];

    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /** @param array<array-key,mixed> $raw
     * @return array{rows:list<array<string,mixed>>}
     */
    public function read(array $raw): array
    {
        $view = Wire::normalize($raw['view'] ?? null, implode('|', array_keys(self::ACTIONS)), '/view');
        $action = Wire::normalize($raw['action'] ?? null, self::ACTIONS[$view], '/action');
        $keys = self::rowKeys($raw['rowIds'] ?? null, $view);
        unset($raw['view'], $raw['action'], $raw['rowIds']);
        foreach (['cursor', 'limit'] as $field) {
            ApiError::require(! array_key_exists($field, $raw), 'INVALID_FIELD', '/'.$field);
        }
        $query = OperatorReportQuery::normalize($view, $raw + ['profile' => 'operator'], http: true);
        $historical = isset($query['asOf']) || isset($query['asOfDay']);
        $stockless = $query['stockless'] ?? false;
        $visibility = new ReportAccess($this->store, $this->access, $this->now);
        $visibility->authorize($view, $query);
        $places = $visibility->places($query);
        // The stockless relation requires independent catalog authority even before it can enumerate rows.
        if ($stockless) {
            foreach (array_keys($keys) as $tuple) {
                $this->access->visibleItem(json_decode((string) $tuple, true, flags: JSON_THROW_ON_ERROR)[1]);
            }
            ApiError::require($this->access->mode('catalog_read') === 'direct' && $places !== [], 'FORBIDDEN');
        }
        $cutoff = ReportQuery::cutoff($query, $this->now, check: false);
        $selected = array_fill_keys(array_keys($keys), true);
        $relation = $view === 'loans'
            ? (new ReportDocuments($this->store, $this->access, $visibility, $view, $query, $cutoff, $places, $historical))->selectedLoans($selected)
            : (new ReportStock($this->store, $this->access, $view, $query, $cutoff, $places))->rows($selected);
        $rows = [];
        foreach ($relation as $row) {
            $key = is_array($row['id']) ? Wire::canonical($row['id']) : $row['id'];
            if (isset($keys[$key]) && ($row['_matchesFacet'] ?? true)) {
                $rows[$key] = $row;
                if (count($rows) === count($keys)) {
                    break;
                }
            }
        }
        ApiError::require(count($rows) === count($keys), 'NOT_FOUND');

        ApiError::require(! $stockless || $action === 'receipt', 'INVALID_FIELD', '/action');
        foreach ($rows as $row) {
            $origins = $action === 'receipt' ? $places : array_column($row['_selection'] ?? [], 'placeId');
            ApiError::require(array_any($origins, fn (string $place): bool => $this->mode($action, $place) !== 'deny'), 'FORBIDDEN');
        }
        ApiError::require(! $historical, 'INVALID_FIELD', '/action');

        return ['rows' => $this->options($action, $keys, $rows, $places)];
    }

    /** @return array<array-key,string> Raw relation key to transport ID */
    private static function rowKeys(mixed $raw, string $view): array
    {
        $ids = explode(',', Wire::normalize($raw, 'nonempty', '/rowIds'));
        $keys = [];
        foreach ($ids as $index => $id) {
            $field = '/rowIds/'.$index;
            if ($view === 'loans') {
                $parts = explode(':', $id);
                ApiError::require(count($parts) === 1 || (count($parts) === 3
                    && preg_match('/\A[1-9][0-9]{0,9}:[1-9][0-9]{0,9}\z/', $parts[1].':'.$parts[2]) === 1), 'INVALID_FIELD', $field);
                Wire::normalize($parts[0], 'event', $field);
                $key = $id;
            } else {
                $key = Wire::decode64($id);
                $tuple = $key === null ? null : json_decode($key, true);
                ApiError::require(is_array($tuple) && array_is_list($tuple) && count($tuple) === 4, 'INVALID_FIELD', $field);
                foreach (['?uuid', 'uuid', '?uuid', '?uuid'] as $offset => $rule) {
                    Wire::normalize($tuple[$offset], $rule, $field);
                }
                ApiError::require(Wire::canonical($tuple) === $key, 'INVALID_FIELD', $field);
            }
            ApiError::require(! isset($keys[$key]), 'INVALID_FIELD', $field);
            $keys[$key] = $id;
        }
        ApiError::require(count($keys) <= 50, 'LIMIT');

        return $keys;
    }

    private function mode(string $action, string $place): string
    {
        $mode = $this->access->mode($action, $place);

        return $mode === 'direct' || ($mode === 'approval' && $action === 'dispose') ? $mode : 'deny';
    }

    /**
     * @param  array<array-key,string>  $keys
     * @param  array<array-key,array<string,mixed>>  $rows
     * @param  list<string>  $places
     * @return list<array<string,mixed>>
     */
    private function options(string $action, array $keys, array $rows, array $places): array
    {
        $eligiblePlaces = match ($action) {
            'receipt' => array_intersect($places, array_column(array_filter(
                (new ReceiptOptions($this->store, $this->access))->places(), static fn (array $place) => $place['selectable'],
            ), 'id')),
            'issue', 'transfer', 'lend' => (new CountBrowse($this->store, $this->access, $this->now))->operationPlaces($action),
            default => [],
        };
        $retired = $action === 'settle' ? [] : $this->store->table('item')
            ->whereIn('id', array_unique(array_map(static fn ($row) => $row['id'][1], $rows)))
            ->where('retired', true)->pluck('id')->all();
        $retired = array_fill_keys($retired, true);
        $eligible = array_fill_keys($eligiblePlaces, true);
        $distinct = $result = [];
        foreach ($keys as $key => $id) {
            $row = $rows[$key];
            $item = array_key_first($row['itemIds']);
            $options = match (true) {
                $action === 'settle' => $this->settlement($row['_selection']),
                isset($retired[$item]) => [],
                $action === 'receipt' => $eligible === [] ? [] : [self::option($item, $row['cells']['baseUnit'], 'direct')],
                default => $this->physical($action, $row, $eligible),
            };
            $unique = [];
            foreach ($options as $option) {
                $identity = Wire::canonical($option['loanAllocationId'] ?? $option['damageDeltaId']
                    ?? ($option['holdingKey'] === null ? $option['itemId'] : Wire::keyTuple($option['holdingKey'])));
                $unique[$identity] = $option;
                $distinct[$identity] = true;
                ApiError::require(count($distinct) <= 200, 'LIMIT');
            }
            $result[] = ['rowId' => $id, 'status' => $unique === [] ? 'unavailable' : 'eligible', 'options' => array_values($unique)];
        }

        return $result;
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  array<string,true>  $eligible
     * @return iterable<array<string,mixed>>
     */
    private function physical(string $action, array $row, array $eligible): iterable
    {
        $arrivalsRequired = in_array($action, ['repair', 'dispose'], true);
        foreach ($row['_selection'] ?? [] as $source) {
            $place = $source['placeId'];
            $mode = $this->mode($action, $place);
            if ($mode === 'deny' || (! $arrivalsRequired && ! isset($eligible[$place]))) {
                continue;
            }
            $item = $source['itemId'];
            $unit = $row['cells']['baseUnit'];
            $key = ['condition' => 'fit'] + array_intersect_key($source, array_flip(['placeId', 'itemId', 'lotId', 'unitId']));
            if (! $arrivalsRequired && BigDecimal::of($source['available'])->isPositive()) {
                yield self::option($item, $unit, $mode, $key, $source['available']);
            }
            if (($arrivalsRequired || $action === 'transfer') && BigDecimal::of($source['damaged'])->isPositive()) {
                $key['condition'] = 'damaged';
                $arrivals = $this->damage($key);
                if ($arrivalsRequired) {
                    foreach ($arrivals as $arrival) {
                        yield self::option($item, $unit, $mode, $key, $arrival['remaining'], damage: $arrival['arrivalDeltaId']);
                    }
                } elseif ($arrivals !== []) {
                    $balance = BigDecimal::sum(...array_column($arrivals, 'remaining'));
                    yield self::option($item, $unit, $mode, $key, Wire::decimal(BigDecimal::min($balance, $source['damaged'])));
                }
            }
        }

    }

    /** @param array<string,mixed> $key
     * @return list<array<string,mixed>>
     */
    private function damage(array $key): array
    {
        $item = $key['itemId'];
        if (! isset($this->damage[$item])) {
            $this->damage[$item] = [];
            foreach ((new DamageArrivals($this->store, $this->access, $this->now))->rows(item: $item) as $row) {
                $this->damage[$item][Wire::canonical(Wire::keyTuple($row['key']))][] = $row;
            }
        }

        return $this->damage[$item][Wire::canonical(Wire::keyTuple($key))] ?? [];
    }

    /** @param list<array{allocationId:string,placeId:string,outstanding:string}> $sources
     * @return iterable<array<string,mixed>>
     */
    private function settlement(array $sources): iterable
    {
        $reader = new LoanBrowse($this->store, $this->access, $this->now);
        foreach ($sources as $source) {
            if ($this->mode('settle', $source['placeId']) !== 'direct' || ! BigDecimal::of($source['outstanding'])->isPositive()) {
                continue;
            }
            $id = $source['allocationId'];
            if (! array_key_exists($id, $this->loans)) {
                $page = $reader->eligible(['allocationId' => $id, 'placeId' => null, 'q' => null, 'limit' => 1, 'cursor' => null]);
                $this->loans[$id] = $page['rows'][0] ?? null;
            }
            $loan = $this->loans[$id];
            if ($loan['eligible'] ?? false) {
                yield self::option($loan['itemId'], $loan['baseUnit'], 'direct', remaining: $loan['remaining'], loan: $id);
            }
        }

    }

    /** @param array<string,mixed>|null $key
     * @return array<string,mixed>
     */
    private static function option(string $item, string $unit, string $mode, ?array $key = null, ?string $remaining = null, ?string $loan = null, ?string $damage = null): array
    {
        return [
            'itemId' => $item, 'holdingKey' => $key, 'loanAllocationId' => $loan, 'damageDeltaId' => $damage,
            'remaining' => $remaining, 'baseUnit' => $unit, 'mode' => $mode,
        ];
    }
}
