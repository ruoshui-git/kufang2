<?php

namespace App\Domain\Drafts;

use App\Domain\Access\Access;
use App\Domain\Catalog\Catalog;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;

final class ReceiptLots
{
    private const DATES = ['manufacturedOn', 'precision', 'first', 'last', 'sourceNote'];

    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return list<array{lineIndex:int,allocationIndex:int,lotId:string}> */
    public function groups(string $draft, int $version): array
    {
        return $this->store->table('draft_generated_lot')->where(['draft_id' => $draft, 'version' => $version])
            ->orderBy('line_index')->orderBy('allocation_index')->get()->map(static fn ($row) => [
                'lineIndex' => $row->line_index, 'allocationIndex' => $row->allocation_index, 'lotId' => $row->lot_id,
            ])->all();
    }

    /** @param array<array-key,mixed> $body */
    public function carry(string $draft, int $oldVersion, int $version, array $body): void
    {
        $groups = array_values(array_filter($this->groups($draft, $oldVersion), static fn ($row) => ($body['lines'][$row['lineIndex']]['allocations'][$row['allocationIndex']]['lotId'] ?? null) === $row['lotId']));
        $this->storeGroups($draft, $version, $groups);
    }

    /** @param list<array{lineIndex:int,allocationIndex:int,lotId:string}> $groups */
    public function storeGroups(string $draft, int $version, array $groups): void
    {
        foreach ($groups as $row) {
            $this->store->table('draft_generated_lot')->insertOrIgnore([
                'draft_id' => $draft, 'version' => $version, 'line_index' => $row['lineIndex'],
                'allocation_index' => $row['allocationIndex'], 'lot_id' => $row['lotId'],
            ]);
        }
    }

    /**
     * @param  array<array-key,mixed>  $input
     * @param  array<string,int>  $indices
     * @return array{array<array-key,mixed>, list<array{lineIndex:int,allocationIndex:int,lotId:string}>}
     */
    public function resolve(string $draft, int $version, array $input, array $indices, string $now): array
    {
        $body = $input['input'];
        $available = [];
        foreach ($this->groups($draft, $version) as $previous) {
            $lot = $this->store->lot($previous['lotId']);
            if ($lot !== null) {
                $key = Wire::canonical([$lot->item_id, [
                    'manufacturedOn' => $lot->manufactured_on, 'precision' => $lot->precision,
                    'first' => $lot->expiry_first, 'last' => $lot->expiry_last, 'sourceNote' => $lot->source_note,
                ]]);
                $available[$key] ??= $previous['lotId'];
            }
        }
        $generated = [];
        $catalog = new Catalog($this->store, $this->access);
        foreach ($input['newLots'] as $fallback => $new) {
            $index = $indices[Wire::canonical($new)] ?? $fallback;
            $line = $new['lineIndex'];
            $allocation = $new['allocationIndex'];
            $path = "/input/lines/$line/allocations/$allocation";
            $lineData = $body['lines'][$line] ?? null;
            $current = $lineData['allocations'][$allocation] ?? null;
            ApiError::require($current !== null && $current['lotId'] === null && $current['unitId'] === null,
                'ALLOCATION_MISMATCH', $path);
            $item = $lineData['itemId'];
            ApiError::require($this->store->table('item')->where(['id' => $item, 'tracking' => 'lot', 'retired' => false])->exists(),
                'ALLOCATION_MISMATCH', $path);
            $dates = array_intersect_key($new, array_fill_keys(self::DATES, true));
            $catalog->validateLotDates($dates, '/newLots/'.$index);
            $key = Wire::canonical([$item, $dates]);
            if (! isset($available[$key])) {
                $id = (string) Str::uuid();
                $catalog->saveLot($id, $dates + ['itemId' => $item, 'code' => 'LOT-'.$id], $now, true);
                $available[$key] = $id;
            }
            $lot = $available[$key];
            $body['lines'][$line]['allocations'][$allocation]['lotId'] = $lot;
            $generated[] = ['lineIndex' => $line, 'allocationIndex' => $allocation, 'lotId' => $lot];
        }

        return [$body, $generated];
    }
}
