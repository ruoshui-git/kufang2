<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;

final class ExportDependencies
{
    private const FORMATS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
    ];

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public static function collect(Store $store, Access $access, array $result, array $scope, bool $archive): array
    {
        $sources = $result['sources'] ?? null;
        ApiError::require(is_array($sources), 'RETRYABLE');
        $events = $sources['eventIds'];
        $activities = $sources['activityIds'];
        $places = array_fill_keys($sources['placeIds'], true);
        if (isset($result['query']['placeId'])) {
            $places[$result['query']['placeId']] = true;
        }
        foreach (array_chunk($events, 1_000) as $chunk) {
            foreach ($store->table('event_place')->whereIn('event_id', $chunk)->distinct()->pluck('place_id') as $place) {
                $places[$place] = true;
            }
        }
        $attachments = $archive ? self::select($store, $access, $sources['itemIds'], $events, $scope) : [];

        return ['places' => array_keys($places), 'activities' => $activities, 'attachments' => $attachments];
    }

    /**
     * @param  list<string>  $items
     * @param  list<string>  $events
     * @param  array<string, mixed>  $scope
     * @return list<array<string, mixed>>
     */
    private static function select(Store $store, Access $access, array $items, array $events, array $scope): array
    {
        ApiError::require(method_exists(Media::class, 'archiveOriginal'), 'RETRYABLE');
        $media = new Media($store);
        $selected = $digests = [];
        $indexBytes = $originalBytes = 0;
        $envelope = array_fill_keys($scope['documentPlaces'], true);
        foreach (['item_id' => $items, 'event_id' => $events] as $column => $sources) {
            foreach (array_chunk($sources, 1_000) as $chunk) {
                $candidates = $store->table('attachment as a')->join('blob as b', 'b.digest', '=', 'a.digest')
                    ->whereIn('a.'.$column, $chunk)->where('a.detached', false)
                    ->whereIn('a.role', ['cover', 'gallery', 'manual', 'document', 'evidence'])
                    ->select(['a.*', 'b.byte_length', 'b.media_type'])->lazyById(100, 'a.id', 'id');
                foreach ($candidates as $candidate) {
                    if ($candidate->place_id !== null && (! isset($envelope[$candidate->place_id])
                        || ! ExportQuery::canReport($access, $candidate->place_id))) {
                        continue;
                    }
                    try {
                        $media->archiveOriginal($candidate->id, $access);
                    } catch (ApiError $error) {
                        if ($error->error !== 'NOT_FOUND') {
                            throw $error;
                        }

                        continue;
                    }
                    $extension = self::FORMATS[$candidate->media_type] ?? null;
                    ApiError::require($extension !== null, 'FILE_REQUIRED');
                    $attachment = [
                        'id' => $candidate->id, 'itemId' => $candidate->item_id, 'eventId' => $candidate->event_id === null ? null : (string) $candidate->event_id,
                        'placeId' => $candidate->place_id, 'digest' => $candidate->digest, 'filename' => $candidate->filename,
                        'entry' => 'originals/'.$candidate->digest.'.'.$extension, 'bytes' => (int) $candidate->byte_length,
                    ];
                    if (! isset($digests[$candidate->digest])) {
                        $digests[$candidate->digest] = true;
                        $originalBytes += $candidate->byte_length;
                    }
                    $indexBytes += strlen(json_encode($attachment, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) + 1;
                    ApiError::require(count($digests) <= 500 && $originalBytes + $indexBytes <= ExportFiles::ZIP_BYTES, 'LIMIT');
                    $selected[] = $attachment;
                }
            }
        }
        usort($selected, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $selected;
    }

    /** @param list<array<string, mixed>> $sets */
    public static function guard(Store $store, array $sets): void
    {
        $activities = $attachments = [];
        foreach ($sets as $set) {
            foreach ($set['activities'] as $id) {
                $activities[$id] = true;
            }
            foreach ($set['attachments'] as $row) {
                $attachments[$row['id']] = $row;
            }
        }
        $ids = array_keys($activities);
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            $store->guard('activity', $id, shared: true);
        }
        self::lockBlobs($store, self::digests($attachments));
    }

    /**
     * A removed activity or superseded source association invalidates the
     * selected source independently of the requester's session and grants.
     *
     * @param  list<array<string, mixed>>  $sets
     */
    public static function requireSources(Store $store, array $sets): void
    {
        foreach ($sets as $set) {
            foreach (array_chunk($set['activities'], 1_000) as $ids) {
                ApiError::require($store->table('activity')->whereIn('id', $ids)->count() === count($ids), 'STALE_VERSION');
            }
            foreach (array_chunk(array_column($set['attachments'], 'id'), 1_000) as $ids) {
                ApiError::require($store->table('attachment')->whereIn('id', $ids)->where('detached', false)->count() === count($ids),
                    'STALE_VERSION');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  list<array<string, mixed>>  $dependencies
     */
    public static function check(Store $store, Access $access, array $scope, array $dependencies, bool $guard = false, bool $checkBytes = false): void
    {
        if ($guard) {
            self::guard($store, $dependencies);
        }
        $documentPlaces = array_fill_keys($scope['documentPlaces'], true);
        foreach ($scope['places'] as $place) {
            ApiError::require(ExportQuery::canReport($access, $place), 'NOT_FOUND');
        }
        $attachments = [];
        foreach ($dependencies as $set) {
            foreach ($set['places'] as $place) {
                ApiError::require(isset($documentPlaces[$place]) && ExportQuery::canReport($access, $place), 'NOT_FOUND');
            }
            foreach (array_chunk($set['activities'], 1_000) as $ids) {
                self::checkActivities($store, $access, $ids, $documentPlaces, $scope['globalReport']);
            }
            foreach ($set['attachments'] as $attachment) {
                $attachments[$attachment['id']] = $attachment;
            }
        }
        if ($attachments === []) {
            return;
        }
        ApiError::require(method_exists(Media::class, 'archiveOriginal'), 'RETRYABLE');
        $media = new Media($store);
        foreach ($attachments as $attachment) {
            $active = $media->archiveOriginal($attachment['id'], $access);
            ApiError::require($active->digest === $attachment['digest'], 'NOT_FOUND');
            if ($active->place_id !== null) {
                ApiError::require(isset($documentPlaces[$active->place_id]) && ExportQuery::canReport($access, $active->place_id), 'NOT_FOUND');
            }
        }
        if ($checkBytes) {
            self::originals($attachments);
        }
    }

    /** @param list<string> $ids
     * @param  array<string, true>  $documentPlaces
     */
    private static function checkActivities(Store $store, Access $access, array $ids, array $documentPlaces, bool $globalReport): void
    {
        ApiError::require($store->table('activity')->whereIn('id', $ids)->count() === count($ids), 'NOT_FOUND');
        $scoped = [];
        foreach ($store->table('activity_place')->whereIn('activity_id', $ids)->get() as $row) {
            $scoped[$row->activity_id] = true;
            ApiError::require(isset($documentPlaces[$row->place_id]) && ExportQuery::canReport($access, $row->place_id), 'NOT_FOUND');
        }
        if (count($scoped) !== count($ids)) {
            ApiError::require($globalReport && $access->mode('report') === 'direct', 'NOT_FOUND');
        }
    }

    /** @param array<array-key, array<string, mixed>> $attachments
     * @return list<string>
     */
    private static function digests(array $attachments): array
    {
        $digests = array_values(array_unique(array_column($attachments, 'digest')));
        sort($digests, SORT_STRING);

        return $digests;
    }

    /** @param list<string> $digests */
    private static function lockBlobs(Store $store, array $digests): void
    {
        foreach ($digests as $digest) {
            $store->guard('blob', $digest);
        }
    }

    /** @param list<array<string, mixed>> $attachments */
    public static function pin(Store $store, string $id, array $attachments): void
    {
        $digests = self::digests($attachments);
        if ($digests !== []) {
            $store->table('m4_media_archive_pin')->insertOrIgnore(array_map(
                static fn (string $digest): array => ['export_id' => $id, 'digest' => $digest], $digests));
        }
    }

    public static function unpin(Store $store, string $id): void
    {
        $pins = $store->table('m4_media_archive_pin')->where('export_id', $id);
        self::lockBlobs($store, $pins->orderBy('digest')->pluck('digest')->all());
        $pins->delete();
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $attachments
     * @return array<string, array{path: string, bytes: int, digest: string}>
     */
    public static function originals(array $attachments): array
    {
        $files = [];
        foreach ($attachments as $attachment) {
            if (isset($files[$attachment['entry']])) {
                continue;
            }
            $digest = $attachment['digest'];
            $path = Media::archivePath($digest);
            $bytes = $attachment['bytes'];
            ExportFiles::check($path, $digest, $bytes);
            $files[$attachment['entry']] = ['path' => $path, 'bytes' => $bytes, 'digest' => $digest];
        }

        return $files;
    }
}
