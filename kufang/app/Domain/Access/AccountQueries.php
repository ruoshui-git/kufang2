<?php

namespace App\Domain\Access;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Http\InventoryQueries;
use Illuminate\Http\Request;
use LogicException;
use stdClass;

final class AccountQueries
{
    public const ROUTES = ['/admin/accounts', '/admin/accounts/{id}', '/admin/accounts/{id}/grants'];

    /**
     * @param  array<string, string>  $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        ApiError::require($access->mode('manage_grants') === 'direct', 'FORBIDDEN');

        return match ($command) {
            'GET /admin/accounts' => self::browse($store, $access, $request),
            'GET /admin/accounts/{id}' => self::detail($store, $target['id']),
            'GET /admin/accounts/{id}/grants' => self::grants($store, $access, $target['id']),
            default => throw new LogicException('Unknown account query'),
        };
    }

    /** @return array{rows: list<array{id: string, login: string, enabled: bool}>, nextCursor: ?string} */
    private static function browse(Store $store, Access $access, Request $request): array
    {
        $input = InventoryQueries::query($request);
        $input['limit'] ??= '50';
        $input = Wire::normalize((object) $input, ['q' => '?text', 'limit' => 'pageLimit', 'cursor' => '?text']);
        $search = strtolower($input['q'] ?? '');
        $filter = Wire::digest(['resource' => 'accounts', 'q' => $search]);
        $accounts = $store->table('account')->orderByRaw('login COLLATE "C", id');
        if ($search !== '') {
            $accounts->whereRaw('strpos(login, ?) > 0', [$search]);
        }
        if ($input['cursor'] !== null) {
            $after = self::decodeCursor($input['cursor'], $access, $filter);
            $accounts->whereRaw('(login COLLATE "C", id) > (?, ?::uuid)', $after);
        }
        $limit = $input['limit'];
        $rows = $accounts->limit($limit + 1)->get(['id', 'login', 'enabled'])->map(self::summary(...));
        $next = null;
        if ($rows->count() > $limit) {
            $rows->pop();
            $last = $rows->last();
            $next = self::encodeCursor($access, $filter, [$last['login'], $last['id']]);
        }

        return ['rows' => $rows->values()->all(), 'nextCursor' => $next];
    }

    /** @return array{id: string, login: string, enabled: bool} */
    private static function summary(stdClass $row): array
    {
        return ['id' => $row->id, 'login' => $row->login, 'enabled' => $row->enabled];
    }

    /** @return array{id: string, login: string, enabled: bool} */
    private static function detail(Store $store, string $accountId): array
    {
        $row = $store->table('account')->where('id', $accountId)->first(['id', 'login', 'enabled']);
        ApiError::require($row !== null, 'NOT_FOUND');

        return self::summary($row);
    }

    /** @return array{accountId: string, grants: list<array{name: string, placeId: ?string, mode: string}>} */
    private static function grants(Store $store, Access $access, string $accountId): array
    {
        ApiError::require($store->table('account')->where('id', $accountId)->exists(), 'NOT_FOUND');
        $grants = $store->table('capability')->where('account_id', $accountId)
            ->orderByRaw('name COLLATE "C", place_id NULLS FIRST')->get(['name', 'place_id', 'mode'])
            ->map(static fn (stdClass $row) => ['name' => $row->name, 'placeId' => $row->place_id, 'mode' => $row->mode]);
        foreach ($grants as $grant) {
            if ($grant['placeId'] !== null) {
                $access->visiblePlace($grant['placeId']);
            }
        }

        return ['accountId' => $accountId, 'grants' => $grants->values()->all()];
    }

    /** @param array{string, string} $key */
    private static function encodeCursor(Access $access, string $filter, array $key): string
    {
        $payload = Wire::canonical(['actor' => $access->actor, 'filter' => $filter, 'key' => $key, 'v' => 1]);

        return Wire::base64url($payload).'.'.Wire::base64url(self::signCursor($payload));
    }

    /** @return array{string, string} */
    private static function decodeCursor(string $cursor, Access $access, string $filter): array
    {
        $parts = explode('.', $cursor, 3);
        $payload = Wire::decode64($parts[0]);
        $mac = Wire::decode64($parts[1] ?? '');
        ApiError::require(count($parts) === 2 && $payload !== null && $mac !== null
            && hash_equals(self::signCursor($payload), $mac), 'INVALID_FIELD', '/cursor');
        try {
            $value = Wire::parse($payload);
        } catch (ApiError) {
            throw new ApiError('INVALID_FIELD', '/cursor');
        }
        $key = $value->key ?? null;
        ApiError::require(is_array($key) && array_is_list($key) && count($key) === 2, 'INVALID_FIELD', '/cursor');
        $key = [Wire::normalize($key[0], 'text', '/cursor'), Wire::normalize($key[1], 'uuid', '/cursor')];
        ApiError::require(hash_equals($cursor, self::encodeCursor($access, $filter, $key)), 'INVALID_FIELD', '/cursor');

        return $key;
    }

    private static function signCursor(string $payload): string
    {
        $key = config('kufang.cursor_key');
        if (! is_string($key) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new LogicException('Configure the 32-byte cursor key');
        }

        return hash_hmac('sha256', $payload, hex2bin($key), true);
    }
}
