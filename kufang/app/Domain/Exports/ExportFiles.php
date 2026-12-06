<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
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

    public function __construct(private readonly string $id, ?ExportDeadline $deadline = null)
    {
        $this->deadline = $deadline ?? new ExportDeadline;
        Wire::normalize($id, 'uuid');
        self::directory(self::ROOT);
        self::directory(self::STAGING);
        $this->removeAbandonedStages();
        $this->stage = self::STAGING.'/'.Str::uuid();
        self::directory($this->stage);
        $lock = null;
        try {
            $lock = self::open($this->path('lock'), 'x+b');
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock export workspace');
            }
            $this->lock = $lock;
        } catch (Throwable $failure) {
            if ($lock !== null) {
                fclose($lock);
            }
            self::removeStage($this->stage);
            throw $failure;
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

    public static function publishedPath(string $id, string $digest): string
    {
        return self::ROOT.'/'.$id.'/'.$digest;
    }

    /** @param array{path: string, digest:string, bytes:int} $artifact */
    public function durable(array $artifact): void
    {
        $path = self::publishedPath($this->id, $artifact['digest']);
        self::directory(dirname($path));
        self::sync($artifact['path']);
        // A staged artifact and its destination share the private volume.
        if (! rename($artifact['path'], $path)) {
            throw new RuntimeException('Cannot publish export file');
        }
        self::sync(dirname($path));
        self::sync(self::ROOT);
    }

    /** @param list<string> $retain */
    public static function removeUnpublished(string $id, array $retain = []): void
    {
        Wire::normalize($id, 'uuid');
        $directory = self::ROOT.'/'.$id;
        if (! is_dir($directory)) {
            return;
        }
        foreach (new \FilesystemIterator($directory) as $entry) {
            if (! in_array($entry->getFilename(), $retain, true)) {
                unlink($entry->getPathname());
            }
        }
        if ($retain === []) {
            rmdir($directory);
        }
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
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    self::removeStage($directory);
                }
                fclose($handle);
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
        if (! is_dir($path) && ! @mkdir($path, 0700) && ! is_dir($path)) {
            throw new RuntimeException('Cannot create private export directory');
        }
    }

    /** @return resource */
    public static function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);
        if ($handle === false) {
            throw new RuntimeException('Cannot open private export file');
        }

        return $handle;
    }

    private static function sync(string $path): void
    {
        $handle = self::open($path, 'rb');
        try {
            if (! fsync($handle)) {
                throw new RuntimeException('Cannot sync private export file');
            }
        } finally {
            fclose($handle);
        }
    }
}
