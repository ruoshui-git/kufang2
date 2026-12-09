<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Reports\OperatorReportQuery;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class OperatorUnits
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @param array<string,mixed> $raw
     * @return array{rows:list<array{code:string,label:string,categoryCode:string,scale:int,usageCount:string}>,nextCursor:?string}
     */
    public function read(array $raw): array
    {
        $filter = Wire::normalize((object) ($raw + ['limit' => '50']), [
            'categoryId' => '?nonempty', 'wholeNumber' => '?queryBool', 'q' => '?text', 'limit' => 'pageLimit', 'cursor' => '?nonempty',
        ]);
        $filter['q'] = OperatorReportQuery::search($filter['q'], '/q');
        $category = $filter['categoryId'];
        if ($category !== null) {
            ApiError::require($this->access->mode('catalog_read') === 'direct'
                && $this->store->table('unit_category')->where('code', $category)->exists(), 'NOT_FOUND');
        }
        $this->access->action('catalog_read');
        $units = $this->store->table('unit')
            ->when($category !== null, static fn ($query) => $query->where('category_code', $category));
        if ($filter['wholeNumber'] !== null) {
            $units->where('quantity_scale', $filter['wholeNumber'] ? '=' : '>', 0);
        }
        if ($filter['q'] !== null) {
            $units->whereRaw('(strpos(lower(label), lower(?)) > 0 OR strpos(lower(code), lower(?)) > 0)', [$filter['q'], $filter['q']]);
        }
        $filter['_authRevision'] = $this->access->authorizationRevision();
        $page = PageCursor::page($this->access, 'operator-units', $filter,
            $units->get()->map(CatalogQueries::unitOption(...))->all(),
            static fn (array $unit): array => [$unit['label'], $unit['code']]);
        $codes = array_column($page['rows'], 'code');
        // Native catalog authority covers the item relation. UNION counts an item once per unit.
        $references = $this->store->table('item')->whereIn('base_unit', $codes)->select('base_unit as code', 'id as item_id')
            ->union($this->store->table('conversion')->whereIn('entry_unit', $codes)->select('entry_unit as code', 'item_id'));
        $usage = $codes === [] ? [] : $this->store->db->query()->fromSub($references, 'unit_usage')
            ->selectRaw('code, count(*)::text as usage')->groupBy('code')->pluck('usage', 'code')->all();
        $rows = array_map(static fn (array $unit): array => $unit + ['usageCount' => $usage[$unit['code']] ?? '0'], $page['rows']);

        return ['rows' => $rows, 'nextCursor' => $page['nextCursor']];
    }
}
