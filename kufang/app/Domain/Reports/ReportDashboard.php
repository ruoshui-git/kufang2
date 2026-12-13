<?php

namespace App\Domain\Reports;

use App\Domain\Access\Access;
use App\Domain\Counts\CountBrowse;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class ReportDashboard
{
    /** @return array<string,mixed> */
    public static function read(Store $store, Access $access, ?string $placeId, string $cutoff, bool $historical = false): array
    {
        if ($placeId !== null) {
            $access->visiblePlace($placeId);
        }
        $day = Wire::siteDate($cutoff);
        $catalog = [
            ['库存', 'stock', []],
            ['近 30 日发放', 'movements', ['from' => ReportQuery::shift($day, -29), 'through' => $day, 'kind' => 'issue', 'purpose' => 'distribution']],
            ['有库存或借用的库位', 'locations', []],
            ['已过期', 'expiry', ['expiry' => 'expired']],
            ['即将到期', 'expiry', ['expiry' => 'soon']],
            ['效期未知', 'expiry', ['expiry' => 'unknown']],
            ['未归还', 'loans', ['state' => 'outstanding']],
            ['已逾期', 'loans', ['state' => 'outstanding', 'due' => 'overdue']],
            ['近 7 日流动', 'movements', ['from' => ReportQuery::shift($day, -6), 'through' => $day]],
        ];
        $cards = [];
        foreach ($catalog as [$label, $view, $filters]) {
            $filters += ['placeId' => $placeId] + ($historical ? ['asOf' => $cutoff] : []);
            $cards[] = [
                'label' => $label, 'destination' => '/browse/'.$view, 'filters' => $filters,
                'totals' => ReportBrowse::summary($store, $access, $view, $filters, $cutoff),
            ];
        }

        return [
            'asOf' => $cutoff, 'restrictions' => ReportRestrictions::list($store, $access, 'dashboard', ['placeId' => $placeId], $cutoff, $historical, false),
            'cards' => $cards, 'actions' => $historical ? [] : self::actions($store, $access, $placeId, $cutoff),
        ];
    }

    /** @return list<array{label:string,href:string}> */
    private static function actions(Store $store, Access $access, ?string $placeId, string $now): array
    {
        $operations = new CountBrowse($store, $access, $now);
        $selected = $access->descendants($placeId);
        $actions = [];
        foreach ([
            ['receipt', '入库', '/movements/new/receipt'],
            ['issue', '出库', '/movements/new/issue'],
            ['transfer', '移库', '/movements/new/transfer'],
            ['lend', '借出', '/loans/new'],
            ['count', '盘点', '/counts/new'],
        ] as [$capability, $label, $href]) {
            if (array_intersect($selected, $operations->operationPlaces($capability)) !== []) {
                $actions[] = ['label' => $label, 'href' => $href];
            }
        }

        return $actions;
    }
}
