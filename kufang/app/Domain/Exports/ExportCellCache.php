<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use DateInterval;
use PDO;
use PDOException;
use PDOStatement;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\IgnoredErrors;
use Psr\SimpleCache\CacheInterface;

/**
 * A bounded backing store for the workbook's text and numeric cells. PhpSpreadsheet
 * owns cell lifetimes and only uses this cache during one private render.
 */
final class ExportCellCache implements CacheInterface
{
    private readonly PDO $db;

    private readonly PDOStatement $read;

    private readonly PDOStatement $write;

    private readonly PDOStatement $remove;

    public function __construct(string $path)
    {
        $this->db = new PDO('sqlite:'.$path);
        $this->db->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF; PRAGMA cache_size = -2048;
            PRAGMA page_size = 4096; PRAGMA max_page_count = 32768;
            CREATE TABLE cells (key TEXT PRIMARY KEY, value BLOB NOT NULL) WITHOUT ROWID');
        $this->read = $this->db->prepare('SELECT value FROM cells WHERE key = ?');
        $this->write = $this->db->prepare('INSERT OR REPLACE INTO cells (key, value) VALUES (?, ?)');
        $this->remove = $this->db->prepare('DELETE FROM cells WHERE key = ?');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->read->execute([$key]);
        $value = $this->read->fetchColumn();
        $this->read->closeCursor();

        return $value === false ? $default : unserialize($value, ['allowed_classes' => [Cell::class, IgnoredErrors::class]]);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        try {
            return $this->write->execute([$key, serialize($value)]);
        } catch (PDOException $failure) {
            if ((int) ($failure->errorInfo[1] ?? 0) === 13) {
                throw new ApiError('LIMIT');
            }

            throw $failure;
        }
    }

    public function delete(string $key): bool
    {
        return $this->remove->execute([$key]);
    }

    public function clear(): bool
    {
        return $this->db->exec('DELETE FROM cells') !== false;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->get($key, $default);
        }
    }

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
        $this->read->execute([$key]);
        $exists = $this->read->fetchColumn() !== false;
        $this->read->closeCursor();

        return $exists;
    }
}
