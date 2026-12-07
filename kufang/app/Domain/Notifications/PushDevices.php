<?php

namespace App\Domain\Notifications;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\Cookie;

final class PushDevices
{
    public const PROOF_COOKIE = 'kufang_push_enrollment';

    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{rows: list<array{id: string, label: string, enabled: bool}>} */
    public function list(): array
    {
        return ['rows' => $this->store->table('push_device')->where('account_id', $this->access->actor)
            ->orderBy('label')->orderBy('id')->get(['id', 'label', 'enabled'])->map(self::dto(...))->all()];
    }

    public function owned(string $id, bool $delivery = false): stdClass
    {
        $columns = ['id', 'account_id', 'label', 'enabled'];
        if ($delivery) {
            array_push($columns, 'endpoint', 'public_key', 'auth_secret');
        }
        $row = $this->store->table('push_device')->where(['id' => $id, 'account_id' => $this->access->actor])->first($columns);
        ApiError::require($row !== null, 'NOT_FOUND');

        return $row;
    }

    public function activeEndpoint(string $hash): ?stdClass
    {
        $row = $this->store->table('push_device')->where(['endpoint_hash' => $hash, 'enabled' => true])
            ->first(['id', 'account_id', 'keys_hash']);
        ApiError::require($row === null || $row->account_id === $this->access->actor, 'NOT_FOUND');

        return $row;
    }

    /** @param array{label: string, endpoint: string, keys: array{auth: string, p256dh: string}} $input
     * @return array{id: string, label: string, enabled: bool}
     */
    public function enroll(array $input): array
    {
        ApiError::require(PushTransport::configuration()['available'], 'DEPENDENCY');
        ApiError::require(PushTransport::supports($input['endpoint']), 'INVALID_FIELD', '/endpoint');
        $hash = hash('sha256', $input['endpoint']);
        $active = $this->activeEndpoint($hash);
        $attributes = [
            'public_key' => $input['keys']['p256dh'], 'auth_secret' => $input['keys']['auth'],
            'keys_hash' => hash('sha256', $input['keys']['p256dh'].$input['keys']['auth']),
            'label' => $input['label'], 'enabled' => true,
        ];
        if ($active !== null && hash_equals($active->keys_hash, $attributes['keys_hash'])) {
            $this->store->table('push_device')->where('id', $active->id)->update(['label' => $input['label']]);

            return self::dto((object) (['id' => $active->id] + $attributes));
        }
        if ($active !== null) {
            $this->remove($active->id);
        }
        $id = (string) Str::uuid();
        $this->store->table('push_device')->insert($attributes + [
            'id' => $id, 'account_id' => $this->access->actor, 'endpoint_hash' => $hash, 'endpoint' => $input['endpoint'],
        ]);

        return self::dto((object) (['id' => $id] + $attributes));
    }

    /** @return array{id: string, removed: true} */
    public function remove(string $id): array
    {
        $this->owned($id);
        $this->disable($id);

        return ['id' => $id, 'removed' => true];
    }

    public function provisionProof(string $id): Cookie
    {
        $proof = Wire::base64url(random_bytes(32));
        $this->store->table('push_device')->where(['id' => $id, 'account_id' => $this->access->actor])
            ->update(['enrollment_digest' => hash('sha256', $proof)]);

        return Cookie::create(self::PROOF_COOKIE, $proof, time() + 365 * 86400, '/api/v1/session',
            secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_LAX);
    }

    public function retireOnLogout(?string $id, ?string $proof): void
    {
        if ($proof === null || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $proof)) {
            return;
        }
        $this->store->guard('notification-account', $this->access->actor);
        $device = $this->store->table('push_device')->where([
            'account_id' => $this->access->actor, 'enrollment_digest' => hash('sha256', $proof),
        ]);
        if ($id !== null) {
            if (! Str::isUuid($id)) {
                return;
            }
            $device->where('id', $id);
        }
        $device->update(['enabled' => false, 'enrollment_digest' => null]);
    }

    public static function clearProof(): Cookie
    {
        return Cookie::create(self::PROOF_COOKIE, '', 1, '/api/v1/session',
            secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_LAX);
    }

    private function disable(string $id): void
    {
        $this->store->table('push_device')->where(['id' => $id, 'account_id' => $this->access->actor])->update(['enabled' => false]);
    }

    /** @return array{id: string, status: 'queued'} */
    public function test(string $device, ?string $session, string $now): array
    {
        $owned = $this->owned($device);
        ApiError::require($owned->enabled && PushTransport::configuration()['available'], 'DEPENDENCY');
        ApiError::require($session !== null, 'UNAUTHENTICATED');
        $id = (string) Str::uuid();
        Notifications::enqueue($this->store, 'notification_push', 'test:'.$id, $this->access->actor, $now, [
            'deliveryId' => $id, 'deviceId' => $device, 'sessionDigest' => $session,
        ]);

        return ['id' => $id, 'status' => 'queued'];
    }

    /** @return array{id: string, label: string, enabled: bool} */
    private static function dto(stdClass $row): array
    {
        return ['id' => $row->id, 'label' => $row->label, 'enabled' => $row->enabled];
    }
}
