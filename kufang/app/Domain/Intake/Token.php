<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class Token
{
    public static function digest(Request $request): ?string
    {
        $headers = $request->headers->all('Authorization');
        if (count($headers) !== 1 || ! preg_match('/\ABearer ([A-Za-z0-9_-]{43})\z/i', $headers[0], $matches)) {
            return null;
        }
        $bytes = Wire::decode64($matches[1]);

        return $bytes !== null && strlen($bytes) === 32 ? hash('sha256', $bytes) : null;
    }

    public static function credential(Store $store, ?string $digest, string $now): ?\stdClass
    {
        if ($digest === null) {
            return null;
        }

        return $store->table('intake_token as t')->join('account as a', 'a.id', '=', 't.account_id')
            ->where('t.digest', $digest)->where('a.enabled', true)->whereNull('t.revoked_at')
            ->where('t.issued_at', '<=', $now)->where('t.expires_at', '>', $now)->first(['t.id', 't.account_id']);
    }

    public static function authenticate(Store $store, string $actor, string $digest, ExecutionContext $hooks, bool $write): Access
    {
        if ($write) {
            $hooks->gate('Before-Account-Lock');
            $store->table('account')->where('id', $actor)->sharedLock()->first(['id']);
            $id = $store->table('intake_token')->where('digest', $digest)->value('id');
            ApiError::require($id !== null, 'UNAUTHENTICATED');
            $store->guard('intake_token', $id, shared: true);
        }
        self::recheck($store, $actor, $digest, $hooks->now());

        return Access::principal($store, $actor);
    }

    public static function recheck(Store $store, string $actor, string $digest, string $now): void
    {
        ApiError::require(self::credential($store, $digest, $now)?->account_id === $actor, 'UNAUTHENTICATED');
    }

    /** @return array{id:string,token:string,expiresAt:string} */
    public function issue(string $account, string $reason, ?string $expiry): array
    {
        $store = new Store;

        return $store->db->transaction(function () use ($store, $account, $reason, $expiry): array {
            ApiError::require($store->table('account')->where('id', $account)->lockForUpdate()
                ->first(['enabled'])?->enabled === true, 'NOT_FOUND');
            $now = ExecutionContext::for($store)->now();
            $issued = new DateTimeImmutable($now);
            $expires = $expiry ?? $issued->modify('+30 days')->format(Wire::INSTANT);
            ApiError::require($expires > $now && $expires <= $issued->modify('+90 days')->format(Wire::INSTANT),
                'INVALID_TIME', '/expiresAt');
            $secret = random_bytes(32);
            $id = (string) Str::uuid();
            $store->table('intake_token')->insert([
                'id' => $id, 'account_id' => $account, 'digest' => hash('sha256', $secret),
                'issued_at' => $now, 'expires_at' => $expires,
            ]);
            $this->audit($store, $id, $account, $reason, $now, 'intake_token_create');

            return ['id' => $id, 'token' => Wire::base64url($secret), 'expiresAt' => $expires];
        });
    }

    public function revoke(string $id, string $reason): void
    {
        $store = new Store;
        $store->db->transaction(function () use ($store, $id, $reason): void {
            $account = $store->table('intake_token')->where('id', $id)->value('account_id');
            ApiError::require($account !== null, 'NOT_FOUND');
            $store->table('account')->where('id', $account)->lockForUpdate()->first(['id']);
            $store->guard('intake_token', $id);
            $now = ExecutionContext::for($store)->now();
            if ($store->table('intake_token')->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => $now])) {
                $this->audit($store, $id, $account, $reason, $now, 'intake_token_revoke');
                ExecutionContext::for($store)->cliGate('KUFANG_INTAKE_REVOKE_BEFORE_COMMIT', inside: true);
            }
        });
    }

    public function revokeAccount(Store $store, string $account, string $reason, string $now): void
    {
        $active = $store->table('intake_token')->where('account_id', $account)->whereNull('revoked_at');
        foreach ((clone $active)->orderBy('id')->pluck('id') as $id) {
            $store->guard('intake_token', $id);
            $activeForId = clone $active;
            $activeForId->where('id', $id)->update(['revoked_at' => $now]);
            $this->audit($store, $id, $account, $reason, $now, 'intake_token_revoke');
        }
    }

    private function audit(Store $store, string $id, string $account, string $reason, string $now, string $action): void
    {
        $store->table('audit')->insert([
            'actor_id' => null, 'at' => $now, 'object_type' => 'intake_token', 'object_key' => $id, 'action' => $action,
            'evidence' => Wire::canonical(['operator' => $store->db->scalar('SELECT session_user'),
                'accountId' => $account, 'reason' => $reason]),
        ]);
    }
}
