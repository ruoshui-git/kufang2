<?php

namespace App\Domain\Notifications;

use App\Domain\Access\Access;
use App\Domain\Jobs\Worker;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use JsonException;
use stdClass;

final class NotificationWork
{
    public const TOPICS = ['notification_fanout', 'notification_digest', 'notification_push'];

    public static function run(Worker $worker, stdClass $job): bool
    {
        $store = $worker->store();
        // Notifications have no work to prepare before the fenced transaction.
        if (! $worker->prepare($job, fn (): bool => $worker->beforePublish($store), heartbeat: false)) {
            return false;
        }

        return $worker->transaction(function () use ($worker, $store, $job): bool {
            $payload = self::payload($job);
            if ($job->topic === 'notification_push') {
                return self::dispatch($worker, $store, $job, $payload);
            }
            $accounts = $store->table('account')->where('enabled', true);
            if ($payload['kind'] === 'export' || $job->topic === 'notification_digest') {
                $accounts->where('id', $job->actor_id);
            } else {
                $accounts->where('id', '<>', $job->actor_id);
            }
            $actors = $accounts->orderBy('id')->sharedLock()->pluck('id');
            $store->guard('place', 'topology', shared: true);
            $now = $worker->clock();
            if (! Worker::fence($store, $job, $now)) {
                return false;
            }
            foreach ($actors as $actor) {
                $notices = new Notifications($store, Access::principal($store, $actor));
                try {
                    $notices->publish($payload['kind'], $payload['source'], $now);
                } catch (ApiError $error) {
                    if ($error->error !== 'NOT_FOUND') {
                        throw $error;
                    }
                }
            }
            $finished = $worker->clock();
            ApiError::require(Worker::fence($store, $job, $finished), 'RETRYABLE');
            Worker::finish($store, $job, $finished, null);

            return true;
        });
    }

    public static function currentError(Store $store, stdClass $job, string $now): ?string
    {
        if ($job->topic !== 'notification_push') {
            return null;
        }
        $clock = static fn (): string => $now;
        try {
            self::authorizedDevice($store, $job, self::payload($job), $clock);
        } catch (ApiError $error) {
            return $error->error === 'NOT_FOUND' ? 'FORBIDDEN' : $error->error;
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private static function dispatch(Worker $worker, Store $store, stdClass $job, array $payload): bool
    {
        $device = self::authorizedDevice($store, $job, $payload, $worker->clock(...));
        $now = $worker->clock();
        if (! Worker::fence($store, $job, $now)) {
            return false;
        }
        $status = PushTransport::send($device, $payload['deliveryId']);
        if ($status === 0 || $status === 408 || $status === 429 || $status >= 500) {
            throw new ApiError('RETRYABLE');
        }
        $finished = $worker->clock();
        ApiError::require(Worker::fence($store, $job, $finished), 'RETRYABLE');
        if (in_array($status, [404, 410], true)) {
            $store->table('push_device')->where('id', $device->id)->update(['enabled' => false]);
        }
        $accepted = $status >= 200 && $status < 300;
        Worker::finish($store, $job, $finished, $accepted ? null : 'DEPENDENCY', ['providerAccepted' => $accepted]);

        return true;
    }

    /** @param array<string, mixed> $payload */
    private static function authorizedDevice(Store $store, stdClass $job, array $payload, callable $clock): stdClass
    {
        $test = isset($payload['sessionDigest']);
        $account = $store->table('account')->where('id', $job->actor_id)->sharedLock()->first(['id', 'enabled']);
        ApiError::require($account !== null && $account->enabled, $test ? 'UNAUTHENTICATED' : 'FORBIDDEN');
        $session = $test ? $store->table('auth_session')->where([
            'token_digest' => $payload['sessionDigest'], 'account_id' => $job->actor_id,
        ])->sharedLock()->first(['expires_at']) : null;
        if ($test) {
            ApiError::require($session !== null && Wire::instant($session->expires_at) > $clock(), 'UNAUTHENTICATED');
        }
        $store->guard('place', 'topology', shared: true);
        $store->guard('notification-account', $job->actor_id);
        $access = Access::principal($store, $job->actor_id);
        $devices = new PushDevices($store, $access);
        $device = $devices->owned($payload['deviceId'], delivery: true);
        ApiError::require($device->enabled && PushTransport::configuration()['available'] && PushTransport::supports($device->endpoint), 'DEPENDENCY');
        if (! $test) {
            $notifications = new Notifications($store, $access);
            $notice = $notifications->notice($payload['noticeId']);
            $notifications->source($notice->kind, $notice->source_key, lock: true);
            ApiError::require($notifications->allowsPush($notice->kind), 'FORBIDDEN');
        } else {
            ApiError::require(Wire::instant($session->expires_at) > $clock(), 'UNAUTHENTICATED');
        }

        return $device;
    }

    /** @return array<string, mixed> */
    private static function payload(stdClass $job): array
    {
        try {
            $input = json_decode($job->payload, false, 512, JSON_THROW_ON_ERROR);
            $schema = match ($job->topic) {
                'notification_fanout' => ($input->kind ?? null) === 'export'
                    ? ['kind' => 'literal:export', 'source' => 'uuid']
                    : ['kind' => 'movement|correction|count', 'source' => 'event'],
                'notification_digest' => ['kind' => 'literal:digest', 'source' => 'date'],
                'notification_push' => ['deliveryId' => 'uuid', 'deviceId' => 'uuid'] + (isset($input->sessionDigest)
                    ? ['sessionDigest' => 'digest'] : ['noticeId' => 'uuid']),
                default => throw new ApiError('INTERNAL'),
            };

            return Wire::normalize($input, $schema);
        } catch (ApiError|JsonException) {
            throw new ApiError('INTERNAL');
        }
    }
}
