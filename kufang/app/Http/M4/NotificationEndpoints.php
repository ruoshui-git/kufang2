<?php

namespace App\Http\M4;

use App\Domain\Access\Access;
use App\Domain\Notifications\Notifications;
use App\Domain\Notifications\PushDevices;
use App\Domain\Notifications\PushTransport;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use App\Http\InventoryQueries;
use Illuminate\Http\Request;

final class NotificationEndpoints
{
    public const READS = [
        'GET /inbox', 'GET /operator/inbox', 'GET /inbox/{id}', 'GET /notifications/preferences', 'GET /push/devices', 'GET /push/config',
    ];

    public const WRITES = [
        'PUT /inbox/{id}/read', 'PUT /notifications/preferences', 'POST /push/devices',
        'DELETE /push/devices/{id}', 'POST /push/devices/{id}/test',
    ];

    public const PAGES = ['/inbox' => ['inbox', 'Inbox', 'GET /operator/inbox']];

    /** @param array<string, string> $target
     * @return array<array-key, mixed>
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $query = InventoryQueries::query($request);
        $notifications = new Notifications($store, $access);
        if (in_array($command, ['GET /inbox', 'GET /operator/inbox'], true)) {
            $schema = ['limit' => 'pageLimit', 'cursor' => '?text', 'unreadOnly' => 'true|false'];
            if ($command === 'GET /operator/inbox') {
                $schema['kinds'] = ['set', implode('|', Notifications::KINDS), '', true, count(Notifications::KINDS)];
                if (array_key_exists('kinds', $query)) {
                    ApiError::require(is_string($query['kinds']), 'INVALID_FIELD', '/kinds');
                    $query['kinds'] = explode(',', $query['kinds']);
                } else {
                    $query['kinds'] = [];
                }
            }
            $input = Wire::normalize((object) ($query + ['limit' => '50', 'unreadOnly' => 'false']), $schema);
            $input['unreadOnly'] = $input['unreadOnly'] === 'true';

            return $notifications->page($input);
        }
        Wire::normalize((object) $query, []);

        return match ($command) {
            'GET /inbox/{id}' => $notifications->read($target['id']),
            'GET /notifications/preferences' => $notifications->preferences(),
            'GET /push/devices' => (new PushDevices($store, $access))->list(),
            'GET /push/config' => PushTransport::configuration(),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @return array<array-key, mixed> */
    public static function normalize(string $command, mixed $body): array
    {
        $schema = match ($command) {
            'PUT /inbox/{id}/read' => ['read' => 'bool'],
            'PUT /notifications/preferences' => ['pushEvents' => 'bool', 'dailyExpiryDigest' => 'bool'],
            'POST /push/devices' => ['label' => 'nonempty', 'endpoint' => 'nonempty', 'keys' => ['auth' => 'nonempty', 'p256dh' => 'nonempty']],
            default => [],
        };
        $input = Wire::normalize($body, $schema);
        if ($command === 'POST /push/devices') {
            $input['label'] = trim($input['label']);
            ApiError::require($input['label'] !== '' && mb_strlen($input['label']) <= 120
                && preg_match('/[[:cntrl:]]/u', $input['label']) !== 1, 'INVALID_FIELD', '/label');
            $input['endpoint'] = PushTransport::endpoint($input['endpoint']);
            ApiError::require(strlen($input['keys']['p256dh']) === 87 && PushTransport::publicKey($input['keys']['p256dh']), 'INVALID_FIELD', '/keys/p256dh');
            ApiError::require(strlen($input['keys']['auth']) === 22 && strlen(Wire::decode64($input['keys']['auth']) ?? '') === 16,
                'INVALID_FIELD', '/keys/auth');
        }

        return $input;
    }

    /** @param array<string, string> $target
     * @param  array<array-key, mixed>  $input
     * @param  array<array-key, mixed>|null  $retained
     * @return array<string, string>
     */
    public static function targets(Store $store, Access $access, string $command, array $target, array $input, string $now, ?array $retained): array
    {
        $store->guard('notification-account', $access->actor);
        $submitted = match ($command) {
            'PUT /inbox/{id}/read' => ['notice' => $target['id']],
            'POST /push/devices' => ['endpoint' => hash('sha256', $input['endpoint'])],
            'DELETE /push/devices/{id}', 'POST /push/devices/{id}/test' => ['device' => $target['id']],
            default => [],
        };
        $notifications = new Notifications($store, $access);
        $devices = new PushDevices($store, $access);
        $hashes = array_unique(array_filter([$submitted['endpoint'] ?? null, $retained['endpoint'] ?? null]));
        sort($hashes, SORT_STRING);
        foreach ($hashes as $hash) {
            $store->guard('notification-endpoint', $hash);
            $devices->activeEndpoint($hash);
        }
        foreach (array_unique(array_filter([$submitted['notice'] ?? null, $retained['notice'] ?? null])) as $id) {
            $notice = $notifications->notice($id);
            $notifications->source($notice->kind, $notice->source_key, lock: true);
        }
        foreach (array_unique(array_filter([$submitted['device'] ?? null, $retained['device'] ?? null])) as $id) {
            $devices->owned($id);
        }

        return $submitted;
    }

    /** @param array<string, string> $target
     * @param  array<array-key, mixed>  $input
     */
    public static function write(Store $store, Access $access, string $command, array $target, array $input, string $now, ?string $session, ?string $upload): CommandResult
    {
        $notifications = new Notifications($store, $access);
        $devices = new PushDevices($store, $access);

        return match ($command) {
            'PUT /inbox/{id}/read' => new CommandResult($notifications->setRead($target['id'], $input['read'], $now), 200),
            'PUT /notifications/preferences' => new CommandResult($notifications->setPreferences($input), 200),
            'POST /push/devices' => new CommandResult($devices->enroll($input), 201),
            'DELETE /push/devices/{id}' => new CommandResult($devices->remove($target['id']), 200),
            'POST /push/devices/{id}/test' => new CommandResult($devices->test($target['id'], $session, $now), 202),
            default => throw new ApiError('NOT_FOUND'),
        };
    }
}
