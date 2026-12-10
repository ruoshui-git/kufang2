<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Shared\Store;

final class ReportRestrictions
{
    private const LABELS = [
        'placeId' => '库位范围', 'itemId' => '物品', 'lotId' => '批次', 'unitId' => '序列号',
        'q' => '搜索', 'from' => '起始日期', 'through' => '结束日期', 'stockStatus' => '库存状态',
        'expiry' => '效期状态', 'layout' => '显示方式', 'state' => '借用状态', 'due' => '应还状态',
        'memberId' => '借用人', 'activityId' => '活动', 'recordId' => '单据',
        'kind' => '业务类型', 'purpose' => '出库用途', 'typeId' => '活动类型', 'includeArchived' => '包含已归档',
        'locationDetail' => '库位明细', 'lotDetail' => '批次明细', 'serialDetail' => '序列号明细',
    ];

    /** @param array<string,mixed> $query
     * @return list<array{key:string,label:string,value:string}>
     */
    public static function list(Store $store, Access $access, string $view, array $query, string $cutoff, bool $historical, bool $export): array
    {
        $result = [
            ['key' => 'mode', 'label' => '模式', 'value' => $historical ? '历史查询' : '当前查询'],
            ['key' => 'asOf', 'label' => '生效截止', 'value' => $cutoff],
        ];
        if (isset($query['asOfDay'])) {
            $result[] = ['key' => 'asOfDay', 'label' => '截止日期', 'value' => $query['asOfDay']];
        }
        foreach (self::LABELS as $key => $label) {
            if (($key !== 'placeId' && ! isset($query[$key])) || ($key === 'placeId' && isset($query['placeIds']))) {
                continue;
            }
            $value = $query[$key] ?? null;
            $display = match ($key) {
                'placeId' => $value === null ? '所有可查看库位' : $access->places[$value]->label,
                'itemId' => self::label($store, 'item', $value, 'name'),
                'lotId' => self::label($store, 'lot', $value, 'code'),
                'unitId' => self::label($store, 'tracked_unit', $value, 'asset_tag'),
                'memberId' => self::label($store, 'member', $value, 'display_name'),
                'activityId' => self::label($store, 'activity', $value, 'label'),
                'typeId' => self::label($store, 'activity_type', $value, 'label'),
                'stockStatus', 'expiry', 'layout', 'state', 'due', 'kind', 'purpose' => ReportColumns::VALUES[$value],
                default => is_bool($value) ? ($value ? '是' : '否') : $value,
            };
            $result[] = ['key' => $key, 'label' => $label, 'value' => $display];
        }
        if (($query['profile'] ?? null) === 'operator') {
            $result = [...$result, ...self::operator($store, $access, $query)];
        }
        $intrinsic = match ($view) {
            'expiry' => '有批次的正数在库数量',
            'locations' => '有库存或未结清借用的库位',
            'damage' => '在库损坏数量大于零',
            'loans' => '已过账且未冲销的借用单',
            'movements' => '已过账的流动记录，排除盘点和期初余额',
            'counts' => '已确认的盘点，忽略空白观察',
            'activities' => '当前可查看的活动及相关单据',
            'reconciliation' => '在库数量及区间内的实物变动',
            default => null,
        };
        if ($intrinsic !== null) {
            $result[] = ['key' => 'intrinsic', 'label' => '固定条件', 'value' => $intrinsic];
        }
        if ($export) {
            $result[] = ['key' => 'exportScope', 'label' => '可导出范围', 'value' => '当前可查看并可导出的选定库位'];
        }

        return $result;
    }

    /** @param array<string,mixed> $query
     * @return list<array{key:string,label:string,value:string}>
     */
    private static function operator(Store $store, Access $access, array $query): array
    {
        $result = [];
        foreach ([
            'placeIds' => '库位范围', 'categoryIds' => '类别', 'baseUnits' => '单位', 'tracking' => '跟踪方式',
            'kinds' => '业务类型',
            'uncategorized' => '未分类', 'itemStatus' => '物品状态', 'searchFields' => '搜索字段', 'stockless' => '库存状态',
        ] as $key => $label) {
            if (! isset($query[$key]) || $query[$key] === false) {
                continue;
            }
            $value = match ($key) {
                'placeIds' => implode(' / ', array_map(static fn ($id) => $access->places[$id]->label, $query[$key])),
                'categoryIds' => implode(' / ', $store->table('category')->whereIn('id', $query[$key])->orderBy('id')->pluck('label')->all()),
                'kinds' => implode(' / ', array_map(static fn ($kind) => ReportColumns::VALUES[$kind], $query[$key])),
                'uncategorized' => '是',
                'stockless' => '所选范围无库存（当前可查看目录，按生效截止查询库存）',
                'itemStatus' => ['active' => '在用', 'retired' => '停用', 'all' => '全部'][$query[$key]],
                default => implode(' / ', $query[$key]),
            };
            $result[] = ['key' => $key, 'label' => $label, 'value' => $value];
        }

        return $result;
    }

    private static function label(Store $store, string $table, string $id, string $column): string
    {
        return $store->table($table)->where('id', $id)->value($column) ?? $id;
    }
}
