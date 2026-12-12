<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class OperatorCategories
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @param array<string,mixed> $raw
     * @return array{rows:list<array{id:string,parentId:?string,label:string,version:int,archived:bool,itemCount:string}>,nextCursor:?string}
     */
    public function read(array $raw): array
    {
        $filter = Wire::normalize((object) ($raw + ['limit' => '50']), ['limit' => 'pageLimit', 'cursor' => '?nonempty']);
        ApiError::require($this->access->mode('catalog_read') === 'direct', 'FORBIDDEN');
        $page = PageCursor::page($this->access, 'operator-categories', $filter,
            $this->store->table('category')->get()->map(static fn ($row) => [
                'id' => $row->id, 'parentId' => $row->parent_id, 'label' => $row->label,
                'version' => $row->version, 'archived' => $row->archived_at !== null,
            ])->all(),
            static fn (array $row): array => [$row['label'], $row['id']]);
        $ids = array_column($page['rows'], 'id');
        $counts = $ids === [] ? [] : $this->store->table('item')->whereIn('category_id', $ids)
            ->selectRaw('category_id, count(*)::text as item_count')->groupBy('category_id')->pluck('item_count', 'category_id')->all();
        $page['rows'] = array_map(static fn (array $row): array => $row + ['itemCount' => $counts[$row['id']] ?? '0'], $page['rows']);

        return $page;
    }
}
