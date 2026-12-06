<?php

namespace App\Domain\Notifications;

use App\Domain\Access\Access;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\Store;
use DateTimeImmutable;
use DateTimeZone;

final class DigestSchedule
{
    public static function schedule(Store $store, string $now): int
    {
        $site = (new DateTimeImmutable($now))->setTimezone(new DateTimeZone('America/New_York'));
        if ((int) $site->format('G') < 8) {
            return 0;
        }
        $day = $site->format('Y-m-d');
        $actors = $store->table('account as a')->join('notification_preference as p', 'p.account_id', '=', 'a.id')
            ->where('a.enabled', true)->where('p.daily_expiry_digest', true)
            ->whereNotExists($store->table('expiry_digest as d')->where('d.site_day', $day)->whereColumn('d.account_id', 'a.id'))
            ->orderBy('a.id')->pluck('a.id');
        $queued = 0;
        foreach ($actors as $actor) {
            $account = $store->table('account')->where('id', $actor)->sharedLock()->first(['id', 'enabled']);
            if (! ($account->enabled ?? false)) {
                continue;
            }
            $store->guard('place', 'topology', shared: true);
            $store->guard('notification-account', $actor);
            $identity = ['account_id' => $actor, 'site_day' => $day];
            // SHARE detects preference updates committed after this report snapshot began.
            $preference = $store->table('notification_preference')->where('account_id', $actor)
                ->sharedLock()->first(['daily_expiry_digest']);
            if (! ($preference->daily_expiry_digest ?? false) || $store->table('expiry_digest')->where($identity)->exists()) {
                continue;
            }

            $digest = ReportBrowse::expiryDigest($store, Access::principal($store, $actor), $now);
            $expired = (int) $digest['expired']['rowCount'];
            $soon = (int) $digest['soon']['rowCount'];
            $inserted = $store->table('expiry_digest')->insertOrIgnore($identity + [
                'required_places' => '{'.implode(',', $digest['places']).'}',
                'expired_rows' => $expired, 'soon_rows' => $soon,
            ]);
            if ($inserted === 1 && $expired + $soon > 0) {
                Notifications::enqueue($store, 'notification_digest', $actor.':'.$day, $actor, $now, ['kind' => 'digest', 'source' => $day]);
                $queued++;
            }
        }

        return $queued;
    }
}
