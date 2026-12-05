<?php

namespace App\Domain\Access;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;

final class AccountLifecycle
{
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
            $store->table('audit')->insert([
                'actor_id' => null, 'at' => $store->db->raw('clock_timestamp()'), 'object_type' => 'account',
                'object_key' => $account, 'action' => str_replace('-', '_', $command),
                'evidence' => Wire::canonical(['operator' => $store->db->scalar('SELECT session_user'), 'reason' => $reason]),
            ]);
            if ($command === 'password-reset') {
                ExecutionContext::for($store)->cliGate('P3B_RESET_GATE_BEFORE_COMMIT', inside: true);
            }
        });
    }
}
