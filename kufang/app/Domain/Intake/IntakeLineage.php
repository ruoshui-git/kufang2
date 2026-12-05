<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use stdClass;

final class IntakeLineage
{
    /** @var array<array-key, mixed> */
    private array $collections;

    /** @var array<array-key, mixed> */
    private array $observations;

    /** @var array<array-key, mixed> */
    private array $files = [];

    /** @var array<string,string> */
    private array $seenSources = [];

    public function __construct(private readonly Store $store, private readonly IntakeInput $input)
    {
        $this->collections = array_column($input->plan['collections'], null, 'id');
        $this->observations = array_column($input->plan['observations'], null, 'id');
        foreach ($input->plan['evidenceLinks'] as $link) {
            foreach (['collectionId', 'observationId'] as $parent) {
                if ($link[$parent] !== null) {
                    $this->files[$parent][$link[$parent]][] = ['digest' => $link['digest'], 'filename' => $link['filename']];
                }
            }
        }
    }

    public function includesCollection(string $id): bool
    {
        return isset($this->collections[$id]);
    }

    public function collection(string $id): ?stdClass
    {
        return $this->store->table('intake_collection as h')->join('intake_collection_revision as r', static fn ($join) => $join
            ->on('h.id', '=', 'r.collection_id')->on('h.revision', '=', 'r.revision'))->where('h.id', $id)->first(['h.*', 'r.place_id',
                'r.snapshot', 'r.source_revision']);
    }

    public function observation(string $id): ?stdClass
    {
        return $this->store->table('intake_observation as h')->join('intake_observation_revision as r', static fn ($join) => $join
            ->on('h.id', '=', 'r.observation_id')->on('h.revision', '=', 'r.revision'))
            ->join('intake_collection_revision as c', static fn ($join) => $join
                ->on('r.collection_id', '=', 'c.collection_id')->on('r.collection_revision', '=', 'c.revision'))
            ->where('h.id', $id)->first(['h.*', 'r.place_id', 'r.item_id', 'r.collection_revision',
                'r.snapshot', 'r.needs_review', 'r.source_revision', 'c.place_id as collection_place_id']);
    }

    public function guard(): void
    {
        $keys = [];
        foreach (['collection' => $this->collections, 'observation' => $this->observations] as $kind => $rows) {
            foreach ($rows as $row) {
                $keys[] = $kind.':id:'.$row['id'];
                $keys[] = $kind.':source:'.Wire::canonical([$row['collectionId'] ?? 'kufang-uploads', $row['sourceRef']]);
                if (isset($row['collectionId'])) {
                    $keys[] = 'collection:id:'.$row['collectionId'];
                }
            }
        }
        sort($keys, SORT_STRING);
        foreach (array_unique($keys) as $key) {
            $this->store->guard('intake_source', $key);
        }
    }

    /** @param array<array-key, mixed> $row */
    public function baseline(string $kind, array $row): void
    {
        $id = $row['id'];
        $old = $kind === 'collection' ? $this->collection($id) : $this->observation($id);
        $identity = $this->identity($kind, $row);
        $source = $kind.':'.Wire::canonical($identity);
        ApiError::require(! isset($this->seenSources[$source]) || $this->seenSources[$source] === $id, 'IDENTITY_CONFLICT');
        $this->seenSources[$source] = $id;
        $bySource = $this->byIdentity($kind, $identity);
        ApiError::require(($bySource === null || $bySource === $id) && ($old === null || $bySource === $id), 'IDENTITY_CONFLICT');
        ApiError::require($row['expectedRevision'] === $old?->revision, 'STALE_VERSION');
        if ($old?->revision === 2147483647) {
            $snapshot = $this->snapshot($kind, $row, $old);
            ApiError::require(! ($row['resolveReview'] ?? false) && $this->unchanged($old, $snapshot), 'STALE_VERSION');
        }
    }

    /** @param array<string,string> $identity */
    private function byIdentity(string $kind, array $identity): ?string
    {
        return $this->store->table('intake_'.$kind)->where($identity)
            ->whereRaw('intake_text_key(source_ref) = intake_text_key(?)', [$identity['source_ref']])->value('id');
    }

    /** @param array<array-key, mixed> $row */
    public function bySource(string $kind, array $row): ?stdClass
    {
        $id = $this->byIdentity($kind, $this->identity($kind, $row));
        if ($id === null || $id === $row['id']) {
            return null;
        }

        return $kind === 'collection' ? $this->collection($id) : $this->observation($id);
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    private function identity(string $kind, array $row): array
    {
        return ($kind === 'collection'
            ? ['source_system' => 'kufang-uploads']
            : ['collection_id' => $row['collectionId']]) + ['source_ref' => $row['sourceRef']];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    private function snapshot(string $kind, array $row, ?stdClass $old): array
    {
        unset($row['expectedRevision'], $row['resolveReview']);
        $prior = $old === null ? [] : json_decode($old->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $row['files'] = $this->files[$kind.'Id'][$row['id']] ?? $prior['files'] ?? [];

        return $row;
    }

    /** @param array<array-key, mixed> $snapshot */
    private function unchanged(stdClass $old, array $snapshot): bool
    {
        return Wire::canonical($snapshot) === Wire::canonical(json_decode($old->snapshot, true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<array-key, mixed>  $snapshot
     */
    public function needsReview(array $row, ?stdClass $old, array $snapshot): bool
    {
        if ($old === null || $row['resolveReview']) {
            return false;
        }
        if ($old->needs_review) {
            return true;
        }
        if ($this->unchanged($old, $snapshot)
            || ! $this->store->table('intake_opening_observation')->where('observation_id', $row['id'])->exists()) {
            return false;
        }
        $prior = json_decode($old->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $basis = ['sourceText', 'observedAt', 'files', 'itemId', 'placeId', 'status', 'reviewedTargets'];
        foreach ($basis as $field) {
            if (Wire::canonical($prior[$field]) !== Wire::canonical($snapshot[$field])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $row */
    public function checkMetadata(array $row, Access $projected, IntakeRooms $rooms): void
    {
        $old = $this->observation($row['id']);
        if ($row['resolveReview']) {
            $this->checkResolution($row, $old, $projected, $rooms);

            return;
        }
        if ($row['reviewedTargets'] !== [] || ! $this->needsReview($row, $old, $this->snapshot('observation', $row, $old))) {
            return;
        }
        $places = $this->store->table('intake_opening_observation')->where('observation_id', $row['id'])->pluck('room_id')->all();
        $places[] = $projected->places[$row['placeId']]->room_id ?? null;
        foreach ($this->input->plan['rooms'] as $room) {
            ApiError::require($room['action'] !== 'replace' || ! in_array($room['roomId'], $places, true),
                'REVIEW_REQUIRED', $this->input->path('rooms', $room).'/targets');
        }
    }

    /** @param array<array-key, mixed> $row */
    private function checkResolution(array $row, ?stdClass $old, Access $projected, IntakeRooms $rooms): void
    {
        $path = $this->input->path('observations', $row).'/resolveReview';
        $roomId = $projected->places[$row['placeId']]->room_id ?? null;
        ApiError::require($old?->needs_review === true && $row['status'] === 'imported'
            && $row['itemId'] !== null && $roomId !== null && $row['reviewedTargets'] !== [], 'INVALID_FIELD', $path);
        $room = array_find($this->input->plan['rooms'], static fn ($candidate) => $candidate['roomId'] === $roomId);
        ApiError::require($room !== null, 'INVALID_FIELD', $path);
        if ($room['action'] === 'verify') {
            $basis = $rooms->preview($room);
            ApiError::require($basis['beforeDigest'] === $basis['targetDigest'], 'INVALID_FIELD', $path);
        }
        $targets = [];
        foreach ($room['targets'] as $target) {
            if ($target['qty'] !== '0') {
                $targets[Wire::canonical($target['key'])] = true;
            }
        }
        foreach ($row['reviewedTargets'] as $key) {
            ApiError::require($key['itemId'] === $row['itemId'] && isset($targets[Wire::canonical($key)]), 'INVALID_FIELD', $path);
        }
    }

    /** @return array<array-key, mixed> */
    public function write(): array
    {
        $collections = $observations = [];
        foreach ($this->collections as $row) {
            $collections[$row['id']] = $this->writeRevision('collection', $row)['revision'];
        }
        foreach ($this->observations as $row) {
            $observations[$row['id']] = $this->writeRevision('observation', $row);
        }

        return [$collections, $observations];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    private function writeRevision(string $kind, array $row): array
    {
        $id = $row['id'];
        $old = $kind === 'collection' ? $this->collection($id) : $this->observation($id);
        $snapshot = $this->snapshot($kind, $row, $old);
        $collection = $kind === 'observation' ? $this->collection($row['collectionId']) : null;
        $needsReview = $kind === 'observation' && $this->needsReview($row, $old, $snapshot);
        $same = $old !== null && ! ($row['resolveReview'] ?? false) && $this->unchanged($old, $snapshot)
            && ($collection === null || $old->collection_revision === $collection->revision);
        $revision = ($old->revision ?? 0) + ($same ? 0 : 1);
        ApiError::require($revision <= 2147483647, 'STALE_VERSION');
        if (! $same) {
            $head = $this->store->table('intake_'.$kind);
            if ($old === null) {
                $head->insert(['id' => $id, 'revision' => $revision] + $this->identity($kind, $row));
            } else {
                $head->where('id', $id)->update(['revision' => $revision]);
            }
            $fields = $collection === null ? [] : [
                'collection_id' => $collection->id, 'collection_revision' => $collection->revision,
                'item_id' => $row['itemId'], 'needs_review' => $needsReview,
            ];
            $this->store->table('intake_'.$kind.'_revision')->insert([
                $kind.'_id' => $id, 'revision' => $revision, 'place_id' => $row['placeId'],
                'plan_id' => $this->input->plan['planId'], 'version' => $this->input->plan['version'],
                'snapshot' => Wire::canonical($snapshot), 'source_revision' => $row['sourceRevision'],
            ] + $fields);
        }

        return ['id' => $id, 'revision' => $revision, 'status' => $row['status'] ?? null, 'needsReview' => $needsReview];
    }

    /**
     * @param  array<array-key, mixed>  $collections
     * @param  array<array-key, mixed>  $observations
     */
    public function writeEvidence(array $collections, array $observations): void
    {
        foreach ($this->input->plan['evidenceLinks'] as $row) {
            $this->store->table('intake_evidence_link')->insert([
                'plan_id' => $this->input->plan['planId'], 'version' => $this->input->plan['version'],
                'digest' => $row['digest'], 'filename' => $row['filename'], 'room_id' => $row['roomId'],
                'collection_id' => $row['collectionId'], 'collection_revision' => $collections[$row['collectionId']] ?? null,
                'observation_id' => $row['observationId'], 'observation_revision' => $observations[$row['observationId']]['revision'] ?? null,
            ]);
        }
    }
}
