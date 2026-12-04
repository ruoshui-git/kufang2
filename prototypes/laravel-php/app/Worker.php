<?php

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use stdClass;

final class Worker
{
    private const MAX_ATTEMPTS = 5;

    private readonly Store $store;

    private readonly int $leaseSeconds;

    public function __construct()
    {
        $this->store = new Store('worker');
        $override = config('kufang.test_hooks') ? getenv('P3B_WORKER_LEASE_SECONDS') : false;
        $this->leaseSeconds = $override === false || $override === '' ? 60 : Wire::normalize((int) $override, 'version');
    }

    private function clock(): string
    {
        $manual = getenv('P3B_WORKER_CLOCK');
        if (config('kufang.test_hooks') && $manual !== false && $manual !== '') {
            return $manual === 'real'
                ? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(Wire::INSTANT)
                : Wire::normalize($manual, 'instant');
        }

        return (new Harness($this->store, new Request))->now();
    }

    private static function plus(string $now, int $seconds): string
    {
        return (new DateTimeImmutable($now))->modify("+$seconds seconds")->format(Wire::INSTANT);
    }

    private function transaction(callable $work, bool $read = false): mixed
    {
        return $this->store->db->transaction(function () use ($work, $read) {
            if ($read) {
                $this->store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            $this->store->db->statement('SET LOCAL ROLE kufang_worker');

            return $work();
        });
    }

    private function supportedJob(string $id): Builder
    {
        return $this->store->table('outbox')->where('id', $id)->where('schema_version', 1)
            ->whereIn('topic', ['thumbnail', 'holdings_csv', 'draft_post']);
    }

    private static function backoff(int $attempts): int
    {
        return 2 ** max(0, $attempts - 1);
    }

    private function finishExhaustedLease(string $id): bool
    {
        return $this->transaction(function () use ($id): bool {
            $now = $this->clock();
            $candidate = $this->supportedJob($id)->where('state', 'leased')
                ->where('tries', '>=', self::MAX_ATTEMPTS)->where('lease_until', '<=', $now);
            $job = $candidate->first();
            if ($job === null) {
                return false;
            }
            // Report publication locks its report before it fences the job.
            if ($job->report_id !== null) {
                $this->store->table('report')->where('id', $job->report_id)->lockForUpdate()->first();
            }
            $job = $candidate->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($job === null) {
                return false;
            }
            self::finish($this->store, $job, $now, 'RETRYABLE');

            return true;
        });
    }

    private function claim(string $id): ?stdClass
    {
        return $this->transaction(function () use ($id): ?stdClass {
            $now = $this->clock();
            $row = $this->supportedJob($id)->where('run_after', '<=', $now)->where('tries', '<', self::MAX_ATTEMPTS)
                ->where(static fn ($q) => $q->where('state', 'ready')->orWhere(static fn ($q) => $q
                    ->where('state', 'leased')->where('lease_until', '<=', $now)))
                ->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row === null) {
                return null;
            }
            $row->lease_token = (string) Str::uuid();
            $row->tries++;
            $this->store->table('outbox')->where('id', $id)->update([
                'state' => 'leased', 'lease_token' => $row->lease_token, 'tries' => $row->tries,
                'lease_until' => self::plus($now, $this->leaseSeconds),
                // A crashed worker has already waited through its lease. Keep
                // the backoff floor even when tests inject a shorter lease.
                'run_after' => self::plus($now, self::backoff($row->tries)),
            ]);

            return $row;
        });
    }

    private static function fence(Store $store, stdClass $job, string $now): bool
    {
        return $store->table('outbox')->where('id', $job->id)->where('state', 'leased')
            ->where('lease_token', $job->lease_token)->where('lease_until', '>', $now)->lockForUpdate()->first() !== null;
    }

    private static function finish(Store $store, stdClass $job, string $now, ?string $error, array $outcome = []): void
    {
        if ($error === null) {
            $store->table('outbox_effect')->insertOrIgnore([
                'outbox_id' => $job->id, 'completed_at' => $now, 'outcome' => Wire::canonical((object) $outcome),
            ]);
        }
        if ($error !== null && $job->report_id !== null) {
            $store->table('report')->where('id', $job->report_id)->where('state', 'queued')->update(['state' => 'failed']);
        }
        $store->table('outbox')->where('id', $job->id)->update([
            'state' => $error === null ? 'done' : 'failed', 'lease_token' => null, 'lease_until' => null, 'error_code' => $error,
        ]);
    }

    public function once(string $id): void
    {
        if ($this->finishExhaustedLease($id)) {
            Harness::cli($this->store, 'P3B_WORKER_GATE_AFTER_COMMIT');

            return;
        }
        $job = $this->claim($id);
        if ($job === null) {
            return;
        }
        try {
            $completed = match ($job->topic) {
                'holdings_csv' => $this->report($job),
                'thumbnail' => $this->thumbnail($job),
                'draft_post' => $this->draft($job),
                default => throw new \LogicException('Claimed unsupported job'),
            };
        } catch (PDOException|RuntimeException $error) {
            if (! $error instanceof ApiError) {
                report($error);
            }
            $completed = $this->retry($job, $error instanceof ApiError && $error->error !== 'RETRYABLE' ? $error->error : null);
        }
        if ($completed) {
            Harness::cli($this->store, 'P3B_WORKER_GATE_AFTER_COMMIT');
        }
    }

    private function beforePublish(Store $store): bool
    {
        try {
            Harness::cli($store, 'P3B_WORKER_GATE_BEFORE_PUBLISH');
        } catch (PDOException) {
            // A stopped gate models loss of the worker. Leave its lease for reclaim.
            return false;
        }
        if (config('kufang.test_hooks') && getenv('P3B_WORKER_FAULT') === 'transient-before-publish') {
            throw new ApiError('RETRYABLE');
        }

        return true;
    }

    private function renew(string $id, string $token): bool
    {
        return $this->transaction(function () use ($id, $token): bool {
            $this->store->db->statement("SET LOCAL statement_timeout = '1s'");
            $now = $this->clock();

            return $this->store->table('outbox')->where('id', $id)->where('state', 'leased')
                ->where('lease_token', $token)->where('lease_until', '>', $now)
                ->update(['lease_until' => self::plus($now, $this->leaseSeconds)]) === 1;
        });
    }

    public function heartbeat(string $id, string $token): void
    {
        // The control pipe closes if the parent exits, including an abrupt crash.
        $interval = intdiv($this->leaseSeconds * 1_000_000, 3);
        do {
            $read = [STDIN];
            $write = $except = null;
            $ready = stream_select($read, $write, $except, intdiv($interval, 1_000_000), $interval % 1_000_000);
        } while ($ready === 0 && $this->renew($id, $token));
    }

    private function prepare(stdClass $job, callable $work): mixed
    {
        // A child process has its own PostgreSQL connection and can renew
        // while this worker is in a snapshot transaction or blocked in GD.
        $process = proc_open(
            [PHP_BINARY, base_path('docker/console.php'), 'worker-heartbeat', (string) $job->id, $job->lease_token],
            [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR],
            $pipes,
        );
        if ($process === false) {
            throw new RuntimeException('Unable to start lease heartbeat');
        }
        try {
            Harness::cli($this->store, 'P3B_WORKER_GATE_DURING_PREPARE');

            return $work();
        } finally {
            fclose($pipes[0]);
            proc_close($process);
        }
    }

    private function retry(stdClass $job, ?string $permanent): bool
    {
        return $this->transaction(function () use ($job, $permanent): bool {
            if ($job->report_id !== null) {
                $this->store->table('report')->where('id', $job->report_id)->lockForUpdate()->first();
            }
            $now = $this->clock();
            if (! self::fence($this->store, $job, $now)) {
                return false;
            }
            if ($permanent !== null || $job->tries >= self::MAX_ATTEMPTS) {
                self::finish($this->store, $job, $now, $permanent ?? 'RETRYABLE');

                return true;
            }
            $this->store->table('outbox')->where('id', $job->id)->update([
                'state' => 'ready', 'lease_token' => null, 'lease_until' => null,
                'run_after' => self::plus($now, self::backoff($job->tries)),
            ]);

            return false;
        });
    }

    private function report(stdClass $job): bool
    {
        $artifact = $this->prepare($job, function () use ($job): ?array {
            $artifact = $this->reportSnapshot($job);
            if ($artifact !== null) {
                Media::durable($artifact['bytes'], $artifact['digest']);
            }

            return $artifact;
        });
        if (! $this->renew((string) $job->id, $job->lease_token) || ! $this->beforePublish($this->store)) {
            return false;
        }

        return $this->publishReport($job, $artifact);
    }

    private function reportSnapshot(stdClass $job): ?array
    {
        return $this->transaction(function () use ($job): ?array {
            if (! $this->store->table('account')->select('id')->where('id', $job->actor_id)->where('enabled', true)->exists()) {
                return null;
            }
            $access = Access::principal($this->store, $job->actor_id);
            try {
                return (new Reports($this->store, $access))->generate($job->report_id, $this->clock());
            } catch (ApiError $error) {
                if ($error->error === 'NOT_FOUND') {
                    return null;
                }

                throw $error;
            }
        }, read: true);
    }

    private function publishReport(stdClass $job, ?array $artifact): bool
    {
        return $this->transaction(function () use ($job, $artifact): bool {
            $account = $this->store->table('account')->select('id', 'enabled')->where('id', $job->actor_id)->sharedLock()->first();
            $this->store->table('report')->where('id', $job->report_id)->lockForUpdate()->first();
            $reports = new Reports($this->store, Access::principal($this->store, $job->actor_id));
            $allowed = $artifact !== null && ($account->enabled ?? false);
            if ($allowed) {
                try {
                    $reports->visible($job->report_id);
                } catch (ApiError $error) {
                    if ($error->error !== 'NOT_FOUND') {
                        throw $error;
                    }
                    $allowed = false;
                }
            }
            if ($allowed) {
                $this->store->guard('blob', $artifact['digest']);
            }
            $now = $this->clock();
            if (! self::fence($this->store, $job, $now)) {
                return false;
            }
            if (! $allowed) {
                self::finish($this->store, $job, $now, 'FORBIDDEN');
            } else {
                $attachment = $reports->publish($job->report_id, $artifact, $now);
                self::finish($this->store, $job, $now, null, ['attachmentId' => $attachment]);
            }

            return true;
        });
    }

    private function thumbnail(stdClass $job): bool
    {
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $original = $payload['originalDigest'];
        $profile = $payload['profile'];
        [$blob, $bytes, $digest] = $this->prepare($job, function () use ($original): array {
            $blob = $this->transaction(fn () => $this->store->table('blob')->where('digest', $original)->first(), read: true);
            $source = Media::read($original);
            if ($blob === null || $source === null) {
                throw new ApiError('RETRYABLE');
            }
            $bytes = Media::thumbnail($source, $blob->media_type);
            $digest = hash('sha256', $bytes);
            Media::durable($bytes, $digest);

            return [$blob, $bytes, $digest];
        });
        if (! $this->renew((string) $job->id, $job->lease_token) || ! $this->beforePublish($this->store)) {
            return false;
        }

        return $this->transaction(function () use ($job, $blob, $original, $profile, $bytes, $digest): bool {
            $digests = array_unique([$original, $digest]);
            sort($digests, SORT_STRING);
            foreach ($digests as $id) {
                $this->store->guard('blob', $id);
            }
            $now = $this->clock();
            if (! self::fence($this->store, $job, $now)) {
                return false;
            }
            $media = new Media($this->store);
            $media->record($digest, $bytes, $blob->media_type, $now);
            $this->store->table('derivative')->insertOrIgnore(['original_digest' => $original, 'profile' => $profile, 'digest' => $digest]);
            self::finish($this->store, $job, $now, null, ['digest' => $digest]);

            return true;
        });
    }

    private function draft(stdClass $job): bool
    {
        $store = new Store('draft_worker');
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $id = $payload['draftId'];
        $input = ['expectedVersion' => $payload['expectedVersion']];
        if (! $this->beforePublish($store)) {
            return false;
        }

        return $store->db->transaction(function () use ($store, $job, $payload, $id, $input): bool {
            $request = new Request;
            $request->headers->set('X-P3A-Clock', $this->clock());
            $hooks = new Harness($store, $request);
            $access = Access::fromSession($store, $hooks, $payload['sessionDigest'], true);
            ApiError::require($access->actor === $job->actor_id, 'FORBIDDEN');
            $receipt = ['actor_id' => $access->actor, 'command' => 'draft_post', 'request_key' => $payload['requestKey']];
            $store->guard('receipt', Wire::canonical(array_values($receipt)));
            $store->guard('draft', $id);
            $store->table('draft')->where('id', $id)->lockForUpdate()->first();
            $drafts = new Drafts($store, $access);
            $draft = $drafts->visible($id, removedError: 'STALE_VERSION');
            $scope = new WriteScope($store, $access);
            $scope->discover(Drafts::command($draft->kind), Drafts::input($draft), []);
            $scope->resources[] = ['type' => 'draft', 'id' => $id, 'ownerId' => $access->actor];
            $places = array_keys($scope->places);
            sort($places, SORT_STRING);
            $locks = $access->lockPlaces($places);
            $scope->guardMasters();
            $access->clearItemVisibility();
            WriteScope::visibleStored($store, $access, $scope->targets());
            $now = $hooks->now();
            $access->assertSessionAt($now);
            // Posting obtains upload and digest guards too. This transaction is
            // rolled back in full if the leased token has stopped owning the job.
            $result = $drafts->change('POST /drafts/{id}/confirm', $id, $input, $draft, $locks, $places, $now);
            $fresh = $hooks->now();
            $access->assertSessionAt($fresh);
            if (! self::fence($store, $job, $fresh)) {
                throw new ApiError('RETRYABLE');
            }
            $targets = $scope->targets();
            $targets['attachmentIds'] = $result['attachmentIds'];
            $store->table('request_receipt')->insert($receipt + [
                'digest' => Wire::digest(['contractVersion' => 1, 'command' => 'draft_post', 'target' => ['id' => $id], 'input' => $input]),
                'targets' => Wire::canonical($targets), 'response' => Wire::canonical(['data' => $result]), 'http_status' => 201,
            ]);
            self::finish($store, $job, $fresh, null, ['eventId' => $result['eventId']]);

            return true;
        });
    }

    public static function job(Store $store, Access $access, string $id): array
    {
        $row = $store->table('outbox')->where('id', $id)->where('actor_id', $access->actor)->first();
        ApiError::require($row !== null, 'NOT_FOUND');
        if ($row->report_id !== null) {
            (new Reports($store, $access))->visible($row->report_id);
        } elseif ($row->topic === 'draft_post') {
            $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            $targets = $store->table('request_receipt')->where('actor_id', $access->actor)
                ->where('command', 'POST /drafts/{id}/queue')->where('response->data->jobId', $id)->value('targets');
            (new Drafts($store, $access))->visible($payload['draftId'], retainedScope: $targets === null ? null : json_decode($targets, true, 512, JSON_THROW_ON_ERROR));
        } elseif ($row->event_id !== null) {
            $access->visibleEvent((string) $row->event_id);
        }
        $effect = $store->table('outbox_effect')->where('outbox_id', $id)->value('outcome');
        $outcome = $effect === null ? [] : json_decode($effect, true, 512, JSON_THROW_ON_ERROR);

        return ['id' => $id, 'status' => $row->state, 'eventId' => $outcome['eventId'] ?? null, 'errorCode' => $row->error_code];
    }
}
