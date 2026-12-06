<?php

namespace App\Domain\Media;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\WriteScope;

final class MediaTargets
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @param array<string,string> $target
     * @param  array<array-key,mixed>  $input
     * @param  array<array-key,mixed>|null  $retained
     * @return array<array-key,mixed>
     */
    public function lock(array $target, array $input, ?array $retained): array
    {
        if ($target === []) {
            return [];
        }
        $this->access->lockTopology();
        $submitted = [
            'items' => isset($target['id']) ? [$target['id']] : [],
            'events' => isset($target['E']) ? [$target['E']] : [],
            'places' => isset($input['placeId']) ? [$input['placeId']] : [],
            'attachments' => array_values(array_unique(array_filter([
                $target['attachmentId'] ?? null, $input['coverAttachmentId'] ?? null, ...($input['galleryAttachmentIds'] ?? []),
            ]))),
            'uploads' => isset($input['uploadId']) ? [$input['uploadId']] : [],
        ];
        $all = [];
        foreach ($submitted as $kind => $ids) {
            $all[$kind] = array_values(array_unique([...$ids, ...($retained[$kind] ?? [])]));
        }
        $scope = $this->discover($all, $retained ?? []);
        $this->access->lockPlaces(array_keys($scope->readPlaces));
        $scope->guardMasters(); // item guard is also the native M5 item/media guard
        $this->access->clearItemVisibility();
        $this->discover($all, $retained ?? []);
        sort($all['uploads'], SORT_STRING);
        foreach ($all['uploads'] as $id) {
            $this->store->guard('upload', $id);
            $owner = $this->store->table('staged_upload')->where('id', $id)->value('actor_id');
            ApiError::require($owner === $this->access->actor
                || ($owner === null && ! in_array($id, $retained['uploads'] ?? [], true)), 'NOT_FOUND');
        }

        return $submitted;
    }

    /** @param array<array-key,mixed> $ids
     * @param  array<array-key,mixed>  $retained
     */
    private function discover(array $ids, array $retained): WriteScope
    {
        $scope = new WriteScope($this->store, $this->access);
        $media = new Media($this->store);
        foreach ($ids['events'] as $event) {
            $scope->wholeEvent($event);
        }
        foreach ($ids['items'] as $item) {
            $this->access->visibleCatalogReference($item);
            $scope->master('item', $item, true);
        }
        foreach ($ids['places'] as $place) {
            $scope->place($place);
        }
        foreach (array_chunk($ids['attachments'], 1000) as $chunk) {
            $rows = $this->store->table('attachment')->whereIn('id', $chunk)->get();
            ApiError::require($rows->count() === count($chunk), 'NOT_FOUND');
            foreach ($rows as $attachment) {
                ApiError::require(! $attachment->detached || $media->retained($attachment)
                    || in_array($attachment->id, $retained['attachments'] ?? [], true), 'NOT_FOUND');
                $media->authorize($attachment, $this->access);
                $scope->place($attachment->place_id);
                if ($attachment->item_id !== null) {
                    $scope->master('item', $attachment->item_id, true);
                }
                if ($attachment->event_id !== null) {
                    $scope->events[$attachment->event_id] = true;
                }
            }
        }
        $scope->recheckMasters();

        return $scope;
    }
}
