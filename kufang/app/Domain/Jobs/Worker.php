<?php

namespace App\Domain\Jobs;

use App\Domain\Access\Access;
use App\Domain\Drafts\Drafts;
use App\Domain\Exports\ExportWork;
use App\Domain\Media\Media;
use App\Domain\Media\MediaWork;
use App\Domain\Notifications\NotificationWork;
use App\Domain\Print\PdfRenderer;
use App\Domain\Print\PrintJobs;
use App\Domain\Reports\Reports;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\DatabaseFailure;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Posting;
use App\Domain\Stock\WriteScope;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use stdClass;

final class Worker
{
    private const MAX_ATTEMPTS = 5;

    private readonly Store $store;

    private readonly int $leaseSeconds;

    private readonly ExecutionContext $context;

    public function __construct(private readonly bool $explicit = false)
    {
        $this->store = new Store;
        $this->context = $this->context($this->store);
        $override = $this->context->option('P3B_WORKER_LEASE_SECONDS');
        $this->leaseSeconds = $override === null ? 60 : Wire::normalize((int) $override, 'version');
    }

    private function context(Store $store): ExecutionContext
    {
        return $this->explicit ? ExecutionContext::for($store) : new ExecutionContext($store);
    }

    public function usesExplicitHooks(): bool
    {
        return $this->explicit;
    }

    public function exportTestDeadline(): ?float
    {
        $seconds = $this->context->option('P3B_EXPORT_DEADLINE_SECONDS');

        return $seconds === null ? null : max(0.1, min(120.0, (float) $seconds));
    }

    /** @param callable(callable(): void): mixed $work */
    public function prepareExport(stdClass $job, callable $work): mixed
    {
        if ($this->context->option('P3B_WORKER_GATE_DURING_PREPARE') !== null) {
            return $this->prepare($job, static fn (): mixed => $work(static fn () => null));
        }
        $interval = intdiv($this->leaseSeconds * 1_000_000_000, 3);
        $next = hrtime(true) + $interval;

        return $work(function () use ($job, $interval, &$next): void {
            if (hrtime(true) >= $next) {
                ApiError::require($this->renew((string) $job->id, $job->lease_token), 'STALE_VERSION');
                $next = hrtime(true) + $interval;
            }
        });
    }

    public function store(): Store
    {
        return $this->store;
    }

    public function clock(): string
    {
        $manual = $this->context->option('P3B_WORKER_CLOCK');

        return match ($manual) {
            null => $this->context->now(),
            'real' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(Wire::INSTANT),
            default => Wire::normalize($manual, 'instant'),
        };
    }

    private static function plus(string $now, int $seconds): string
    {
        return (new DateTimeImmutable($now))->modify("+$seconds seconds")->format(Wire::INSTANT);
    }

    public function transaction(callable $work, bool $read = false): mixed
    {
        return $this->store->db->transaction(function () use ($work, $read) {
            if ($read) {
                $this->store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            $this->store->db->statement('SET LOCAL ROLE kufang_worker');

            return $work();
        });
    }

    private function supportedJobs(): Builder
    {
        $topics = ['thumbnail', 'holdings_csv'];
        if (config('database.connections.draft_worker.username') && config('database.connections.draft_worker.password')) {
            array_push($topics, 'draft_post', 'record_pdf');
        }

        return $this->store->table('outbox')->where('schema_version', 1)
            ->whereIn('topic', [...$topics, ...array_keys(self::m4Handlers())]);
    }

    /** @return array<string, class-string<ExportWork|MediaWork|NotificationWork>> */
    private static function m4Handlers(): array
    {
        $handlers = ['m4_export' => ExportWork::class];
        foreach ([MediaWork::class, NotificationWork::class] as $handler) {
            foreach ($handler::TOPICS as $topic) {
                $handlers[$topic] = $handler;
            }
        }

        return $handlers;
    }

    public function poll(): void
    {
        $ids = $this->transaction(function (): array {
            $now = $this->clock();

            return $this->supportedJobs()->where('run_after', '<=', $now)
                ->where(static fn (Builder $ready) => $ready->where('state', 'ready')
                    ->orWhere(static fn (Builder $expired) => $expired->where('state', 'leased')->where('lease_until', '<=', $now)))
                ->orderBy('run_after')->orderBy('id')->limit(25)->pluck('id')->all();
        }, read: true);
        foreach ($ids as $id) {
            if ($this->once((string) $id)) {
                return;
            }
        }
    }

    private static function backoff(int $attempts): int
    {
        return 2 ** max(0, $attempts - 1);
    }

    private function finishExhaustedLease(string $id): bool
    {
        $candidate = fn () => $this->supportedJobs()->where('id', $id)->where('state', 'leased')
            ->where('tries', '>=', self::MAX_ATTEMPTS)->where('lease_until', '<=', $this->clock());
        $job = $this->transaction(fn () => $candidate()->first(), read: true);
        if ($job === null) {
            return false;
        }

        return $this->withCurrentOutcome($job, function (Store $store, ?string $currentError) use ($job): bool {
            $now = $this->clock();
            $lease = $store->table('outbox')->where('id', $job->id)->where('state', 'leased')
                ->where('lease_token', $job->lease_token)->where('lease_until', '<=', $now)
                ->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($lease === null) {
                return false;
            }
            self::finish($store, $lease, $now, $currentError ?? 'RETRYABLE');

            return true;
        });
    }

    private function claim(string $id): ?stdClass
    {
        return $this->transaction(function () use ($id): ?stdClass {
            $now = $this->clock();
            $row = $this->supportedJobs()->where('id', $id)->where('run_after', '<=', $now)->where('tries', '<', self::MAX_ATTEMPTS)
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

    public static function fence(Store $store, stdClass $job, string $now): bool
    {
        return $store->table('outbox')->where('id', $job->id)->where('state', 'leased')
            ->where('lease_token', $job->lease_token)->where('lease_until', '>', $now)->lockForUpdate()->first() !== null;
    }

    /** @param array<array-key, mixed> $outcome */
    public static function finish(Store $store, stdClass $job, string $now, ?string $error, array $outcome = []): void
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
        if ($job->topic === 'm4_export') {
            ExportWork::notify($store, $job, $now, $error);
        }
    }

    public function once(string $id): bool
    {
        if ($this->finishExhaustedLease($id)) {
            $this->context->cliGate('P3B_WORKER_GATE_AFTER_COMMIT');

            return true;
        }
        $job = $this->claim($id);
        if ($job === null) {
            return false;
        }
        $handler = self::m4Handlers()[$job->topic] ?? null;
        try {
            $completed = match ($job->topic) {
                'holdings_csv' => $this->report($job),
                'thumbnail' => $this->thumbnail($job),
                'draft_post' => $this->draft($job),
                'record_pdf' => $this->printRecord($job),
                default => $handler !== null ? $handler::run($this, $job) : throw new \LogicException('Claimed unsupported job'),
            };
        } catch (LostConnectionException|RuntimeException $error) {
            if ($error instanceof PDOException || $error instanceof LostConnectionException) {
                DatabaseFailure::report($error, $job->topic, (string) $job->id);
            } elseif (! $error instanceof ApiError) {
                report($error);
            }
            $completed = $this->retry($job, $error instanceof ApiError && $error->error !== 'RETRYABLE' ? $error->error : null);
        }
        if ($completed) {
            $this->context->cliGate('P3B_WORKER_GATE_AFTER_COMMIT');
        }

        return true;
    }

    public function beforePublish(Store $store): bool
    {
        try {
            $this->context($store)->cliGate('P3B_WORKER_GATE_BEFORE_PUBLISH');
        } catch (PDOException) {
            // A stopped gate models loss of the worker. Leave its lease for reclaim.
            return false;
        }
        if ($this->context->option('P3B_WORKER_FAULT') === 'transient-before-publish') {
            throw new ApiError('RETRYABLE');
        }

        return true;
    }

    public function renew(string $id, string $token): bool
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

    public function prepare(stdClass $job, callable $work, bool $heartbeat = true): mixed
    {
        if (! $heartbeat && $this->context->option('P3B_WORKER_GATE_DURING_PREPARE') === null
            && $this->context->option('P3B_WORKER_GATE_BEFORE_PUBLISH') === null) {
            return $work();
        }

        // A child process has its own PostgreSQL connection and can renew
        // while this worker is in a snapshot transaction or blocked in GD.
        $process = proc_open(
            [PHP_BINARY, base_path('artisan'), 'kufang:worker-heartbeat', (string) $job->id, $job->lease_token, ...($this->explicit ? ['--explicit'] : [])],
            [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR],
            $pipes,
        );
        if ($process === false) {
            throw new RuntimeException('Unable to start lease heartbeat');
        }
        try {
            $this->context->cliGate('P3B_WORKER_GATE_DURING_PREPARE');

            return $work();
        } finally {
            fclose($pipes[0]);
            proc_close($process);
        }
    }

    private function retry(stdClass $job, ?string $permanent): bool
    {
        return $this->withCurrentOutcome($job, function (Store $store, ?string $currentError) use ($job, $permanent): bool {
            $now = $this->clock();
            if (! self::fence($store, $job, $now)) {
                return false;
            }
            $error = $currentError ?? $permanent;
            if ($error !== null || $job->tries >= self::MAX_ATTEMPTS) {
                self::finish($store, $job, $now, $error ?? 'RETRYABLE');

                return true;
            }
            $store->table('outbox')->where('id', $job->id)->update([
                'state' => 'ready', 'lease_token' => null, 'lease_until' => null,
                'run_after' => self::plus($now, self::backoff($job->tries)),
            ]);

            return false;
        });
    }

    private function withCurrentOutcome(stdClass $job, callable $finish): bool
    {
        if ($job->topic === 'record_pdf') {
            $store = new Store('draft_worker');

            return $store->db->transaction(function () use ($store, $job, $finish): bool {
                $error = null;
                try {
                    $this->currentPrint($store, $job);
                } catch (ApiError $denied) {
                    $error = $denied->error;
                }

                return $finish($store, $error);
            });
        }
        if ($job->topic === 'draft_post') {
            $store = new Store('draft_worker');

            return $store->db->transaction(function () use ($store, $job, $finish): bool {
                try {
                    [$access, $draft] = $this->currentDraft($store, $job);
                    $body = Drafts::input($draft);
                    [, $places, $locks] = $this->draftScope($store, $access, $draft, $body);
                    $now = $this->clock();
                    $access->assertSessionAt($now);
                    $posting = new Posting($store, $access, $locks, $now);
                    $posting->authorizeBasic($draft->kind, $body, $places);
                    $posting->authorizeBackdate($body['effectiveAt'], $places);
                    $error = null;
                } catch (ApiError $denied) {
                    $error = match ($denied->error) {
                        'NOT_FOUND', 'APPROVAL_REQUIRED' => 'FORBIDDEN',
                        default => $denied->error,
                    };
                }

                return $finish($store, $error);
            });
        }

        return $this->transaction(function () use ($job, $finish): bool {
            $handler = self::m4Handlers()[$job->topic] ?? null;
            $error = $handler === null ? null : $handler::currentError($this->store, $job, $this->clock());
            if ($job->report_id !== null && $this->authorizedReport($job) === null) {
                $error = 'FORBIDDEN';
            }

            return $finish($this->store, $error);
        });
    }

    private function authorizedReport(stdClass $job): ?Reports
    {
        $account = $this->store->table('account')->where('id', $job->actor_id)->sharedLock()->first(['id', 'enabled']);
        $this->store->table('report')->where('id', $job->report_id)->lockForUpdate()->first();
        if (! ($account->enabled ?? false)) {
            return null;
        }
        $reports = new Reports($this->store, Access::principal($this->store, $job->actor_id));
        try {
            $reports->visible($job->report_id);
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return null;
        }

        return $reports;
    }

    private function report(stdClass $job): bool
    {
        $artifact = $this->prepare($job, fn () => $this->reportSnapshot($job));
        if (! $this->renew((string) $job->id, $job->lease_token) || ! $this->beforePublish($this->store)) {
            return false;
        }

        return $this->publishReport($job, $artifact);
    }

    /** @return array<array-key, mixed>|null */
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

    /** @param array<array-key, mixed>|null $artifact */
    private function publishReport(stdClass $job, ?array $artifact): bool
    {
        return $this->transaction(function () use ($job, $artifact): bool {
            $reports = $this->authorizedReport($job);
            if ($reports !== null && $artifact !== null) {
                $this->store->guard('blob', $artifact['digest']);
            }
            $now = $this->clock();
            if (! self::fence($this->store, $job, $now)) {
                return false;
            }
            if ($reports === null || $artifact === null) {
                self::finish($this->store, $job, $now, 'FORBIDDEN');
            } else {
                Media::durable($artifact['bytes'], $artifact['digest']);
                $now = $this->clock();
                if (! self::fence($this->store, $job, $now)) {
                    return false;
                }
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

            return [$blob, $bytes, hash('sha256', $bytes)];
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
            Media::durable($bytes, $digest);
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

    /** @return array{Access,stdClass,array<array-key, mixed>} */
    private function currentPrint(Store $store, stdClass $job): array
    {
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $row = $store->table('record_pdf')->where([
            'id' => $payload['printJobId'], 'outbox_id' => $job->id, 'owner_id' => $job->actor_id,
        ])->first();
        ApiError::require($row !== null, 'STALE_VERSION');
        $access = null;
        try {
            $access = Access::fromSession($store, $this->context($store), $payload['sessionDigest'], true, checkedAt: $this->clock());
        } catch (ApiError $error) {
            if ($error->error !== 'UNAUTHENTICATED') {
                throw $error;
            }
        }
        [$kind, $id] = PrintJobs::source($row);
        PrintJobs::lock($store, $kind, $id);
        if ($access === null && $kind === 'event') {
            $store->guard('event', $id);
        }
        PrintJobs::requireBasis($store, $row);
        ApiError::require($access !== null, 'UNAUTHENTICATED');
        ApiError::require($access->actor === $job->actor_id, 'FORBIDDEN');
        $access->lockTopology();
        try {
            $document = (new PrintJobs($store, $access, $this->clock()))->current($row, guard: true);
        } catch (ApiError $error) {
            if ($error->error === 'NOT_FOUND') {
                throw new ApiError('FORBIDDEN');
            }
            throw $error;
        }

        return [$access, $row, $document];
    }

    private function printRecord(stdClass $job): bool
    {
        $store = new Store('draft_worker');
        $bytes = $this->prepare($job, function () use ($store, $job): string {
            $document = $store->db->transaction(fn () => $this->currentPrint($store, $job)[2]);

            return PdfRenderer::render($document);
        });
        if (! $this->renew((string) $job->id, $job->lease_token) || ! $this->beforePublish($store)) {
            return false;
        }

        return $store->db->transaction(function () use ($job, $store, $bytes): bool {
            [$access, $row] = $this->currentPrint($store, $job);
            $digest = hash('sha256', $bytes);
            $store->guard('blob', $digest);
            $now = $this->clock();
            $access->assertSessionAt($now);
            if (! self::fence($store, $job, $now)) {
                return false;
            }
            Media::durable($bytes, $digest);
            $now = $this->clock();
            $access->assertSessionAt($now);
            if (! self::fence($store, $job, $now)) {
                return false;
            }
            (new Media($store))->record($digest, $bytes, 'application/pdf', $now);
            $store->table('record_pdf')->where('id', $row->id)->update(['artifact_digest' => $digest]);
            self::finish($store, $job, $now, null, ['printJobId' => $row->id]);

            return true;
        });
    }

    /** @return array{Access, stdClass, array{actor_id: string, command: string, request_key: string}} */
    private function currentDraft(Store $store, stdClass $job): array
    {
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $id = $payload['draftId'];
        $receipt = ['actor_id' => $job->actor_id, 'command' => 'draft_post', 'request_key' => $payload['requestKey']];
        // Lock accounts and the captured session before the receipt and draft.
        // Evaluate source freshness before returning any authorization error.
        $access = null;
        try {
            $access = Access::fromSession($store, $this->context($store), $payload['sessionDigest'], true, checkedAt: $this->clock());
        } catch (ApiError $error) {
            if ($error->error !== 'UNAUTHENTICATED') {
                throw $error;
            }
        }
        $store->guard('receipt', Wire::canonical(array_values($receipt)));
        $store->guard('draft', $id);
        $draft = $store->table('draft')->where('id', $id)->lockForUpdate()->first();
        ApiError::require($draft !== null && ! $draft->removed && $draft->event_id === null
            && $draft->version === $payload['expectedVersion'], 'STALE_VERSION');
        // D-057: a lost captured session is UNAUTHENTICATED; lost grants or scope are FORBIDDEN.
        ApiError::require($access !== null, 'UNAUTHENTICATED');
        ApiError::require($access->actor === $job->actor_id && $draft->owner_id === $access->actor, 'FORBIDDEN');

        return [$access, $draft, $receipt];
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @return array{WriteScope, list<string>, array<string, stdClass>}
     */
    private function draftScope(Store $store, Access $access, stdClass $draft, array $body): array
    {
        $access->lockTopology();
        $scope = new WriteScope($store, $access);
        $scope->discover(Drafts::command($draft->kind), $body, []);
        $scope->resources[] = ['type' => 'draft', 'id' => $draft->id, 'ownerId' => $access->actor];
        $places = array_keys($scope->places);
        sort($places, SORT_STRING);
        $locks = $access->lockPlaces($places);
        $scope->guardMasters();
        $scope->recheckMasters();
        $access->clearItemVisibility();
        WriteScope::visibleStored($store, $access, $scope->targets());

        return [$scope, $places, $locks];
    }

    private function draft(stdClass $job): bool
    {
        $store = new Store('draft_worker');
        if (! $this->beforePublish($store)) {
            return false;
        }

        return $store->db->transaction(function () use ($store, $job): bool {
            [$access, $draft, $receipt] = $this->currentDraft($store, $job);
            $id = $draft->id;
            $input = ['expectedVersion' => $draft->version];
            $drafts = new Drafts($store, $access);
            [$scope, $places, $locks] = $this->draftScope($store, $access, $draft, Drafts::input($draft));
            $now = $this->clock();
            $access->assertSessionAt($now);
            // Posting obtains upload and digest guards too. This transaction is
            // rolled back in full if the leased token has stopped owning the job.
            $result = $drafts->change('POST /drafts/{id}/confirm', $id, $input, $draft, $locks, $places, $now);
            $fresh = $this->clock();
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

    /** @return array<array-key, mixed> */
    public static function job(Store $store, Access $access, string $id): array
    {
        $row = $store->table('outbox')->where('id', $id)->where('actor_id', $access->actor)
            ->whereNotIn('topic', array_keys(self::m4Handlers()))->first();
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
