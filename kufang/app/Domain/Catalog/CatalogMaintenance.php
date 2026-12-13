<?php

namespace App\Domain\Catalog;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use stdClass;

final class CatalogMaintenance
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @param array<array-key,mixed> $input
     * @return array<array-key,mixed>
     */
    public function category(string $command, string $id, array $input, string $now): array
    {
        $query = $this->store->table('category')->where('id', $id);
        $row = $query->first();
        $create = $command === 'POST /catalog/categories';
        $delete = $command === 'DELETE /catalog/categories/{id}';
        $this->versioned($row, $input, $create, $delete, 'category', $id);
        $this->access->action('catalog_write');
        if ($delete) {
            ApiError::require(! $this->store->table('category')->where('parent_id', $id)->exists()
                && ! $this->store->table('item')->where('category_id', $id)->exists()
                && ! $this->store->table('retained_reference')->where(['target_kind' => 'category', 'target_id' => $id])->exists(),
                'REFERENCE_IN_USE');
            $query->delete();
            $this->store->table('deleted_identity')->insert(['kind' => 'category', 'id' => $id]);
        } else {
            $parent = $input['parentId'];
            self::requireActiveCategory($this->store, $parent, $row?->parent_id, '/parentId');
            $ancestor = $parent;
            while ($ancestor !== null) {
                ApiError::require($id !== $ancestor, 'INVALID_FIELD', '/parentId');
                $ancestor = $this->store->table('category')->where('id', $ancestor)->value('parent_id');
            }
            ApiError::require(! $this->store->table('category')->where('id', '<>', $id)
                ->where('parent_id', $parent)->whereRaw('lower(label) = lower(?)', [$input['label']])->exists(),
                'IDENTITY_CONFLICT', '/label');
            $values = ['parent_id' => $parent, 'label' => $input['label'], 'version' => ($row->version ?? 0) + 1];
            if ($create) {
                $this->store->table('category')->insert($values + ['id' => $id]);
            } else {
                $query->update($values);
            }
        }
        $this->store->audit($this->access->actor, $now, 'category', $id, $delete ? 'delete' : ($create ? 'create' : 'edit'), $input);

        return $delete ? ['id' => $id, 'deleted' => true] : [
            'id' => $id, 'parentId' => $input['parentId'], 'label' => $input['label'], 'version' => $values['version'],
        ];
    }

    /** @return array{id:string,archived:true,version:int} */
    public function archiveCategory(string $id, int $expectedVersion, string $now): array
    {
        $query = $this->store->table('category')->where('id', $id);
        $row = $query->first();
        ApiError::require($row !== null, 'NOT_FOUND');
        ApiError::require($row->version === $expectedVersion
            && ($row->archived_at !== null || $row->version < 2147483647), 'STALE_VERSION');
        ApiError::require($this->access->mode('catalog_write') === 'direct', 'FORBIDDEN');
        $version = $row->version;
        if ($row->archived_at === null) {
            ApiError::require(! $this->store->table('category')->where('parent_id', $id)->whereNull('archived_at')->exists(),
                'REFERENCE_IN_USE');
            $version++;
            $query->update(['archived_at' => $now, 'version' => $version]);
            $this->store->audit($this->access->actor, $now, 'category', $id, 'archive', ['expectedVersion' => $expectedVersion]);
        }

        return ['id' => $id, 'archived' => true, 'version' => $version];
    }

    /** Called after discovery and guards. Intake may reference a category staged for creation. */
    public static function requireActiveCategory(Store $store, ?string $chosen, ?string $current, string $field): void
    {
        if ($chosen !== null && $chosen !== $current) {
            ApiError::require(! $store->table('category')->where('id', $chosen)->whereNotNull('archived_at')->exists(),
                'DEPENDENCY', $field);
        }
    }

    /** @param array<array-key,mixed> $input
     * @return array<array-key,mixed>
     */
    public function unit(string $command, string $code, array $input, string $now): array
    {
        $category = str_contains($command, 'unit-categories');
        $table = $category ? 'unit_category' : 'unit';
        $create = str_starts_with($command, 'POST ');
        $query = $this->store->table($table)->where('code', $code);
        $row = $query->first();
        if ($create) {
            ApiError::require($row === null, 'IDENTITY_CONFLICT', '/code');
        } else {
            ApiError::require($row !== null, 'NOT_FOUND');
        }
        $this->access->action('catalog_write');
        if ($row?->label !== $input['label']) {
            ApiError::require(! $this->store->table($table)->where('code', '<>', $code)
                ->whereRaw('lower(label) = lower(?)', [$input['label']])->exists(), 'IDENTITY_CONFLICT', '/label');
        }
        $values = ['label' => $input['label']];
        if (! $category) {
            if ($row !== null && ($row->category_code !== $input['categoryCode'] || $row->quantity_scale !== $input['scale'])) {
                ApiError::require(! $this->store->table('item')->where('base_unit', $code)->exists()
                    && ! $this->store->table('conversion')->where('entry_unit', $code)->exists()
                    && ! $this->store->table('event_line')->where('entry_unit', $code)->exists(),
                    'REFERENCE_IN_USE');
            }
            $values += ['category_code' => $input['categoryCode'], 'quantity_scale' => $input['scale']];
        }
        if ($create) {
            $this->store->table($table)->insert($values + ['code' => $code]);
        } else {
            $query->update($values);
        }
        $this->store->audit($this->access->actor, $now, $table, $code, $create ? 'create' : 'edit', $input);

        return ['code' => $code, 'label' => $input['label']] + ($category ? [] : [
            'categoryCode' => $input['categoryCode'], 'scale' => $input['scale'],
        ]);
    }

    /** @param array<array-key,mixed> $input */
    private function versioned(?stdClass $row, array $input, bool $create, bool $delete, string $kind, string $id): void
    {
        if ($create) {
            ApiError::require($row === null && ! $this->store->table('deleted_identity')->where(['kind' => $kind, 'id' => $id])->exists(),
                'IDENTITY_CONFLICT');
        } else {
            ApiError::require($row !== null, 'NOT_FOUND');
            ApiError::require($row->version === $input['expectedVersion'] && ($delete || $row->version < 2147483647), 'STALE_VERSION');
        }
    }
}
