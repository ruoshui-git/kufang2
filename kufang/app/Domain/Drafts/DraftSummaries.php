<?php

namespace App\Domain\Drafts;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use stdClass;

final class DraftSummaries
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /**
     * Only called after the native whole-draft check.
     *
     * @return array{firstItem:?string,otherItemCount:int,place:?string,source:'server'}|null
     */
    public function match(stdClass $draft, ?string $search): ?array
    {
        [$items, $places] = $this->references($draft);
        $visibleItems = [];
        foreach (array_unique($items) as $id) {
            try {
                $this->access->visibleItem($id);
                $visibleItems[] = $id;
            } catch (ApiError $error) {
                if ($error->error !== 'NOT_FOUND') {
                    throw $error;
                }
            }
        }
        $namesById = $this->store->table('item')->whereIn('id', $visibleItems)->pluck('name', 'id')->all();
        $names = array_map(static fn ($id) => $namesById[$id], $visibleItems);
        $codes = [];
        foreach (array_unique($places) as $id) {
            if ($this->access->placeVisible($id)) {
                $codes[] = $this->access->places[$id]->code;
            }
        }
        if ($search !== null && ! array_any([...$names, ...$codes], static fn ($label) => mb_stripos($label, $search) !== false)) {
            return null;
        }

        return ['firstItem' => $names[0] ?? null, 'otherItemCount' => max(0, count($names) - 1),
            'place' => $codes[0] ?? null, 'source' => 'server'];
    }

    /** @return array{list<string>,list<string>} */
    private function references(stdClass $draft): array
    {
        $input = Drafts::input($draft);
        $items = [];
        $places = [];
        $lines = $input['lines'] ?? [];
        $loans = $this->store->loan()->whereIn('la.id', array_column($lines, 'loanAllocationId'))
            ->select('la.id', 'la.source_place_id', 'a.item_id')->get()->keyBy('id');
        foreach ($lines as $line) {
            $loan = $loans->get($line['loanAllocationId'] ?? '');
            $item = $line['itemId'] ?? $loan?->item_id;
            if ($item !== null) {
                $items[] = $item;
            }
            foreach ([$line['from'] ?? $loan?->source_place_id, $line['to'] ?? null] as $place) {
                if ($place !== null) {
                    $places[] = $place;
                }
            }
        }
        $observations = $input['observations'] ?? $input['correction']['adjustments'] ?? [];
        if ($observations !== []) {
            $indices = Drafts::indices($draft, $observations);
            usort($observations, static fn ($left, $right) => $indices[Wire::canonical($left['key'])] <=> $indices[Wire::canonical($right['key'])]);
            array_push($items, ...array_column(array_column($observations, 'key'), 'itemId'));
            array_push($places, ...array_column(array_column($observations, 'key'), 'placeId'));
        }
        array_push($places, ...($input['placeIds'] ?? []));

        return [$items, $places];
    }
}
