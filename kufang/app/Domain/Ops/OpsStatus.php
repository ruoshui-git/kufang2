<?php

namespace App\Domain\Ops;

use App\Domain\Shared\BoundedProcess;
use App\Domain\Shared\Store;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\LostConnectionException;
use PDOException;

final class OpsStatus
{
    private const MEDIA_ROOT = '/var/lib/kufang/private';

    private const BACKUP_HEALTHY = ['verified', 'healthy', 'ok'];

    private const BACKUP_DATES = [
        'lastFullAt', 'lastDifferentialAt', 'lastSuccessfulBackupAt', 'walVerifiedAt', 'mediaVerifiedAt',
        'combinedAt', 'oldestRecoverableAt', 'lastDrillAt',
    ];

    /** @return array{database: array{reachable: bool, schema: string}, storage: array{ready: bool}, ready: bool} */
    public static function readiness(?bool $webStorageReady = null): array
    {
        $database = ['reachable' => false, 'schema' => 'unknown'];
        try {
            $store = new Store('ops');
            $database['reachable'] = (int) $store->db->scalar('SELECT 1') === 1;
            $database['schema'] = $store->db->transaction(static function () use ($store): string {
                $store->db->statement("SET LOCAL statement_timeout = '900ms'");
                $store->db->statement("SET LOCAL transaction_timeout = '1s'");
                $expected = array_map(
                    static fn (string $file): string => basename($file, '.php'),
                    glob(database_path('migrations/*.php')) ?: [],
                );
                $installed = $store->table('public.migrations')->pluck('migration')->all();
                sort($expected, SORT_STRING);
                sort($installed, SORT_STRING);
                if ($expected === [] || $installed !== $expected) {
                    return 'mismatch';
                }
                $usable = $store->db->scalar(<<<'SQL'
                    SELECT pg_has_role('kufang_runtime', 'kufang_app', 'SET')
                       AND has_table_privilege('kufang_app', 'kufang.account', 'SELECT')
                       AND has_column_privilege('kufang_app', 'kufang.push_device', 'enrollment_digest', 'SELECT')
                       AND has_column_privilege('kufang_app', 'kufang.push_device', 'enrollment_digest', 'UPDATE')
                       AND has_column_privilege('kufang_app', 'kufang.display_preference', 'default_date_range', 'UPDATE')
                    SQL);
                if ($store->db->getConfig('username') === 'kufang_runtime') {
                    $store->db->statement('SET LOCAL ROLE kufang_app');
                    $store->db->select('SELECT id, enabled FROM kufang.account LIMIT 0');
                }

                return $usable ? 'current' : 'mismatch';
            });
        } catch (PDOException|LostConnectionException) {
            // Status has a fixed shape even when PostgreSQL cannot answer.
        }

        $marker = config('ops.restore_marker_file');
        $restoring = is_string($marker) && $marker !== ''
            && (! is_readable(dirname($marker)) || file_exists($marker) || is_link($marker));
        $storage = $webStorageReady ?? self::storage();

        return [
            'database' => $database,
            'storage' => ['ready' => $storage],
            'ready' => $database['reachable'] && $database['schema'] === 'current' && $storage
                && ! $restoring && ! app()->isDownForMaintenance(),
        ];
    }

    private static function storage(): bool
    {
        try {
            $probe = BoundedProcess::run([PHP_BINDIR.'/php', __DIR__.'/ready_storage.php', self::MEDIA_ROOT], hrtime(true) + 500_000_000, 0);

            return $probe !== null && $probe['status'] === 0;
        } catch (\RuntimeException) {
            return false;
        }
    }

    public static function accepts(?string $token): bool
    {
        $expected = self::file('token_file', 256);
        if ($expected === null || $token === null) {
            return false;
        }
        $expected = rtrim($expected, "\r\n");

        return preg_match('/\A[!-~]{32,255}\z/', $expected) === 1 && hash_equals($expected, $token);
    }

    /** @return array<string, mixed> */
    public static function snapshot(?bool $webStorageReady = null): array
    {
        $status = self::readiness($webStorageReady);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $database = $status['database'] + ['maxXidAge' => null, 'freezeMaxAge' => null];
        $scheduler = ['lastSuccessAt' => null, 'ageSeconds' => null];
        $queue = array_fill_keys(['ready', 'leased', 'failed', 'expiredLeases', 'oldestEligibleAgeSeconds'], null);
        if ($database['reachable']) {
            try {
                [$db, $tick, $jobs] = self::aggregates();
                $database['maxXidAge'] = (int) $db->max_xid_age;
                $database['freezeMaxAge'] = (int) $db->freeze_max_age;
                $scheduler['lastSuccessAt'] = self::instant($tick === null ? null : (new DateTimeImmutable($tick))->format(DATE_ATOM), $now);
                $scheduler['ageSeconds'] = self::age($scheduler['lastSuccessAt'], $now);
                $queue = [
                    'ready' => (int) $jobs->ready, 'leased' => (int) $jobs->leased, 'failed' => (int) $jobs->failed,
                    'expiredLeases' => (int) $jobs->expired_leases,
                    'oldestEligibleAgeSeconds' => (int) ($jobs->oldest_eligible_age ?? 0),
                ];
            } catch (PDOException|LostConnectionException) {
                // Leave unavailable collectors explicitly unknown.
            }
        }

        $backup = self::backup($now);
        $disk = [
            self::disk('db', config('ops.db_disk_path')),
            self::disk('media', self::MEDIA_ROOT),
            self::disk('repository', config('ops.repository_disk_path')),
        ];
        $release = config('ops.release');

        return [
            'checkedAt' => $now->format(DATE_ATOM),
            'release' => is_string($release) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,79}\z/', $release) ? $release : null,
            'live' => true,
            'ready' => $status['ready'],
            'database' => $database,
            'storage' => $status['storage'],
            'scheduler' => $scheduler,
            'queue' => $queue,
            'backup' => $backup,
            'disk' => $disk,
            'alerts' => self::alerts($status['ready'], $database, $scheduler, $queue, $backup, $disk, $now),
        ];
    }

    /** @return array{\stdClass, ?string, \stdClass} */
    private static function aggregates(): array
    {
        $store = new Store('ops');

        return $store->db->transaction(static function () use ($store): array {
            $store->db->statement("SET LOCAL statement_timeout = '900ms'");
            $store->db->statement("SET LOCAL transaction_timeout = '1s'");
            $db = $store->db->selectOne(<<<'SQL'
                SELECT greatest(age(datfrozenxid), coalesce((
                    SELECT max(age(relfrozenxid)) FROM pg_class WHERE relfrozenxid <> '0'::xid
                ), 0)) AS max_xid_age,
                    current_setting('autovacuum_freeze_max_age')::integer AS freeze_max_age
                FROM pg_database WHERE datname = current_database()
                SQL);
            $tick = $store->table('kufang.scheduler_heartbeat')->value('succeeded_at');
            $jobs = $store->table('kufang.ops_queue')->first();

            return [$db, $tick, $jobs];
        });
    }

    private static function file(string $setting, int $limit): ?string
    {
        $path = config('ops.'.$setting);
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path, length: $limit + 1);

        return is_string($contents) && strlen($contents) <= $limit ? $contents : null;
    }

    /** @return array<string, ?string> */
    private static function backup(DateTimeImmutable $now): array
    {
        $raw = self::file('backup_status_file', 8192);
        $parsed = $raw === null ? null : json_decode($raw, true);
        $result = [];
        foreach (self::BACKUP_DATES as $key) {
            $result[$key] = self::instant($parsed[$key] ?? null, $now);
        }
        $state = $parsed['state'] ?? null;
        $result['state'] = in_array($state, [...self::BACKUP_HEALTHY, 'stale', 'failed', 'gap', 'partial'], true) ? $state : 'unknown';

        return $result;
    }

    private static function instant(mixed $value, DateTimeImmutable $now): ?string
    {
        if (! is_string($value) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value)) {
            return null;
        }
        try {
            $instant = new DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            return null;
        }
        if (DateTimeImmutable::getLastErrors() !== false || $instant > $now) {
            return null;
        }

        return $instant->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
    }

    private static function age(?string $instant, DateTimeImmutable $now): ?int
    {
        return $instant === null ? null : $now->getTimestamp() - (new DateTimeImmutable($instant))->getTimestamp();
    }

    /** @return array{name: string, freeBytes: ?int, capacityBytes: ?int} */
    private static function disk(string $name, mixed $path): array
    {
        $exists = is_string($path) && is_dir($path);
        $free = $exists ? @disk_free_space($path) : false;
        $capacity = $exists ? @disk_total_space($path) : false;

        return ['name' => $name, 'freeBytes' => $free === false ? null : (int) $free,
            'capacityBytes' => $capacity === false ? null : (int) $capacity];
    }

    /**
     * @param  array<string, mixed>  $database
     * @param  array<string, mixed>  $scheduler
     * @param  array<string, mixed>  $queue
     * @param  array<string, ?string>  $backup
     * @param  list<array{name: string, freeBytes: ?int, capacityBytes: ?int}>  $disk
     * @return list<string>
     */
    private static function alerts(bool $ready, array $database, array $scheduler, array $queue, array $backup, array $disk, DateTimeImmutable $now): array
    {
        $alerts = [];
        if (! $ready) {
            $alerts[] = 'NOT_READY';
        }
        if (($scheduler['ageSeconds'] ?? PHP_INT_MAX) > 180) {
            $alerts[] = 'SCHEDULER_STALE';
        }
        if (($queue['oldestEligibleAgeSeconds'] ?? PHP_INT_MAX) > 120) {
            $alerts[] = 'QUEUE_LAG_OR_UNKNOWN';
        }
        if (($queue['failed'] ?? 0) > 0) {
            $alerts[] = 'QUEUE_FAILURES_PRESENT';
        }
        if (! in_array($backup['state'], self::BACKUP_HEALTHY, true)) {
            $alerts[] = 'BACKUP_UNHEALTHY';
        }
        foreach ([
            'WAL_STALE' => ['walVerifiedAt', 900], 'MEDIA_STALE' => ['mediaVerifiedAt', 900],
            'COMBINED_STALE' => ['combinedAt', 900], 'FULL_BACKUP_STALE' => ['lastFullAt', 8 * 86400],
            'BACKUP_STALE' => ['lastSuccessfulBackupAt', 26 * 3600], 'DRILL_STALE' => ['lastDrillAt', 35 * 86400],
        ] as $alert => [$field, $limit]) {
            if ((self::age($backup[$field], $now) ?? PHP_INT_MAX) > $limit) {
                $alerts[] = $alert;
            }
        }
        foreach ($disk as $volume) {
            $name = strtoupper($volume['name']);
            if ($volume['freeBytes'] === null || ! $volume['capacityBytes']) {
                $alerts[] = 'DISK_'.$name.'_UNKNOWN';
            } elseif ($volume['freeBytes'] < 1024 ** 3 || $volume['freeBytes'] < 0.15 * $volume['capacityBytes']) {
                $alerts[] = 'DISK_'.$name.'_LOW';
            }
        }
        $freeze = $database['freezeMaxAge'];
        $age = $database['maxXidAge'];
        if ($age === null || ! $freeze) {
            $alerts[] = 'XID_AGE_UNKNOWN';
        } elseif ($age >= 0.9 * $freeze) {
            $alerts[] = 'XID_AGE_CRITICAL';
        } elseif ($age >= 0.75 * $freeze) {
            $alerts[] = 'XID_AGE_WARNING';
        }

        return $alerts;
    }
}
