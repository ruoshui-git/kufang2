<?php

namespace App\Domain\Media;

use App\Domain\Access\Access;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Database\Query\JoinClause;
use stdClass;

final class ItemCoverBatch
{
    /**
     * Pass the already-authorized matched row keys. Null represents zero or multiple items.
     *
     * @param  list<array{itemId:string,placeId:?string}|null>  $keys
     * @return list<array{state:'ready'|'pending'|'failed',url:?string,itemId:string,attachmentId:string,placeId:?string}|null>
     */
    public static function project(Store $store, Access $access, array $keys): array
    {
        $pairs = [];
        foreach ($keys as $key) {
            if ($key !== null && ($key['placeId'] === null || $access->placeVisible($key['placeId']))) {
                $pairs[$key['itemId']][$key['placeId'] ?? ''] = true;
            }
        }
        $visible = $pairs === [] ? [] : $access->visibleCatalogReferences(array_keys($pairs));
        if ($visible === []) {
            return array_fill(0, count($keys), null);
        }
        $scoped = [];
        foreach ($visible as $item) {
            foreach (array_keys($pairs[$item]) as $place) {
                if ($place !== '') {
                    $scoped[] = ['item_id' => $item, 'place_id' => $place];
                }
            }
        }
        $covers = [];
        $attachments = $store->table('attachment as cover')->join('blob as original', 'original.digest', '=', 'cover.digest')
            ->whereIn('cover.item_id', $visible)->where('cover.role', 'cover')->where('cover.detached', false)
            ->whereIn('original.media_type', [...Media::NATIVE_IMAGE_TYPES, 'image/webp'])
            ->where(static function ($scope) use ($scoped): void {
                $scope->whereNull('cover.place_id');
                if ($scoped !== []) {
                    $scope->orWhereRaw('(cover.item_id, cover.place_id) IN (
                        SELECT item_id, place_id FROM jsonb_to_recordset(CAST(? AS jsonb)) AS page(item_id uuid, place_id uuid)
                    )', [Wire::canonical($scoped)]);
                }
            })
            ->get(['cover.id', 'cover.item_id', 'cover.place_id', 'cover.digest']);
        foreach ($attachments as $cover) {
            $covers[$cover->item_id][$cover->place_id ?? ''] = $cover;
        }
        $selected = array_map(static function (?array $key) use ($covers, $pairs): ?stdClass {
            if ($key === null || ! isset($pairs[$key['itemId']][$key['placeId'] ?? ''])) {
                return null;
            }
            $item = $covers[$key['itemId']] ?? [];

            return $item[$key['placeId'] ?? ''] ?? $item[''] ?? null;
        }, $keys);
        $digests = [];
        foreach ($selected as $cover) {
            if ($cover !== null) {
                $digests[$cover->digest] = true;
            }
        }
        if ($digests === []) {
            return array_fill(0, count($keys), null);
        }

        $states = self::states($store, array_keys($digests));

        return array_map(static function (?stdClass $cover) use ($states): ?array {
            if ($cover === null) {
                return null;
            }
            $state = $states[$cover->digest];

            return [
                'state' => $state, 'url' => $state === 'ready' ? '/api/v1/attachments/'.$cover->id.'/thumbnail' : null,
                'itemId' => $cover->item_id, 'attachmentId' => $cover->id, 'placeId' => $cover->place_id,
            ];
        }, $selected);
    }

    /** @param list<string> $digests
     * @return array<string,'ready'|'pending'|'failed'>
     */
    private static function states(Store $store, array $digests): array
    {
        // A published derivative wins. Otherwise the native current derivation wins over the original thumbnail job.
        return $store->table('blob as source')->whereIn('source.digest', $digests)
            ->leftJoin('derivative as image', static fn (JoinClause $join) => $join
                ->on('image.original_digest', 'source.digest')->where('image.profile', Media::PROFILE))
            ->leftJoin('m4_media_derivation as derivation', static fn (JoinClause $join) => $join
                ->on('derivation.original_digest', 'source.digest')->where('derivation.profile', Media::PROFILE))
            ->leftJoin('outbox as job', 'job.id', '=', 'derivation.outbox_id')
            ->leftJoin('outbox as legacy', static fn (JoinClause $join) => $join
                ->whereRaw("legacy.effect_key = source.digest || ':' || ?", [Media::PROFILE])->where('legacy.topic', 'thumbnail'))
            ->selectRaw("source.digest, CASE WHEN image.digest IS NOT NULL THEN 'ready'
                WHEN coalesce(job.state, legacy.state) = 'failed' THEN 'failed' ELSE 'pending' END AS state")
            ->pluck('state', 'source.digest')->all();
    }
}
