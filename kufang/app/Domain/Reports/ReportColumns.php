<?php

namespace App\Domain\Reports;

final class ReportColumns
{
    public const VIEWS = ['stock', 'expiry', 'locations', 'damage', 'loans', 'movements', 'counts', 'activities', 'reconciliation'];

    public const STOCK = ['stock', 'expiry', 'locations', 'damage', 'reconciliation'];

    public const STOCK_COUNTS = ['locationCount', 'lotCount', 'placeCodePath'];

    public const PERIOD = ['loans', 'movements', 'counts', 'activities', 'reconciliation'];

    public const LABELS = [
        'stock' => '库存', 'expiry' => '效期', 'locations' => '库位', 'damage' => '损坏',
        'loans' => '借用', 'movements' => '流动记录', 'counts' => '盘点', 'activities' => '活动',
        'reconciliation' => '库存收支',
    ];

    private const HEADERS = [
        'itemCode' => '物品编号', 'itemName' => '物品名称', 'place' => '库位', 'lot' => '批次',
        'serial' => '序列号', 'baseUnit' => '单位', 'available' => '可用', 'loaned' => '借出',
        'damaged' => '损坏', 'total' => '合计', 'onHand' => '在库', 'first' => '有效期起',
        'last' => '有效期止', 'expiry' => '效期状态', 'recordId' => '单号', 'effectiveAt' => '生效时间',
        'member' => '借用人', 'dueOn' => '应还日期', 'state' => '状态', 'lent' => '借出',
        'outstanding' => '未归还', 'kind' => '类型', 'activity' => '活动', 'touched' => '流动数量',
        'netAvailable' => '可用变化', 'lineCount' => '观察数', 'difference' => '盘点差异',
        'type' => '类型', 'from' => '开始日期', 'through' => '结束日期', 'archived' => '归档',
        'movementCount' => '流动记录数', 'loanCount' => '借用记录数', 'opening' => '期初',
        'incoming' => '入库', 'outgoing' => '出库', 'adjustments' => '调整', 'closing' => '期末',
        'line' => '行号', 'allocation' => '分配号', 'siteDay' => '业务日期', 'dueState' => '到期状态',
        'note' => '备注', 'placeCodePath' => '库位路径', 'placeLabel' => '库位名称',
        'category' => '类别', 'remainingDays' => '剩余天数', 'expiryMonth' => '效期月份',
        'sourcePlace' => '来源', 'destinationPlace' => '去向', 'origin' => '借出库位',
        'itemCount' => '物品种数', 'availableIn' => '可用增加', 'availableOut' => '可用减少',
        'siteMonth' => '业务月份', 'increase' => '盘盈', 'decrease' => '盘亏',
        'locationCount' => '库位数', 'lotCount' => '批次数',
    ];

    public const VALUES = [
        'available' => '可用', 'loaned' => '借出', 'damaged' => '损坏',
        'valid' => '有效', 'expired' => '过期', 'uncertain' => '效期不确定', 'unknown' => '未知',
        'soon' => '即将到期', 'none' => '无批次',
        'outstanding' => '未归还', 'settled' => '已结清', 'overdue' => '逾期', 'dated' => '有应还日期', 'undated' => '无应还日期',
        'receipt' => '入库', 'issue' => '出库', 'transfer' => '移库', 'checkout' => '借出', 'settle' => '归还结算',
        'damage' => '报损', 'repair' => '修复', 'reverse' => '冲销', 'correction' => '更正',
        'provenance' => '来源更正', 'custody_recovery' => '找回', 'opening_declaration' => '声明期初',
        'distribution' => '发放', 'dispose' => '处置', 'loss' => '遗失',
        'records' => '按单据', 'lines' => '按明细', 'all' => '全部',
    ];

    public const KINDS = 'receipt|issue|transfer|checkout|settle|damage|repair|opening_declaration|reverse|correction|provenance|custody_recovery';

    /** @return list<string> */
    public static function metrics(string $view, bool $operator = false): array
    {
        return match ($view) {
            'stock', 'locations' => ['available', 'loaned', 'damaged', 'total'],
            'expiry' => ['onHand'],
            'damage' => ['damaged'],
            'loans' => ['lent', 'outstanding'],
            'movements' => $operator ? ['touched', 'netAvailable', 'availableIn', 'availableOut'] : ['touched', 'netAvailable'],
            'counts' => $operator ? ['difference', 'increase', 'decrease'] : ['difference'],
            'reconciliation' => ['opening', 'incoming', 'outgoing', 'adjustments', 'closing'],
            default => [],
        };
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    public static function defaults(string $view, array $query): array
    {
        $trace = ['itemCode', 'itemName', 'place', 'lot', 'serial', 'baseUnit'];
        $record = match ($view) {
            'stock', 'damage', 'reconciliation' => $trace,
            'expiry' => ['itemCode', 'itemName', 'place', 'lot', 'first', 'last', 'expiry', 'baseUnit'],
            'locations' => ['place', 'itemCode', 'itemName', 'lot', 'serial', 'baseUnit'],
            'loans' => ['recordId', 'effectiveAt', 'member', 'dueOn', 'state'],
            'movements' => ['recordId', 'effectiveAt', 'kind', 'activity'],
            'counts' => ['recordId', 'effectiveAt', 'lineCount'],
            'activities' => ['activity', 'type', 'from', 'through', 'archived', 'movementCount', 'loanCount'],
            default => throw new \LogicException('Unknown report view'),
        };
        if (in_array($view, self::STOCK, true)) {
            $grain = ['place' => 'locationDetail', 'lot' => 'lotDetail', 'serial' => 'serialDetail'];
            $record = array_values(array_filter($record, static fn ($key) => ! isset($grain[$key]) || $query[$grain[$key]]));
        }
        if (($query['layout'] ?? null) === 'lines') {
            $record = [...$record, 'line', 'allocation', 'itemCode', 'itemName', 'lot', 'serial', 'baseUnit'];
        }

        return [...$record, ...self::metrics($view)];
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    public static function operatorDefaults(string $view, array $query): array
    {
        $place = $query['locationDetail'] ? ['place'] : [];
        $lot = $query['lotDetail'] ? ['lot'] : [];
        $serial = $query['serialDetail'] ? ['serial'] : [];

        return match ($view) {
            'stock' => ['itemName', 'itemCode', 'available', 'baseUnit', 'category',
                ...($query['locationDetail'] ? ['placeCodePath', 'placeLabel'] : []), ...$lot, ...$serial,
                ...(self::stockItemGrain($view, $query) ? self::STOCK_COUNTS : [])],
            'locations' => ['itemName', 'itemCode', 'place', ...$lot, ...$serial, 'total', 'baseUnit'],
            'expiry' => ['itemName', 'itemCode', 'category', 'lot', ...$serial, 'first', 'last', 'remainingDays', 'onHand', 'baseUnit', ...$place],
            'damage' => ['itemName', 'itemCode', 'damaged', 'baseUnit', ...$lot, ...$serial, ...$place],
            default => self::defaults($view, $query),
        };
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    private static function operatorColumns(string $view, array $query): array
    {
        if (($query['profile'] ?? null) !== 'operator') {
            return [];
        }
        if (! in_array($view, self::STOCK, true)) {
            $place = ['placeCodePath', 'placeLabel'];

            return match ($view) {
                'movements' => ['sourcePlace', 'destinationPlace', 'itemCount', 'availableIn', 'availableOut', 'siteMonth', 'category', ...$place],
                'loans' => ['origin', 'itemCount', 'activity', 'siteMonth', 'category', ...$place],
                'counts' => ['increase', 'decrease', 'category', ...$place],
                default => [],
            };
        }

        return [
            'category',
            ...($query['locationDetail'] ? ['placeCodePath', 'placeLabel'] : []),
            ...(self::stockItemGrain($view, $query) ? self::STOCK_COUNTS : []),
            ...($view === 'expiry' ? ['remainingDays', 'expiryMonth', ...($query['serialDetail'] ? ['serial'] : [])] : []),
        ];
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    public static function groups(string $view, array $query): array
    {
        if (in_array($view, self::STOCK, true)) {
            return [
                ...array_values(array_intersect(['place', 'itemCode', 'lot', 'baseUnit', 'expiry'], self::defaults($view, $query))),
                ...array_values(array_diff(self::operatorColumns($view, $query), ['remainingDays', 'serial', 'locationCount', 'lotCount'],
                    self::stockItemGrain($view, $query) ? ['placeCodePath'] : [])),
            ];
        }
        $groups = match ($view) {
            'loans' => ['siteDay', 'state', 'dueState'],
            'movements' => ['siteDay', 'kind', 'activity'],
            'counts' => ['siteDay'],
            'activities' => ['type', 'archived'],
            default => throw new \LogicException('Unknown report view'),
        };
        if (($query['profile'] ?? null) === 'operator') {
            $groups = [...$groups, ...match ($view) {
                'movements' => ['siteMonth', ...(($query['layout'] ?? null) === 'lines' ? ['sourcePlace', 'destinationPlace', 'category'] : [])],
                'loans' => ['member', 'activity', 'siteMonth', ...(($query['layout'] ?? null) === 'lines' ? ['origin', 'category'] : [])],
                default => [],
            }];
        }

        return ($query['layout'] ?? null) === 'lines' ? [...$groups, 'itemCode', 'baseUnit'] : $groups;
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    public static function available(string $view, array $query): array
    {
        $optional = match ($view) {
            'loans' => ['siteDay', 'dueState', 'note'],
            'movements', 'counts' => ['siteDay', 'note'],
            'stock' => ['note'],
            default => [],
        };

        return [...self::defaults($view, $query), ...$optional, ...self::operatorColumns($view, $query)];
    }

    /** @param array<string,mixed> $query
     * @return list<string>
     */
    public static function sorts(string $view, array $query): array
    {
        return match ($view) {
            'counts' => ['effectiveAt', 'recordId'],
            'activities' => ['from', 'activity', 'type'],
            default => array_values(array_diff(self::available($view, $query),
                in_array($view, ['loans', 'movements'], true) && $query['layout'] === 'records' ? self::metrics($view, true) : [],
                ['sourcePlace', 'destinationPlace', 'origin', 'locationCount', 'lotCount'],
                self::stockItemGrain($view, $query) ? ['placeCodePath'] : [])),
        };
    }

    /** @return array{key:string,label:string,type:string} */
    public static function column(string $view, string $key): array
    {
        $label = match ([$view, $key]) {
            ['loans', 'recordId'] => '借用单号',
            ['loans', 'effectiveAt'] => '借出时间',
            ['counts', 'recordId'] => '盘点单号',
            default => self::HEADERS[$key],
        };
        $type = match (true) {
            in_array($key, self::metrics($view, true), true) => 'quantity',
            in_array($key, ['lineCount', 'line', 'allocation', 'movementCount', 'loanCount', 'itemCount', 'locationCount', 'lotCount'], true) => 'count',
            in_array($key, ['first', 'last', 'siteDay', 'dueOn', 'from', 'through'], true) => 'date',
            $key === 'effectiveAt' => 'instant',
            $key === 'archived' => 'boolean',
            default => 'text',
        };

        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    /** @param array<string,mixed> $query */
    public static function stockItemGrain(string $view, array $query): bool
    {
        return $view === 'stock' && ($query['profile'] ?? null) === 'operator'
            && ! (($query['locationDetail'] ?? false) || ($query['lotDetail'] ?? false) || ($query['serialDetail'] ?? false));
    }
}
