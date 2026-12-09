<?php

namespace App\Domain\Notifications;

use App\Domain\Access\Access;
use App\Domain\Exports\ExportWork;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;
use Illuminate\Support\Str;
use stdClass;

final class Notifications
{
    public const EVENTS = ['movement', 'correction', 'count'];

    public const KINDS = [...self::EVENTS, 'export', 'digest'];

    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public static function event(Store $store, string $id, string $kind, string $actor, string $now): void
    {
        $category = match ($kind) {
            'opening', 'opening_declaration' => null,
            'reverse', 'correction', 'provenance' => 'correction',
            'count' => 'count',
            default => 'movement',
        };
        if ($category !== null) {
            self::enqueue($store, 'notification_fanout', 'event:'.$id, $actor, $now, ['kind' => $category, 'source' => $id]);
        }
    }

    public static function exportResult(Store $store, string $id, string $actor, string $now): void
    {
        self::enqueue($store, 'notification_fanout', 'export:'.$id, $actor, $now, ['kind' => 'export', 'source' => $id]);
    }

    /** @param array<string, mixed> $payload */
    public static function enqueue(Store $store, string $topic, string $key, string $actor, string $now, array $payload): void
    {
        $store->db->select('SELECT kufang.enqueue_notification(?, ?, CAST(? AS uuid), CAST(? AS timestamptz), CAST(? AS jsonb))',
            [$topic, $key, $actor, $now, Wire::canonical($payload)]);
    }

    /** @return array{pushEvents: bool, dailyExpiryDigest: bool} */
    public function preferences(): array
    {
        $row = $this->store->table('notification_preference')->where('account_id', $this->access->actor)->first();

        return ['pushEvents' => $row->push_events ?? false, 'dailyExpiryDigest' => $row->daily_expiry_digest ?? false];
    }

    /** @param array{pushEvents: bool, dailyExpiryDigest: bool} $input
     * @return array{pushEvents: bool, dailyExpiryDigest: bool}
     */
    public function setPreferences(array $input): array
    {
        $this->store->table('notification_preference')->upsert([
            'account_id' => $this->access->actor, 'push_events' => $input['pushEvents'], 'daily_expiry_digest' => $input['dailyExpiryDigest'],
        ], ['account_id'], ['push_events', 'daily_expiry_digest']);

        return $input;
    }

    /** @param array{cursor: ?string, limit: int, unreadOnly: bool, kinds?:list<string>} $filter
     * @return array{rows: list<array<string, mixed>>, unreadCount: int, nextCursor: ?string, kindCounts?:list<array{kind:string,count:int}>}
     */
    public function page(array $filter): array
    {
        $query = $this->store->table('inbox_notice')->where('account_id', $this->access->actor);
        $operator = isset($filter['kinds']);
        $resource = $operator ? 'operator-inbox:created-desc' : 'inbox:created-desc';
        $cursor = PageCursor::position($this->access, $resource, $filter);
        $unreadCount = 0;
        $kindCounts = array_fill_keys(self::KINDS, 0);
        $counted = clone $query;
        if (! $operator || $filter['unreadOnly']) {
            $counted->whereNull('read_at');
        }
        foreach ($counted->lazyById(100) as $notice) {
            if ($this->visible($notice) === null) {
                continue;
            }
            if ($notice->read_at === null) {
                $unreadCount++;
            }
            $kindCounts[$notice->kind]++;
        }
        if ($filter['unreadOnly']) {
            $query->whereNull('read_at');
        }
        if (($filter['kinds'] ?? []) !== []) {
            $query->whereIn('kind', $filter['kinds']);
        }
        if ($cursor !== null) {
            $query->whereRaw('(created_at, id) < (CAST(? AS timestamptz), CAST(? AS uuid))', $cursor);
        }
        $rows = [];
        $next = null;
        foreach ($query->orderByDesc('created_at')->orderByDesc('id')->lazy(100) as $notice) {
            $source = $this->visible($notice);
            if ($source === null) {
                continue;
            }
            if (count($rows) === $filter['limit']) {
                $last = $rows[array_key_last($rows)];
                $next = PageCursor::token($this->access, $resource, $filter, [$last['createdAt'], $last['id']]);
                break;
            }
            $rows[] = self::entry($notice, $source);
        }

        $result = ['rows' => $rows, 'unreadCount' => $unreadCount, 'nextCursor' => $next];
        if ($operator) {
            $result['kindCounts'] = array_map(static fn (string $kind, int $count): array => ['kind' => $kind, 'count' => $count],
                array_keys($kindCounts), array_values($kindCounts));
        }

        return $result;
    }

    public function notice(string $id): stdClass
    {
        $row = $this->store->table('inbox_notice')->where(['id' => $id, 'account_id' => $this->access->actor])->first();
        ApiError::require($row !== null, 'NOT_FOUND');

        return $row;
    }

    /** @return array<string, mixed> */
    public function read(string $id): array
    {
        $row = $this->notice($id);

        return self::entry($row, $this->source($row->kind, $row->source_key));
    }

    /** @return array<string, mixed> */
    public function setRead(string $id, bool $read, string $now): array
    {
        $row = $this->notice($id);
        $source = $this->source($row->kind, $row->source_key);
        $row->read_at = $read ? ($row->read_at ?? $now) : null;
        $this->store->table('inbox_notice')->where('id', $id)->update(['read_at' => $row->read_at]);

        return self::entry($row, $source);
    }

    /** @return array<string, mixed>|null */
    private function visible(stdClass $notice): ?array
    {
        try {
            return $this->source($notice->kind, $notice->source_key);
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return null;
        }
    }

    /** @return array<string, mixed> */
    public function source(string $kind, string $source, bool $lock = false): array
    {
        if ($kind === 'export') {
            return ExportWork::notification($this->store, $this->access, $source, $lock);
        }
        if ($kind === 'digest') {
            $row = $this->store->table('expiry_digest')->where(['account_id' => $this->access->actor, 'site_day' => $source])->first();
            ApiError::require($row !== null && $row->required_places !== '{}' && $this->preferences()['dailyExpiryDigest'], 'NOT_FOUND');
            $places = explode(',', trim($row->required_places, '{}'));
            foreach ($places as $place) {
                $this->access->visiblePlace($place);
            }

            return [
                'href' => '/browse/expiry?'.http_build_query(['asOfDay' => $source] + (count($places) === 1 ? ['placeId' => $places[0]] : [])),
                'day' => $source, 'expired' => (int) $row->expired_rows, 'soon' => (int) $row->soon_rows,
            ];
        }

        $scope = new WriteScope($this->store, $this->access);
        $scope->wholeEvent($source, checkUnits: ! $lock);
        if ($lock) {
            $scope->guardMasters();
            $this->access->clearItemVisibility();
            (new WriteScope($this->store, $this->access))->wholeEvent($source);
        }

        return ['href' => '/events/'.$source];
    }

    /** @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private static function entry(stdClass $notice, array $source): array
    {
        [$title, $body] = match ($notice->kind) {
            'movement' => ['库存流动已过账', '打开记录查看库存流动。'],
            'correction' => ['库存更正已过账', '打开记录查看更正。'],
            'count' => ['盘点已确认', '打开记录查看盘点结果。'],
            'export' => $notice->export_status === 'ready'
                ? ['导出已完成', '打开导出记录下载文件。'] : ['导出失败', '打开导出记录查看状态。'],
            'digest' => ['每日效期提醒', sprintf('%s：已过期 %d 条，30 天内到期 %d 条。', $source['day'], $source['expired'], $source['soon'])],
            default => throw new ApiError('INTERNAL'),
        };

        return [
            'id' => $notice->id, 'kind' => $notice->kind, 'createdAt' => Wire::instant($notice->created_at),
            'readAt' => $notice->read_at === null ? null : Wire::instant($notice->read_at),
            'title' => $title, 'body' => $body, 'href' => $source['href'],
        ];
    }

    public function publish(string $kind, string $source, string $now): void
    {
        $sourceData = $this->source($kind, $source, lock: true);
        $identity = ['account_id' => $this->access->actor, 'kind' => $kind, 'source_key' => $source];
        $id = (string) Str::uuid();
        $inserted = $this->store->table('inbox_notice')->insertOrIgnore($identity + [
            'id' => $id, 'created_at' => $now, 'export_status' => $sourceData['status'] ?? null,
        ]);
        if ($inserted === 0 || ! PushTransport::configuration()['available'] || ! $this->allowsPush($kind)) {
            return;
        }
        foreach ($this->store->table('push_device')->where(['account_id' => $this->access->actor, 'enabled' => true])->orderBy('id')->pluck('id') as $device) {
            self::enqueue($this->store, 'notification_push', $id.':'.$device, $this->access->actor, $now, [
                'deliveryId' => (string) Str::uuid(), 'deviceId' => $device, 'noticeId' => $id,
            ]);
        }
    }

    public function allowsPush(string $kind): bool
    {
        return match (true) {
            in_array($kind, self::EVENTS, true) => $this->preferences()['pushEvents'],
            $kind === 'digest' => $this->preferences()['dailyExpiryDigest'],
            default => true,
        };
    }
}
