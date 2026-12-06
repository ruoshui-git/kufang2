<?php

namespace App\Domain\Media;

use App\Domain\Jobs\Worker;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;
use stdClass;

final class MediaWork
{
    public const DERIVATIVE = 'm4_media_derivative';

    public const CLEANUP = 'm4_media_cleanup';

    public const TOPICS = [self::DERIVATIVE, self::CLEANUP];

    public static function queueImage(Store $store, string $digest, string $actor, string $now, ?string $event = null): void
    {
        if (! in_array(self::derivativeState($store, $digest, Media::PROFILE), ['ready', 'leased'], true)) {
            self::queueDerivative($store, $digest, Media::PROFILE, $actor, $now, $event);
        }
        self::queueDerivative($store, $digest, Media::PREVIEW, $actor, $now, $event);
    }

    public static function queueThumbnail(Store $store, string $digest, string $actor, string $now, ?string $event = null): void
    {
        $state = self::derivativeState($store, $digest, Media::PROFILE);
        if ($state === null) {
            $store->enqueue('thumbnail', $digest.':'.Media::PROFILE, $actor, $now,
                ['originalDigest' => $digest, 'profile' => Media::PROFILE], event: $event);
        } elseif ($state === 'done' || $state === 'failed') {
            self::queueDerivative($store, $digest, Media::PROFILE, $actor, $now, $event);
        }
    }

    public static function derivativeState(Store $store, string $original, string $profile): ?string
    {
        $state = $store->table('m4_media_derivation as d')->join('outbox as o', 'o.id', '=', 'd.outbox_id')
            ->where(['d.original_digest' => $original, 'd.profile' => $profile])->value('o.state');

        return $state ?? ($profile === Media::PROFILE
            ? $store->table('outbox')->where(['topic' => 'thumbnail', 'effect_key' => $original.':'.$profile])->value('state')
            : null);
    }

    private static function queueDerivative(Store $store, string $original, string $profile, string $actor, string $now, ?string $event = null): void
    {
        $identity = ['original_digest' => $original, 'profile' => $profile];
        if ($store->table('m4_media_derivation')->where($identity)->exists()
            || $store->table('derivative')->where($identity)->exists()) {
            return;
        }
        $job = self::enqueue($store, self::DERIVATIVE, $actor, $now,
            ['originalDigest' => $original, 'profile' => $profile], $event);
        $store->table('m4_media_derivation')->insert($identity + ['outbox_id' => $job]);
    }

    public static function backfill(Store $store, string $now, int $limit = 100): int
    {
        $actor = $store->table('account')->orderByDesc('enabled')->orderBy('id')->value('id');
        if ($actor === null) {
            return 0;
        }
        $digests = $store->table('attachment as a')->join('blob as b', 'b.digest', '=', 'a.digest')
            ->leftJoin('m4_media_item_attachment as layout', 'layout.attachment_id', '=', 'a.id')
            ->whereNotNull('a.item_id')->where(static fn ($q) => $q->where('a.detached', false)->orWhere('layout.superseded', true))
            ->whereIn('b.media_type', [...Media::NATIVE_IMAGE_TYPES, 'image/webp'])
            ->whereNotExists(static fn ($q) => $q->from('kufang.m4_media_derivation as d')->whereColumn('d.original_digest', 'a.digest')
                ->where('d.profile', Media::PREVIEW))
            ->whereNotExists(static fn ($q) => $q->from('kufang.derivative as d')->whereColumn('d.original_digest', 'a.digest')
                ->where('d.profile', Media::PREVIEW))
            ->distinct()->orderBy('a.digest')->limit(min(500, max(1, $limit)))->pluck('a.digest')->all();
        foreach ($digests as $digest) {
            $store->guard('blob', $digest);
            self::queueDerivative($store, $digest, Media::PREVIEW, $actor, $now);
        }

        return count($digests);
    }

    public static function scheduleCleanup(Store $store, string $now, ?int $horizonSeconds = null, int $limit = 100): int
    {
        return (new MediaRetention($store))->schedule($now, $horizonSeconds, $limit);
    }

    /** @param array<array-key,mixed> $payload */
    public static function enqueue(Store $store, string $topic, string $actor, string $now, array $payload, ?string $event = null): string
    {
        return (string) $store->db->scalar('SELECT kufang.m4_enqueue_media(?, ?, ?, ?, ?, ?)', [
            $topic, (string) Str::uuid(), $actor, $now, Wire::canonical($payload), $event,
        ]);
    }

    public static function run(Worker $worker, stdClass $job): bool
    {
        self::validatePayload($job);

        return match ($job->topic) {
            self::DERIVATIVE => self::derive($worker, $job),
            self::CLEANUP => (new MediaRetention($worker->store()))->clean($worker, $job),
            default => throw new \LogicException('Unknown media job'),
        };
    }

    public static function currentError(Store $store, stdClass $job, string $now): ?string
    {
        try {
            self::validatePayload($job);
        } catch (ApiError $error) {
            return $error->error;
        }

        return null;
    }

    private static function validatePayload(stdClass $job): void
    {
        $schema = $job->topic === self::CLEANUP ? ['digest' => 'digest']
            : ['originalDigest' => 'digest', 'profile' => 'thumbnail|preview'];
        Wire::normalize(json_decode($job->payload, false, 512, JSON_THROW_ON_ERROR), $schema);
    }

    private static function derive(Worker $worker, stdClass $job): bool
    {
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $original = $payload['originalDigest'];
        $profile = $payload['profile'];
        $store = $worker->store();
        [$type, $bytes, $digest] = $worker->prepare($job, function () use ($worker, $store, $original, $profile): array {
            $type = $worker->transaction(fn () => $store->table('blob')->where('digest', $original)->value('media_type'), read: true);
            $source = Media::read($original);
            ApiError::require($type !== null && $source !== null, 'RETRYABLE');
            $bytes = $profile === Media::PROFILE ? Media::thumbnail($source, $type) : Media::previewImage($source, $type);

            return [$type, $bytes, hash('sha256', $bytes)];
        });
        if (! $worker->renew((string) $job->id, $job->lease_token) || ! $worker->beforePublish($store)) {
            return false;
        }

        return $worker->transaction(function () use ($worker, $store, $job, $original, $profile, $type, $bytes, $digest): bool {
            $digests = array_unique([$original, $digest]);
            sort($digests, SORT_STRING);
            foreach ($digests as $id) {
                $store->guard('blob', $id);
            }
            $now = $worker->clock();
            if (! Worker::fence($store, $job, $now)) {
                return false;
            }
            Media::durable($bytes, $digest);
            (new Media($store))->record($digest, $bytes, $type, $now);
            $store->table('derivative')->insertOrIgnore(['original_digest' => $original, 'profile' => $profile, 'digest' => $digest]);
            Worker::finish($store, $job, $now, null, ['digest' => $digest]);

            return true;
        });
    }
}
