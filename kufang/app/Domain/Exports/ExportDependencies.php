<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Catalog\Identifiers;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Media\Media;
use App\Domain\Reports\ReportAccess;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class ExportDependencies
{
    private const FORMATS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
    ];

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $set
     * @return array<string,mixed>
     */
    public static function filterTraceProjection(array $input, array $set): array
    {
        if (! isset($set['traceProjection'])) {
            return $set;
        }
        // Whole-event authorization also covers trace retained by earlier jobs.
        foreach (ExportReadDependencies::currentTraceFields($input['view'], $input['query']) as $kind => $required) {
            if (! $required && isset($set['traceProjection'][$kind])) {
                $set['traceProjection'][$kind] = [];
            }
        }

        return $set;
    }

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

        $resultDependencies = ['places' => array_keys($places), 'activities' => $activities, 'events' => $events, 'attachments' => $attachments];
        if ($result['catalogDependency'] ?? false) {
            $resultDependencies['catalogRead'] = true;
        }
        if (isset($result['readPlaceDependencies'])) {
            $resultDependencies['searchFacts'] = true;
            if (($result['query']['profile'] ?? null) === 'operator') {
                $resultDependencies['operatorFacts'] = true;
            }
            if ($result['readPlacesTracked'] ?? false) {
                $resultDependencies['readPlacesTracked'] = true;
            }
            if (($result['readPlacesTracked'] ?? false) || $result['readPlaceDependencies'] !== []) {
                $resultDependencies['readPlaces'] = $result['readPlaceDependencies'];
            }
        }
        if ($result['searchRequirementsTracked'] ?? false) {
            $resultDependencies['searchRequirementsTracked'] = true;
            $resultDependencies['searchRequirements'] = $result['searchRequirements'];
        }
        if (isset($result['traceTargets'])) {
            $resultDependencies['traceTargets'] = $result['traceTargets'];
        }
        if (isset($result['traceProjection'])) {
            $resultDependencies['traceProjection'] = $result['traceProjection'];
        }

        return $resultDependencies;
    }

    /**
     * @param  list<string>  $items
     * @param  list<string>  $events
     * @param  array<string, mixed>  $scope
     * @return list<array<string, mixed>>
     */
    private static function select(Store $store, Access $access, array $items, array $events, array $scope): array
    {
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
    public static function guard(Store $store, array $sets, bool $custody = false): void
    {
        $events = $activities = $attachments = $lots = $units = [];
        foreach ($sets as $set) {
            foreach ($set['events'] ?? [] as $id) {
                $events[$id] = true;
            }
            foreach ($set['activities'] as $id) {
                $activities[$id] = true;
            }
            foreach ($set['attachments'] as $row) {
                $attachments[$row['id']] = $row;
            }
            $targets = self::traceTargets($set);
            $lots += $targets['lots'];
            $units += $targets['units'];
        }
        if ($custody) {
            // Follow the ledger's lock order. Lot stock writers share the lot guard.
            if ($lots !== []) {
                $ids = array_keys($lots);
                sort($ids, SORT_STRING);
                // The volatile lock expression runs after sorting by input order.
                $store->db->select("SELECT pg_advisory_xact_lock(hashtextextended('lot:' || lot.id, 0))
                    FROM jsonb_array_elements_text(?::jsonb) WITH ORDINALITY AS lot(id, ordinal)
                    ORDER BY lot.ordinal", [json_encode($ids, JSON_THROW_ON_ERROR)]);
            }
            ReportAccess::guardEventCustody($store, array_keys($events), array_keys($units));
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
    public static function check(Store $store, Access $access, array $scope, string $view, array $dependencies, bool $guard = false): void
    {
        if ($guard) {
            self::guard($store, $dependencies);
        }
        $documentPlaces = array_fill_keys($scope['documentPlaces'], true);
        foreach ($scope['places'] as $place) {
            ApiError::require(ExportQuery::canReport($access, $place), 'NOT_FOUND');
        }
        $visibility = new ReportAccess($store, $access, Wire::instant($store->db->scalar('SELECT transaction_timestamp()')), $scope);
        $attachments = [];
        foreach ($dependencies as $set) {
            ApiError::require(! ($set['catalogRead'] ?? false) || $access->mode('catalog_read') === 'direct', 'NOT_FOUND');
            // Pre-release document snapshots without retained event IDs cannot be reauthorized.
            ApiError::require(isset($set['events']) || ! in_array($view, ['activities', 'counts', 'loans', 'movements'], true), 'NOT_FOUND');
            foreach ($set['places'] as $place) {
                ApiError::require(isset($documentPlaces[$place]) && ExportQuery::canReport($access, $place), 'NOT_FOUND');
            }
            foreach ($set['readPlaces'] ?? [] as $place) {
                $access->visiblePlace($place);
            }
            self::checkSearchAndTrace($store, $access, $set);
            foreach ($set['activities'] as $id) {
                ApiError::require($visibility->activity($id) !== null, 'NOT_FOUND');
            }
            foreach ($set['events'] ?? [] as $id) {
                ApiError::require($visibility->event((string) $id) !== null, 'NOT_FOUND');
            }
            foreach ($set['attachments'] as $attachment) {
                $attachments[$attachment['id']] = $attachment;
            }
        }
        if ($attachments === []) {
            return;
        }
        $media = new Media($store);
        foreach ($attachments as $attachment) {
            $active = $media->archiveOriginal($attachment['id'], $access);
            ApiError::require($active->digest === $attachment['digest'], 'NOT_FOUND');
            if ($active->place_id !== null) {
                ApiError::require(isset($documentPlaces[$active->place_id]) && ExportQuery::canReport($access, $active->place_id), 'NOT_FOUND');
            }
        }
    }

    /** @param array<string, mixed> $set
     * @return array{lots:array<string,true>,units:array<string,true>}
     */
    private static function traceTargets(array $set): array
    {
        $lots = array_fill_keys(self::requiredTrace($set, 'lots'), true);
        $units = array_fill_keys(self::requiredTrace($set, 'units'), true);
        foreach (self::searchRequirements($set) as $alternatives) {
            foreach ($alternatives as $target) {
                if ($target['kind'] === 'lot') {
                    $lots[$target['id']] = true;
                } elseif ($target['kind'] === 'unit') {
                    $units[$target['id']] = true;
                }
            }
        }

        return ['lots' => $lots, 'units' => $units];
    }

    /**
     * @param  array<string,mixed>  $set
     * @return list<string>
     */
    private static function requiredTrace(array $set, string $kind): array
    {
        return [...($set['traceTargets'][$kind] ?? []), ...($set['traceProjection'][$kind] ?? [])];
    }

    /** @param array<string, mixed> $set
     * @return list<list<array{kind:string,id:string,ancestors?:list<string>}>>
     */
    private static function searchRequirements(array $set): array
    {
        $requirements = $set['searchRequirements'] ?? [];
        // Older ready artifacts carry their mandatory barcode separately.
        if (isset($set['barcodeTarget'])) {
            $requirements[] = [$set['barcodeTarget']];
        }

        return $requirements;
    }

    /** @param array<string, mixed> $set */
    private static function checkSearchAndTrace(Store $store, Access $access, array $set): void
    {
        $targets = self::traceTargets($set);
        $lots = self::visibleTraceTargets($store, $access, 'lot', array_keys($targets['lots']));
        $units = self::visibleTraceTargets($store, $access, 'tracked_unit', array_keys($targets['units']));
        ApiError::require(array_all(self::requiredTrace($set, 'lots'), static fn (string $id): bool => isset($lots[$id]))
            && array_all(self::requiredTrace($set, 'units'), static fn (string $id): bool => isset($units[$id])), 'NOT_FOUND');
        foreach (self::searchRequirements($set) as $alternatives) {
            $visible = array_any($alternatives, static fn (array $target): bool => match ($target['kind']) {
                'item' => $access->mode('catalog_read') === 'direct',
                'place' => $access->placeVisible($target['id']) && array_all($target['ancestors'] ?? [], $access->placeVisible(...)),
                'lot' => isset($lots[$target['id']]),
                'unit' => isset($units[$target['id']]),
                default => false,
            });
            ApiError::require($visible, 'NOT_FOUND');
        }
    }

    /** @param list<string> $ids
     * @return array<string,true>
     */
    private static function visibleTraceTargets(Store $store, Access $access, string $table, array $ids): array
    {
        $visible = [];
        foreach (array_chunk($ids, 1_000) as $chunk) {
            $query = $store->table($table.' as target')->whereIn('target.id', $chunk);
            if ($table === 'lot') {
                (new Identifiers($store, $access))->applyLotVisibility($query, 'target.id');
            } else {
                (new UnitVisibility($store, $access))->apply($query, 'target.id');
            }
            $visible += array_fill_keys($query->pluck('target.id')->all(), true);
        }

        return $visible;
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
