<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Catalog\CatalogQueries;
use App\Domain\Catalog\OperatorCategories;
use App\Domain\Catalog\OperatorUnits;
use App\Domain\Intake\OperatorIntakeEvidence;
use App\Domain\Media\ItemCoverBatch;
use App\Domain\Media\ItemMedia;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Reports\ReportQuery;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;

final class OperatorResourceEndpoints
{
    public const READS = ['GET /operator/items/{id}', 'GET /operator/items/{id}/images', 'GET /operator/intake-evidence/{parentType}/{id}', 'GET /operator/units', 'GET /operator/catalog/categories'];

    public const WRITES = [];

    public const PAGES = ['/items/{id}' => ['items.show', 'OperatorItem', 'GET /operator/items/{id}']];

    /** @param array<string,string> $target
     * @return array<string,mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $query = InventoryQueries::query($request);
        $evidence = new OperatorIntakeEvidence($store, $access, $now);

        return match ($command) {
            'GET /operator/items/{id}' => self::item($store, $access, $evidence, $target['id'], $query, $now),
            'GET /operator/items/{id}/images' => (new ItemMedia($store, $access))->images(
                $target['id'], Wire::normalize((object) $query, ['placeId' => '?uuid'])['placeId']),
            'GET /operator/intake-evidence/{parentType}/{id}' => $evidence->read($target['parentType'], $target['id'], $query),
            'GET /operator/catalog/categories' => (new OperatorCategories($store, $access))->read($query),
            'GET /operator/units' => (new OperatorUnits($store, $access))->read($query),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private static function item(Store $store, Access $access, OperatorIntakeEvidence $evidence, string $id, array $query, string $now): array
    {
        $filter = Wire::normalize((object) $query, ['placeId' => '?uuid'] + ReportQuery::CUTOFF_SELECTORS);
        ReportQuery::validateCutoffSelectors($filter);
        $place = $filter['placeId'];
        if ($place !== null) {
            $access->visiblePlace($place);
        }
        $item = (new CatalogQueries($store, $access))->item($id);
        $cutoff = ReportQuery::cutoff($filter, $now);
        $pin = ReportQuery::navigationCutoff($filter, $cutoff);
        $conversions = $item['conversions'];
        unset($item['conversions']);
        $catalog = $access->mode('catalog_read') === 'direct';
        if (! $catalog) {
            unset($item['categoryId'], $item['category'], $item['barcodes'], $item['printCode']);
        }
        $codes = [$item['baseUnit'], ...array_column($conversions, 'entryUnit')];
        $labels = $catalog ? $store->table('unit')->whereIn('code', $codes)->pluck('label', 'code')->all() : [];
        $criteria = ['profile' => 'operator', 'itemId' => $id, 'placeId' => $place] + $pin;
        $links = [];
        foreach (['stock' => '查看库存', 'locations' => '查看库位', 'movements' => '查看货物流动', 'loans' => '查看借用'] as $view => $label) {
            $browse = in_array($view, ['movements', 'loans'], true) ? $criteria + ['periodMode' => 'explicit'] : $criteria;
            $links[] = ['label' => $label, 'href' => '/browse/'.$view.'?'.http_build_query($browse)];
        }
        if ($item['tracking'] === 'lot') {
            $links[] = ['label' => '批次与效期', 'href' => '/browse/expiry?'.http_build_query($criteria)];
        }
        if ($pin === [] && $access->visibleCatalogReferences([$id]) !== []) {
            $links[] = ['label' => '图库与附件', 'href' => '/items/'.$id.'/media'.($place === null ? '' : '?placeId='.$place)];
        }
        foreach ($evidence->itemEvents($id, $place) as $event) {
            $links[] = ['label' => '来源单据 '.$event, 'href' => '/events/'.$event];
        }
        $totals = ReportBrowse::summary($store, $access, 'stock', $criteria, $now);
        [$thumbnail] = ItemCoverBatch::project($store, $access, [['itemId' => $id, 'placeId' => $place]]);

        return ['item' => $item, 'conversions' => $conversions, 'unitLabels' => (object) $labels,
            'stock' => ['asOf' => $cutoff, 'totals' => $totals], 'thumbnail' => $thumbnail, 'links' => $links];
    }
}
