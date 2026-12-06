<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use DateInterval;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\IgnoredErrors;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * A bounded backing store for the workbook's text and numeric cells. PhpSpreadsheet
 * owns cell lifetimes and only uses this cache during one private render.
 */
final class ExportCellCache implements CacheInterface
{
    /** @var resource */
    private $file;

    /** @var array<string, int> */
    private array $offsets = [];

    private int $used = 0;

    public function __construct(string $path)
    {
        $this->file = ExportFiles::open($path, 'x+b');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! isset($this->offsets[$key])) {
            return $default;
        }
        $this->seek($this->offsets[$key]);
        $length = $this->readLength();
        $value = $length > 0 ? fread($this->file, $length) : false;
        if ($value === false || strlen($value) !== $length) {
            throw new RuntimeException('Cannot read private workbook cell');
        }

        return unserialize($value, ['allowed_classes' => [Cell::class, IgnoredErrors::class]]);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $serialized = serialize($value);
        $length = strlen($serialized);
        $size = $length + 4;
        $previous = $this->offsets[$key] ?? null;
        $offset = $this->used;
        if ($previous !== null) {
            $this->seek($previous);
            if ($length <= $this->readLength()) {
                $offset = $previous;
            }
        }
        ApiError::require($offset + $size <= ExportFiles::ZIP_BYTES, 'LIMIT');
        $this->seek($offset);
        if (fwrite($this->file, pack('N', $length).$serialized) !== $size) {
            throw new RuntimeException('Cannot cache private workbook cell');
        }
        $this->offsets[$key] = $offset;
        $this->used = max($this->used, $offset + $size);

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->offsets[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->offsets = [];
        $this->used = 0;

        return ftruncate($this->file, 0);
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->get($key, $default);
        }
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->offsets[$key]);
    }

    private function readLength(): int
    {
        $header = fread($this->file, 4);
        if ($header === false || strlen($header) !== 4) {
            throw new RuntimeException('Cannot read private workbook cache header');
        }

        return (int) unpack('Nsize', $header)['size'];
    }

    private function seek(int $offset): void
    {
        if (fseek($this->file, $offset) !== 0) {
            throw new RuntimeException('Cannot seek private workbook cache');
        }
    }
}
