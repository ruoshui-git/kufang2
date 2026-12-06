<?php

namespace App\Domain\Exports;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Illuminate\Database\Connection;
use WeakMap;

final class ExportReadMemory
{
    private const PHP_BYTES = 56 * 1024 * 1024;

    /** @var WeakMap<Connection, self>|null */
    private static ?WeakMap $connections = null;

    private bool $active = false;

    /**
     * Leave headroom for PDO, the lease heartbeat and the format process.
     * The query hook also covers progressively collected authorization and
     * attachment dependencies without changing how they are selected.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function during(Store $store, callable $read): mixed
    {
        self::$connections ??= new WeakMap;
        $db = $store->db;
        if (! isset(self::$connections[$db])) {
            $guard = new self;
            self::$connections[$db] = $guard;
            $db->beforeExecuting(static function () use ($guard): void {
                if ($guard->active) {
                    self::check();
                }
            });
        }
        $guard = self::$connections[$db];
        $guard->active = true;
        try {
            $result = $read();
            self::check();

            return $result;
        } finally {
            $guard->active = false;
        }
    }

    private static function check(): void
    {
        ApiError::require(memory_get_usage(true) <= self::PHP_BYTES, 'LIMIT');
    }
}
