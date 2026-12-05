<?php

namespace App\Domain\Shared;

use App\Domain\Access\Access;

final class PageCursor
{
    /**
     * @template Row
     *
     * @param  array<array-key, mixed>  $filter
     * @param  list<Row>  $rows
     * @param  callable(Row): list<string|int>  $key
     * @return array{rows: list<Row>, nextCursor: ?string}
     */
    public static function page(Access $access, string $resource, array $filter, array $rows, callable $key): array
    {
        $limit = $filter['limit'];
        $cursor = $filter['cursor'];
        unset($filter['limit'], $filter['cursor']);
        $signature = Wire::digest([$resource, (object) $filter]);
        $position = null;
        if ($cursor !== null) {
            $parts = explode('.', $cursor, 3);
            $payload = Wire::decode64($parts[0]);
            $mac = Wire::decode64($parts[1] ?? '');
            ApiError::require(count($parts) === 2 && $payload !== null && $mac !== null
                && hash_equals(self::sign($payload), $mac), 'INVALID_FIELD', '/cursor');
            $value = json_decode($payload);
            ApiError::require(($value->actor ?? null) === $access->actor && ($value->filter ?? null) === $signature
                && ($value->v ?? null) === 1 && is_array($value->key ?? null), 'INVALID_FIELD', '/cursor');
            $position = $value->key;
        }
        usort($rows, static fn ($a, $b): int => self::compare($key($a), $key($b)));
        if ($position !== null) {
            $rows = array_values(array_filter($rows, static fn ($row): bool => self::compare($key($row), $position) > 0));
        }

        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $payload = Wire::canonical(['actor' => $access->actor, 'filter' => $signature, 'key' => $key($rows[$limit - 1]), 'v' => 1]);
            $next = Wire::base64url($payload).'.'.Wire::base64url(self::sign($payload));
        }

        return ['rows' => $rows, 'nextCursor' => $next];
    }

    /** @param list<string|int> $left
     * @param  list<string|int>  $right
     */
    private static function compare(array $left, array $right): int
    {
        foreach ($left as $index => $value) {
            $other = $right[$index];
            $order = is_int($value) && is_int($other) ? $value <=> $other : strcmp((string) $value, (string) $other);
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    private static function sign(string $payload): string
    {
        $key = config('kufang.cursor_key');
        if (! is_string($key) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new \LogicException('Configure the 32-byte cursor key');
        }

        return hash_hmac('sha256', $payload, hex2bin($key), true);
    }
}
