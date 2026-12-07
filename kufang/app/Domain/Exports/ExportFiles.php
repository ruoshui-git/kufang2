<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

final class ExportFiles
{
    public const TABLE_BYTES = 32 * 1024 * 1024;

    public const PDF_BYTES = 16 * 1024 * 1024;

    public const ZIP_BYTES = 128 * 1024 * 1024;

    private const ROOT = '/var/lib/kufang/private/.exports';

    private const STAGING = self::ROOT.'/staging';

    private readonly string $stage;

    /** @var resource */
    private $lock;

    private readonly ExportDeadline $deadline;

    public function __construct(private readonly string $id, ?ExportDeadline $deadline = null, ?string $generation = null, bool $resume = false)
    {
        $this->deadline = $deadline ?? new ExportDeadline;
        Wire::normalize($id, 'uuid');
        $this->stage = self::stage($id, $generation ?? (string) Str::uuid());
        if (! $resume) {
            self::directory(self::ROOT);
            self::directory(self::STAGING);
            $this->removeAbandonedStages();
            self::directory($this->stage);
        }
        $lock = null;
        try {
            $lock = self::open($this->path('lock'), $resume ? 'rb' : 'x+b');
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock export workspace');
            }
            $this->lock = $lock;
        } catch (Throwable $failure) {
            if ($lock !== null) {
                fclose($lock);
            }
            if (! $resume) {
                self::removeStage($this->stage);
            }
            throw $failure;
        }
    }

    private static function stage(string $id, string $generation): string
    {
        return self::STAGING.'/'.Wire::normalize($id, 'uuid').'.'.Wire::normalize($generation, 'uuid');
    }

    public static function discard(string $id, string $generation, ExportDeadline $deadline, bool $published): null
    {
        $id = Wire::normalize($id, 'uuid');
        $generation = Wire::normalize($generation, 'uuid');
        if (! $published) {
            self::removeUnreferencedGeneration($id, $generation, $deadline);
        }
        if (is_dir(self::stage($id, $generation))) {
            (new self($id, $deadline, $generation, resume: true))->cleanup();
        }

        return null;
    }

    private static function removeUnreferencedGeneration(string $id, string $generation, ExportDeadline $deadline): void
    {
        $directory = self::ROOT.'/'.$id.'/'.$generation;
        if (! is_dir($directory)) {
            return;
        }

        // Wait for any in-flight publish commit before deciding what is referenced.
        $store = new Store;
        $committed = $store->db->transaction(static function () use ($store, $id, $deadline): ?string {
            $deadline->constrain($store);
            $store->db->statement('SET LOCAL ROLE kufang_worker');

            return $store->table('m4_export_job')->where('id', $id)->lockForUpdate()->value('storage_generation');
        });
        if ($committed !== $generation) {
            self::removeStage($directory);
            @rmdir(dirname($directory));
        }
    }

    public function path(string $name): string
    {
        return $this->stage.'/'.$name;
    }

    public function remaining(): float
    {
        return $this->deadline->remaining();
    }

    public function run(Process $process, ?callable $output = null): void
    {
        $process->setTimeout($this->remaining());
        try {
            $status = $process->run($output);
        } catch (ProcessTimedOutException) {
            throw new ApiError('LIMIT');
        } catch (ProcessSignaledException) {
            // Linux SIGXFSZ from the private file ceiling.
            throw new ApiError($process->getTermSignal() === 25 ? 'LIMIT' : 'INTERNAL');
        } finally {
            $process->stop(0);
        }
        ApiError::require($status !== 42, 'LIMIT');
        ApiError::require($status !== 43, 'FILE_REQUIRED');
        ApiError::require($status === 0, 'INTERNAL');
        $this->remaining();
    }

    public static function mime(string $extension): string
    {
        return match ($extension) {
            'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            default => throw new ApiError('INTERNAL'),
        };
    }

    /** @return array{path: string, digest: string, bytes: int} */
    public function artifact(string $name, int $limit): array
    {
        $path = $this->path($name);
        clearstatcache(true, $path);
        $size = filesize($path);
        ApiError::require($size !== false && $size > 0, 'INTERNAL');
        ApiError::require($size <= $limit, 'LIMIT');
        $input = self::open($path, 'rb');
        $hash = hash_init('sha256');
        try {
            $left = $size;
            while ($left > 0) {
                $this->remaining();
                $read = min($left, 1024 * 1024);
                ApiError::require(hash_update_stream($hash, $input, $read) === $read, 'INTERNAL');
                $left -= $read;
            }
        } finally {
            fclose($input);
        }
        $digest = hash_final($hash);

        return ['path' => $path, 'digest' => $digest, 'bytes' => $size];
    }

    public static function check(string $path, string $digest, int $bytes): void
    {
        clearstatcache(true, $path);
        ApiError::require(is_file($path) && filesize($path) === $bytes, 'FILE_REQUIRED');
        $check = hash_file('sha256', $path);
        ApiError::require($check !== false && hash_equals($digest, $check), 'FILE_REQUIRED');
    }

    public static function publishedPath(string $id, string $digest, ?string $generation = null): string
    {
        return self::ROOT.'/'.$id.($generation === null ? '' : '/'.$generation).'/'.$digest;
    }

    /** @param array{path: string, digest:string, bytes:int} $primary
     * @param  array{path: string, digest:string, bytes:int}|null  $summary
     */
    public function durable(array $primary, ?array $summary, ?callable $gate = null): void
    {
        $artifacts = [$primary];
        if ($summary !== null && $summary['digest'] !== $primary['digest']) {
            $artifacts[] = $summary;
        }
        foreach ($artifacts as $artifact) {
            if ($gate !== null) {
                $gate('P3B_EXPORT_GATE_REHASH');
            }
            clearstatcache(true, $artifact['path']);
            error_clear_last();
            $bytes = @filesize($artifact['path']);
            self::storageResult($bytes !== false);
            ApiError::require($bytes === $artifact['bytes'], 'INTERNAL');
            error_clear_last();
            $digest = @hash_file('sha256', $artifact['path']);
            self::storageResult($digest !== false);
            ApiError::require($digest === $artifact['digest'], 'INTERNAL');
            if ($gate !== null) {
                $gate('P3B_EXPORT_GATE_FSYNC');
            }
            self::sync($artifact['path']);
        }
        $directory = dirname(self::publishedPath($this->id, $primary['digest'], explode('.', basename($this->stage), 2)[1]));
        self::directory(dirname($directory));
        self::directory($directory);
        foreach ($artifacts as $artifact) {
            // Only this attempt can ever use this new directory.
            self::storageResult(@rename($artifact['path'], $directory.'/'.$artifact['digest']));
        }
        self::sync($directory);
        self::sync(dirname($directory));
        self::sync(self::ROOT);
    }

    /** @param resource $handle */
    public static function write($handle, string $bytes): void
    {
        error_clear_last();
        self::storageResult(@fwrite($handle, $bytes) === strlen($bytes));
    }

    public static function storageResult(bool $success): void
    {
        if ($success) {
            return;
        }
        self::storageFailure();
    }

    private static function storageFailure(): never
    {
        $error = error_get_last()['message'] ?? '';
        ApiError::require(@disk_free_space(dirname(self::ROOT)) !== 0.0, 'LIMIT');
        foreach (['No space left on device', 'Disk quota exceeded', 'File too large', 'errno=28', 'errno=122', 'errno=27'] as $capacity) {
            if (str_contains($error, $capacity)) {
                throw new ApiError('LIMIT');
            }
        }

        throw new ApiError('RETRYABLE');
    }

    public function cleanup(): void
    {
        self::removeStage($this->stage);
        fclose($this->lock);
    }

    /**
     * Remove files from a process that died before taking its publish fence.
     * The workspace lock prevents removing files from a live generator.
     */
    private function removeAbandonedStages(): void
    {
        $cutoff = time() - 900;
        foreach (new \FilesystemIterator(self::STAGING) as $entry) {
            $this->remaining();
            if (! $entry->isDir() || $entry->getMTime() > $cutoff) {
                continue;
            }
            $directory = $entry->getPathname();
            $handle = @fopen($directory.'/lock', 'rb');
            if ($handle !== false) {
                try {
                    if (flock($handle, LOCK_EX | LOCK_NB)) {
                        $parts = explode('.', $entry->getFilename(), 2);
                        if (count($parts) === 2 && Str::isUuid($parts[0]) && Str::isUuid($parts[1])) {
                            self::removeUnreferencedGeneration($parts[0], $parts[1], $this->deadline);
                        }
                        self::removeStage($directory);
                    }
                } finally {
                    fclose($handle);
                }
            }
        }
    }

    private static function removeStage(string $path): void
    {
        foreach (new \FilesystemIterator($path) as $entry) {
            unlink($entry->getPathname());
        }
        rmdir($path);
    }

    private static function directory(string $path): void
    {
        error_clear_last();
        self::storageResult(is_dir($path) || @mkdir($path, 0700) || is_dir($path));
    }

    /** @return resource */
    public static function open(string $path, string $mode)
    {
        error_clear_last();
        $handle = @fopen($path, $mode);
        if ($handle !== false) {
            return $handle;
        }

        self::storageFailure();
    }

    private static function sync(string $path): void
    {
        $handle = self::open($path, 'rb');
        try {
            error_clear_last();
            self::storageResult(@fsync($handle));
        } finally {
            fclose($handle);
        }
    }
}
