<?php

namespace App\Domain\Access;

use App\Domain\Intake\Token;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;
use PDOException;

final class AccountLifecycle
{
    public function create(string $login, string $reason, string $passwordHash, bool $firstAdmin): ?string
    {
        $store = new Store;
        $account = (string) Str::uuid();
        try {
            return $store->db->transaction(function () use ($store, $account, $login, $reason, $passwordHash, $firstAdmin): ?string {
                if ($firstAdmin) {
                    $created = $store->db->scalar('SELECT kufang.create_first_admin(?::uuid, ?, ?, ?)',
                        [$account, $login, $passwordHash, $reason]);

                    return $created === true ? $account : null;
                }
                $store->table('account')->insert(['id' => $account, 'login' => $login, 'password_hash' => $passwordHash]);
                $this->audit($store, 'account-create', $account, $reason);

                return $account;
            });
        } catch (PDOException $error) {
            if ($error->getCode() === '23505') {
                throw new ApiError('IDENTITY_CONFLICT');
            }
            throw $error;
        }
    }

    public function execute(string $command, string $account, string $reason, ?string $passwordHash): void
    {
        $store = new Store;
        $values = $command === 'password-reset'
            ? ['password_hash' => $passwordHash]
            : ['enabled' => $command === 'account-enable'];
        $store->db->transaction(function () use ($store, $command, $account, $reason, $values): void {
            ApiError::require($store->table('account')->where('id', $account)->lockForUpdate()->first(['id']) !== null, 'NOT_FOUND');
            $sessions = $store->table('auth_session')->where('account_id', $account);
            if ($command !== 'account-enable') {
                $sessions->orderBy('token_digest')->lockForUpdate()->get(['token_digest']);
            }
            $store->table('account')->where('id', $account)->increment('auth_rev', 1, $values);
            if ($command !== 'account-enable') {
                $store->table('auth_session')->where('account_id', $account)->delete();
            }
            if ($command === 'account-disable') {
                (new Token)->revokeAccount($store, $account, $reason, ExecutionContext::for($store)->now());
            }
            $this->audit($store, $command, $account, $reason);
            if ($command === 'password-reset') {
                ExecutionContext::for($store)->cliGate('P3B_RESET_GATE_BEFORE_COMMIT', inside: true);
            }
        });
    }

    private function audit(Store $store, string $command, string $account, string $reason): void
    {
        $store->table('audit')->insert([
            'actor_id' => null, 'at' => $store->db->raw('clock_timestamp()'), 'object_type' => 'account',
            'object_key' => $account, 'action' => str_replace('-', '_', $command),
            'evidence' => Wire::canonical(['operator' => $store->db->scalar('SELECT session_user'), 'reason' => $reason]),
        ]);
    }
}
