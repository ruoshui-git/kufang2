<?php

namespace App\Domain\Exports;

use App\Domain\Access\Access;
use App\Domain\Jobs\Worker;
use App\Domain\Notifications\Notifications;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Database\LostConnectionException;
use PDOException;
use stdClass;
use Throwable;

final class ExportWork
{
    public static function run(Worker $worker, stdClass $job): bool
    {
        $store = new Store;
        $files = null;
        $deadline = new ExportDeadline;
        try {
            if (! self::progress($worker, $store, $job, 10, $deadline)) {
                return false;
            }
            $files = new ExportFiles($job->effect_key, $deadline);
            $rendered = $worker->prepare($job, static function () use ($worker, $store, $job, $files, $deadline): ?array {
                [$input, $result, $dependencies, $snapshot] = $worker->transaction(
                    static fn (): array => ExportReadMemory::during($store,
                        static fn (): array => self::snapshot($store, $job, $worker->clock(), $deadline)),
                    read: true);
                if (! self::progress($worker, $store, $job, 50, $deadline)) {
                    return null;
                }
                $rendered = ExportRenderer::render($files, new ExportTable($result, $input['format']), $input, $dependencies['attachments']);
                $totals = $result['totals'];
                unset($result);
                if (! self::progress($worker, $store, $job, 90, $deadline)) {
                    return null;
                }

                return $rendered + ['dependencies' => $dependencies, 'snapshot' => $snapshot, 'totals' => $totals];
            });
            if ($rendered === null || ! $worker->renew((string) $job->id, $job->lease_token)
                || ! $worker->beforePublish($store)) {
                return false;
            }

            return $worker->transaction(static function () use ($worker, $store, $job, $files, $rendered, $deadline): bool {
                $deadline->constrain($store);
                $store->db->statement("SET LOCAL lock_timeout = '5s'");
                [$row, , $expiresAt] = self::current($store, $job, $worker->clock(), guard: true, included: $rendered['dependencies']);
                $files->remaining();
                $now = $worker->clock();
                ApiError::require($expiresAt > $now, 'UNAUTHENTICATED');
                if (! Worker::fence($store, $job, $now)) {
                    return false;
                }
                $primary = $rendered['primary'];
                $summary = $rendered['summary'];
                $files->durable($primary);
                if ($summary !== null && $summary['digest'] !== $primary['digest']) {
                    $files->durable($summary);
                }
                $files->remaining();
                $now = $worker->clock();
                ApiError::require($expiresAt > $now, 'UNAUTHENTICATED');
                if (! Worker::fence($store, $job, $now)) {
                    return false;
                }
                ExportFiles::removeUnpublished($row->id, $summary === null ? [$primary['digest']] : [$primary['digest'], $summary['digest']]);
                ExportDependencies::pin($store, $row->id, $rendered['dependencies']['attachments']);
                $store->table('m4_export_job')->where('id', $row->id)->update([
                    'progress' => 100, 'progress_attempt' => $job->tries, 'snapshot' => $rendered['snapshot'],
                    'published_dependencies' => Wire::canonical($rendered['dependencies']),
                    'manifest' => Wire::canonical($rendered['manifest']), 'totals' => Wire::canonical($rendered['totals']),
                    'primary_size' => $primary['bytes'], 'summary_digest' => $summary['digest'] ?? null, 'summary_size' => $summary['bytes'] ?? null,
                ]);
                Worker::finish($store, $job, $now, null, ['exportId' => $row->id]);

                return true;
            });
        } catch (ApiError|PDOException|LostConnectionException $failure) {
            if (! $failure instanceof ApiError && $deadline->wasExceeded($failure)) {
                // A PostgreSQL transaction timeout closes the connection. The
                // worker still needs a fresh one to record the fenced outcome.
                if ((string) $failure->getCode() !== '57014') {
                    $store->db->disconnect();
                }
                throw new ApiError('LIMIT');
            }

            throw $failure;
        } catch (Throwable $failure) {
            report($failure);
            throw new ApiError('INTERNAL');
        } finally {
            $files?->cleanup();
        }
    }

    private static function progress(Worker $worker, Store $store, stdClass $job, int $progress, ExportDeadline $deadline): bool
    {
        return $worker->transaction(static function () use ($worker, $store, $job, $progress, $deadline): bool {
            $deadline->constrain($store);
            if (! Worker::fence($store, $job, $worker->clock())) {
                return false;
            }
            $store->table('m4_export_job')->where('outbox_id', $job->id)->update([
                'progress' => $progress, 'progress_attempt' => $job->tries,
            ]);

            return true;
        });
    }

    /** @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>, string} */
    private static function snapshot(Store $store, stdClass $job, string $now, ExportDeadline $deadline): array
    {
        $deadline->constrain($store);
        [$row, $access] = self::current($store, $job, $now);
        $input = ExportJobs::decode($row->request);
        $scope = ExportJobs::decode($row->scope);
        $result = ExportQuery::result($store, $access, $input, $scope, $now, all: true);
        $deps = ExportDependencies::collect($store, $access, $result, $scope, $input['archive']['includeAttachments'] ?? false);
        $deadline->remaining();
        $snapshot = $store->db->scalar('SELECT pg_current_snapshot()::text');

        return [$input, $result, $deps, $snapshot];
    }

    /** @param array<string, mixed>|null $included
     * @return array{stdClass, Access, string}
     */
    private static function current(Store $store, stdClass $job, string $now, bool $guard = false, ?array $included = null): array
    {
        $payload = ExportJobs::decode($job->payload);
        ApiError::require(($payload['exportId'] ?? null) === $job->effect_key && isset($payload['sessionDigest']), 'STALE_VERSION');
        $row = $store->table('m4_export_job')->where([
            'id' => $payload['exportId'], 'outbox_id' => $job->id, 'owner_id' => $job->actor_id,
        ])->first();
        ApiError::require($row !== null && $row->manifest === null, 'STALE_VERSION');
        $account = $store->table('account')->where('id', $row->owner_id);
        $session = $store->table('auth_session')->where('token_digest', $payload['sessionDigest']);
        if ($guard) {
            $account->sharedLock();
            $session->sharedLock();
        }
        $enabled = $account->first(['id', 'enabled'])->enabled ?? false;
        $captured = $session->first(['account_id', 'expires_at']);
        $expiresAt = $captured === null ? '' : Wire::instant($captured->expires_at);
        $access = Access::principal($store, $row->owner_id);
        $dependencies = [ExportJobs::decode($row->admission)];
        if ($included !== null) {
            $dependencies[] = $included;
        }
        if ($guard) {
            $access->lockTopology();
            ExportDependencies::guard($store, $dependencies, custody: true);
        }
        ExportDependencies::requireSources($store, $dependencies);
        ApiError::require($enabled && $captured?->account_id === $row->owner_id && $expiresAt > $now, 'UNAUTHENTICATED');
        try {
            $input = ExportJobs::decode($row->request);
            ExportDependencies::check($store, $access, ExportJobs::decode($row->scope), $input['view'], $dependencies,
                checkBytes: $included !== null);
            if (! $guard) {
                ExportQuery::authorize($store, $access, $input);
            }
        } catch (ApiError $error) {
            throw $error->error === 'NOT_FOUND' ? new ApiError('FORBIDDEN') : $error;
        }

        return [$row, $access, $expiresAt];
    }

    public static function currentError(Store $store, stdClass $job, string $now): ?string
    {
        try {
            self::current($store, $job, $now, guard: true);
        } catch (ApiError $error) {
            return $error->error === 'RETRYABLE' ? null : $error->error;
        }

        return null;
    }

    public static function notify(Store $store, stdClass $job, string $now, ?string $error): void
    {
        $id = $job->effect_key;
        if ($error !== null) {
            ExportFiles::removeUnpublished($id);
            $admission = $store->table('m4_export_job')->where('id', $id)->value('admission');
            if ($admission !== null && ExportJobs::decode($admission)['attachments'] !== []) {
                ExportDependencies::unpin($store, $id);
            }
        }
        if (class_exists(Notifications::class)) {
            Notifications::exportResult($store, $id, $job->actor_id, $now);
        }
    }

    /** @return array{status: string, href: string} */
    public static function notification(Store $store, Access $access, string $id, bool $guard = false): array
    {
        $row = (new ExportJobs($store, $access))->visible($id, $guard);
        $status = ExportJobs::present($row)['status'];
        ApiError::require(in_array($status, ['ready', 'failed'], true), 'NOT_FOUND');

        return ['status' => $status, 'href' => '/exports/'.$id];
    }
}
