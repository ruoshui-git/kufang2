<?php

namespace App\Domain\Media;

use App\Domain\Jobs\Worker;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use DateTimeImmutable;
use stdClass;

final class MediaRetention
{
    private const GRAPH_LIMIT = 1024;

    private const MINIMUM_HORIZON = 3024000;

    public function __construct(private readonly Store $store) {}

    public static function configuredHorizon(): ?int
    {
        $setting = config('media.retention_seconds');
        if (! is_string($setting) && ! is_int($setting)) {
            return null;
        }
        $horizon = filter_var($setting, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => self::MINIMUM_HORIZON, 'max_range' => 2147483647],
        ]);

        return $horizon === false ? null : $horizon;
    }

    public function schedule(string $now, ?int $horizon, int $limit): int
    {
        $state = $this->store->table('m4_media_scan')->lockForUpdate()->first();
        $enabled = $horizon !== null && $horizon >= self::MINIMUM_HORIZON && $horizon <= 2147483647;
        $horizon = $enabled ? $horizon : null;
        if ($state->horizon_seconds !== $horizon) {
            $this->store->table('m4_media_scan')->update(['horizon_seconds' => $horizon]);
        }
        if ($horizon === null) {
            return 0;
        }
        $actor = $this->store->table('account')->orderByDesc('enabled')->orderBy('id')->value('id');
        if ($actor === null) {
            return 0;
        }
        $limit = min(500, max(1, $limit));
        $query = $this->store->table('blob as b')->leftJoin('m4_media_orphan as o', 'o.digest', '=', 'b.digest')
            ->orderBy('b.digest')->limit($limit);
        if ($state->after_digest !== null) {
            $query->where('b.digest', '>', $state->after_digest);
        }
        $candidates = $query->get(['b.digest', 'o.since', 'o.reclaimed']);
        $this->store->table('m4_media_scan')->update(['after_digest' => $candidates->count() < $limit ? null : $candidates->last()?->digest]);
        $queued = 0;
        foreach ($candidates as $row) {
            if ($row->reclaimed) {
                continue;
            }
            $sources = $this->sources($row->digest);
            $pinned = count($sources) > self::GRAPH_LIMIT || $this->pinned($sources, $now);
            if ($pinned ? $row->since === null : ($row->since !== null && ! $this->due($row->since, $horizon, $now))) {
                continue;
            }
            if (! $this->store->table('outbox')->where('topic', MediaWork::CLEANUP)->whereIn('state', ['ready', 'leased'])
                ->where('payload->digest', $row->digest)->exists()) {
                MediaWork::enqueue($this->store, MediaWork::CLEANUP, $actor, $now, ['digest' => $row->digest]);
                $queued++;
            }
        }

        return $queued;
    }

    private function due(string $since, int $horizon, string $now): bool
    {
        return (new DateTimeImmutable($since))->modify('+'.$horizon.' seconds')->format(Wire::INSTANT) <= $now;
    }

    public function clean(Worker $worker, stdClass $job): bool
    {
        $digest = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR)['digest'];
        if (! $worker->beforePublish($this->store)) {
            return false;
        }

        return $worker->transaction(function () use ($worker, $job, $digest): bool {
            $this->store->guard('recovery', 'admission', shared: true);
            $sources = $this->sources($digest);
            if (count($sources) <= self::GRAPH_LIMIT) {
                foreach ($sources as $source) {
                    $this->store->guard('blob', $source);
                }
                // Another derivative may have published while the guards were acquired.
                ApiError::require(array_diff($this->sources($digest), $sources) === [], 'RETRYABLE');
            }
            $horizon = $this->store->table('m4_media_scan')->sharedLock()->first()->horizon_seconds;
            $now = $worker->clock();
            if (! Worker::fence($this->store, $job, $now)) {
                return false;
            }
            $configured = self::configuredHorizon();
            if ($configured !== null && $horizon !== null && count($sources) <= self::GRAPH_LIMIT) {
                // Honor the longer horizon if the scheduler and worker disagree during a rollout.
                $this->recheck($digest, $sources, max($configured, $horizon), $now);
            }
            Worker::finish($this->store, $job, $now, null);

            return true;
        });
    }

    /** @param list<string> $sources */
    private function recheck(string $digest, array $sources, int $horizon, string $now): void
    {
        $marker = $this->store->table('m4_media_orphan')->where('digest', $digest);
        $orphan = $marker->first();
        if ($this->pinned($sources, $now)) {
            $marker->delete();

            return;
        }
        if ($orphan === null) {
            $this->store->table('m4_media_orphan')->insert(['digest' => $digest, 'since' => $now]);

            return;
        }
        if ($orphan->reclaimed || ! $this->due($orphan->since, $horizon, $now)) {
            return;
        }
        // Re-staging an ancestor clears its marker even when this derivative did
        // not get scanned during the renewed pin. Age the entire source set.
        $sourceMarkers = $this->store->table('m4_media_orphan')->whereIn('digest', $sources)->pluck('since')->all();
        if (count($sourceMarkers) !== count($sources)
            || ! array_all($sourceMarkers, fn ($since) => $this->due($since, $horizon, $now))) {
            return;
        }
        $proof = $this->store->db->scalar(
            'SELECT kufang.m6_can_reclaim(string_to_array(?, \',\')::kufang.sha256[], ?::timestamptz)',
            [implode(',', $sources), max($sourceMarkers)],
        );
        if (! $proof) {
            return;
        }
        Media::reclaim($digest);
        $this->store->db->delete(<<<'SQL'
            DELETE FROM kufang.m4_media_derivation md
            USING kufang.derivative d
            WHERE d.digest = ? AND md.original_digest = d.original_digest AND md.profile = d.profile
            SQL, [$digest]);
        $this->store->table('m4_media_derivation')->where('original_digest', $digest)->delete();
        $this->store->table('derivative')->where('digest', $digest)->orWhere('original_digest', $digest)->delete();
        $marker->update(['reclaimed' => true]);
    }

    /** @return list<string> */
    private function sources(string $digest): array
    {
        $limit = self::GRAPH_LIMIT + 1;
        $rows = $this->store->db->select(<<<'SQL'
            WITH RECURSIVE sources(digest) AS (
                SELECT ?::kufang.sha256
                UNION
                SELECT d.original_digest FROM kufang.derivative d JOIN sources s ON s.digest = d.digest
            )
            SELECT digest FROM sources LIMIT ?
            SQL, [$digest, $limit]);
        $digests = array_column($rows, 'digest');
        sort($digests, SORT_STRING);

        return $digests;
    }

    /** @param list<string> $sources */
    private function pinned(array $sources, string $now): bool
    {
        $digests = implode(',', $sources);

        return (bool) $this->store->db->scalar(<<<'SQL'
            WITH sources AS (SELECT unnest(string_to_array(?, ',')) AS digest)
            SELECT EXISTS (
                SELECT 1 FROM sources s JOIN kufang.attachment a ON a.digest = s.digest
                WHERE NOT a.detached OR EXISTS (
                    SELECT 1 FROM kufang.m4_media_item_attachment m WHERE m.attachment_id = a.id AND m.superseded
                ) OR EXISTS (
                    SELECT 1 FROM kufang.intake_media im WHERE im.attachment_id = a.id
                ) OR EXISTS (
                    SELECT 1 FROM kufang.signed_receipt_evidence se WHERE se.attachment_id = a.id
                )
                UNION ALL SELECT 1 FROM sources s JOIN kufang.intake_evidence_link il ON il.digest = s.digest
                UNION ALL SELECT 1 FROM sources s JOIN kufang.staged_upload su ON su.digest = s.digest WHERE su.expires_at > ?
                UNION ALL SELECT 1 FROM sources s JOIN kufang.record_pdf p ON p.artifact_digest = s.digest
                UNION ALL SELECT 1 FROM sources s JOIN kufang.m4_media_archive_pin p ON p.digest = s.digest
                UNION ALL SELECT 1 FROM sources s JOIN kufang.outbox o ON o.payload->>'originalDigest' = s.digest
                    WHERE o.topic IN ('thumbnail', 'm4_media_derivative') AND o.state IN ('ready', 'leased')
                UNION ALL
                SELECT 1 FROM kufang.outbox o JOIN kufang.draft d ON d.id::text = o.payload->>'draftId'
                    AND d.version::text = o.payload->>'expectedVersion'
                CROSS JOIN LATERAL jsonb_array_elements(d.input->'evidence') e
                JOIN kufang.staged_upload su ON su.id::text = e->>'uploadId'
                JOIN sources s ON su.digest = s.digest
                WHERE o.topic = 'draft_post' AND o.state IN ('ready', 'leased')
            )
            SQL, [$digests, $now]);
    }
}
