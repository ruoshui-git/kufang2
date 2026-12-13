<?php

namespace App\Domain\Access;

use App\Domain\Catalog\UnitVisibility;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;
use stdClass;

final class Access
{
    /** @var array<string, stdClass> */
    public array $places;

    /** @var array<string, array<string, string>> */
    private array $grants = [];

    /** @var array<string, true> */
    private array $itemVisibility = [];

    private bool $basisPreview = false;

    private function __construct(
        private readonly Store $store,
        public readonly string $actor,
        private readonly string $expiresAt,
        public readonly ?string $login = null,
    ) {
        $this->refreshPlaces();
        foreach ($store->table('capability')->where('account_id', $actor)->get() as $row) {
            $this->grants[$row->name][$row->place_id ?? ''] = $row->mode;
        }
    }

    public function lockTopology(bool $exclusive = false): void
    {
        $this->store->guard('place', 'topology', ! $exclusive);
        $this->refreshPlaces();
    }

    public function refreshPlaces(): void
    {
        $this->places = $this->store->table('place')->get()->keyBy('id')->all();
        $this->clearItemVisibility();
    }

    public function placeVisible(string $id): bool
    {
        return isset($this->places[$id]) && $this->mode('read', $id) === 'direct';
    }

    /** @param list<string> $scope */
    public function modeAtDeletedPlace(string $name, array $scope): string
    {
        foreach ($scope as $id) {
            if (isset($this->places[$id])) {
                return $this->mode($name, $id);
            }
        }

        return $this->mode($name);
    }

    /** @param list<string> $participants */
    public static function authenticate(Store $store, Request $request, ExecutionContext $harness, bool $write, ?string $grantTarget = null, bool $revoke = false, array $participants = []): self
    {
        $digest = Session::tokenDigest($request);
        ApiError::require($digest !== null, 'UNAUTHENTICATED');

        $csrf = $write ? (string) $request->header('X-CSRF-Token') : null;
        // Only session revocation may substitute the same-session logout proof.
        if ($revoke && $csrf !== null && Session::validLogoutToken($request, $csrf)) {
            $csrf = null;
        }

        return self::fromSession($store, $harness, $digest, $write, $grantTarget, $revoke, $participants, $csrf);
    }

    /** @param list<string> $participants */
    public static function fromSession(Store $store, ExecutionContext $harness, string $digest, bool $write, ?string $grantTarget = null, bool $revoke = false, array $participants = [], ?string $csrfToken = null, ?string $checkedAt = null): self
    {
        $session = $store->table('auth_session')->where('token_digest', $digest)->first();
        ApiError::require($session !== null, 'UNAUTHENTICATED');
        $actor = $session->account_id;
        if ($write) {
            $harness->gate('Before-Account-Lock');
            $accounts = array_unique(array_filter([$actor, $grantTarget, ...$participants]));
            sort($accounts, SORT_STRING);
            $account = null;
            foreach ($accounts as $id) {
                $query = $store->table('account')->where('id', $id);
                $found = $id === $grantTarget ? $query->lockForUpdate()->first() : $query->sharedLock()->first();
                if ($id === $actor) {
                    $account = $found;
                }
            }
            $query = $store->table('auth_session')->where('token_digest', $digest);
            $session = ($revoke ? $query->lockForUpdate() : $query->sharedLock())->first();
        } else {
            $account = $store->table('account')->where('id', $actor)->first();
        }
        ApiError::require($account !== null && $account->enabled && $session !== null
            && $session->account_id === $actor, 'UNAUTHENTICATED');
        $access = new self($store, $actor, Wire::instant($session->expires_at), $account->login);
        $access->assertSessionAt($checkedAt ?? $harness->now());
        if ($csrfToken !== null) {
            $csrf = Wire::decode64($csrfToken);
            ApiError::require($csrf !== null && strlen($csrf) === 32
                && hash_equals($session->csrf_digest, hash('sha256', $csrf)), 'CSRF');
        }

        return $access;
    }

    /** @return array{accountId: string, expiresAt: string} */
    public function session(): array
    {
        return ['accountId' => $this->actor, 'expiresAt' => $this->expiresAt];
    }

    public static function principal(Store $store, string $id): self
    {
        return new self($store, $id, '9999-12-31T23:59:59.999999Z');
    }

    public function assertSessionAt(string $now, string $error = 'UNAUTHENTICATED'): void
    {
        ApiError::require($this->expiresAt > $now, $error);
    }

    public function authorizationRevision(): int
    {
        return (int) $this->store->table('account')->where('id', $this->actor)->value('auth_rev');
    }

    public function mode(string $name, ?string $place = null): string
    {
        foreach ($this->path($place) as $id) {
            if (isset($this->grants[$name][$id])) {
                return $this->grants[$name][$id];
            }
        }

        return $this->grants[$name][''] ?? 'deny';
    }

    public function forBasisPreview(): self
    {
        $preview = clone $this;
        $preview->basisPreview = true;

        return $preview;
    }

    /** @param list<string> $places */
    public function action(string $name, array $places = [], bool $allowProposal = false): void
    {
        if ($this->basisPreview) {
            return;
        }
        $needsApproval = false;
        foreach ($places === [] ? [null] : $places as $place) {
            $mode = $this->mode($name, $place);
            ApiError::require($mode !== 'deny', 'FORBIDDEN');
            $needsApproval = $needsApproval || $mode === 'approval';
        }
        ApiError::require(! $needsApproval || $allowProposal, 'APPROVAL_REQUIRED');
    }

    /** @return list<string> */
    public function path(?string $place): array
    {
        $path = [];
        while ($place !== null && isset($this->places[$place]) && ! isset($path[$place])) {
            $path[$place] = $place;
            $place = $this->places[$place]->parent_id;
        }

        return array_values($path);
    }

    public function visiblePlace(string $id): void
    {
        ApiError::require($this->placeVisible($id), 'NOT_FOUND');
    }

    /** @return list<string> */
    public function eventScope(string $id): array
    {
        $places = $this->store->table('event_place')->where('event_id', $id)->orderBy('place_id')->pluck('place_id')->all();
        if ($places !== []) {
            return $places;
        }

        // Openings posted before D-032 may only retain the room in opening_revision.
        $room = $this->store->table('opening_revision')->where('event_id', $id)->value('room_id');

        return $room === null ? [] : [$room];
    }

    /** @return list<string> */
    public function visibleEvent(string $id): array
    {
        ApiError::require($this->store->table('event')->where('id', $id)->exists(), 'NOT_FOUND');
        $places = $this->eventScope($id);
        foreach ($places as $place) {
            $this->visiblePlace($place);
        }

        return $places;
    }

    public function unitVisible(string $id): bool
    {
        return (new UnitVisibility($this->store, $this))->exists($id);
    }

    public function visibleUnit(string $id): void
    {
        ApiError::require($this->unitVisible($id), 'NOT_FOUND');
    }

    public function clearItemVisibility(): void
    {
        $this->itemVisibility = [];
    }

    public function visibleCatalogReference(string $id): void
    {
        ApiError::require(isset($this->itemVisibility['catalog:'.$id]) || $this->visibleCatalogReferences([$id]) !== [], 'NOT_FOUND');
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    public function visibleCatalogReferences(array $ids): array
    {
        $items = $this->store->table('item as media_item')->whereIn('media_item.id', $ids);
        if ($this->mode('catalog_read') !== 'direct') {
            $readable = array_keys(array_filter($this->places, fn ($place) => $this->placeVisible($place->id)));
            // Item-media trace scope includes retained zero holdings, as in visibleTraceItem.
            $items->whereExists($this->store->table('holding as media_trace')->whereColumn('media_trace.item_id', 'media_item.id')
                ->whereIn('media_trace.place_id', $readable));
        }
        $visible = $items->pluck('media_item.id')->all();
        foreach ($visible as $id) {
            $this->itemVisibility['catalog:'.$id] = true;
        }

        return $visible;
    }

    public function visibleItem(string $id): void
    {
        $cacheKey = 'item:'.$id;
        if (isset($this->itemVisibility[$cacheKey])) {
            return;
        }
        ApiError::require($this->visibleItems([$id]) !== [], 'NOT_FOUND');
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    public function visibleItems(array $ids): array
    {
        $items = $this->store->table('item')->whereIn('item.id', $ids);
        if ($this->mode('catalog_read') !== 'direct') {
            $places = array_keys(array_filter($this->places, fn ($place) => $this->mode('read', $place->id) === 'direct'));
            $holdings = $this->store->table('holding')->whereColumn('item_id', 'item.id')
                ->where('qty', '>', 0)->whereIn('place_id', $places);
            $loans = $this->store->loan()->whereColumn('a.item_id', 'item.id')
                ->where('la.remaining', '>', 0)->whereIn('la.source_place_id', $places);
            $items->where(fn ($query) => $query->whereExists($holdings)->orWhereExists($loans));
        }
        $visible = $items->pluck('id')->all();
        foreach ($visible as $id) {
            $this->itemVisibility['item:'.$id] = true;
        }

        return $visible;
    }

    public function visibleTraceItem(string $id, ?string $unit = null): void
    {
        $cacheKey = $id.':'.$unit;
        if (isset($this->itemVisibility[$cacheKey])) {
            return;
        }
        ApiError::require($this->store->table('item')->where('id', $id)->exists(), 'NOT_FOUND');
        $places = $this->store->table('holding')->where('item_id', $id)
            ->when($unit !== null, static fn ($query) => $query->where('tracked_unit_id', $unit))
            ->distinct()->pluck('place_id')->all();
        foreach ($places as $place) {
            if ($this->mode('read', $place) === 'direct') {
                $this->itemVisibility[$cacheKey] = true;

                return;
            }
        }
        ApiError::require($places === [] && $this->mode('catalog_read') === 'direct', 'NOT_FOUND');
        $this->itemVisibility[$cacheKey] = true;
    }

    /** @return list<string> */
    public function descendants(?string $root, bool $storable = true, bool $eligible = false): array
    {
        $result = [];
        foreach ($this->places as $id => $place) {
            if (($storable && ! $place->storable) || ($root !== null && ! in_array($root, $this->path($id), true))) {
                continue;
            }
            if (! $eligible || $this->active($id)) {
                $result[] = $id;
            }
        }
        sort($result, SORT_STRING);

        return $result;
    }

    /** @return list<string> */
    public function readableStorablePlaces(): array
    {
        return array_values(array_filter($this->descendants(null), fn (string $id) => $this->mode('read', $id) === 'direct'));
    }

    public function active(string $id): bool
    {
        foreach ($this->path($id) as $ancestor) {
            if ($this->places[$ancestor]->retired) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $extraUpdates
     * @param  list<string>  $ids
     * @return array<string, stdClass>
     */
    public function lockPlaces(array $ids, array $extraUpdates = []): array
    {
        $updates = array_fill_keys($extraUpdates, true);
        foreach ($ids as $id) {
            $updates[$id] = true;
            $room = $this->places[$id]->room_id;
            if ($room !== null) {
                $updates[$room] = true;
            }
        }
        $ancestors = [];
        foreach (array_keys($updates) as $id) {
            foreach ($this->path($id) as $ancestor) {
                $ancestors[$ancestor] = count($this->path($ancestor));
            }
        }
        uksort($ancestors, static fn ($a, $b) => $ancestors[$a] <=> $ancestors[$b] ?: strcmp($a, $b));

        $rows = [];
        foreach ($ancestors as $id => $depth) {
            $query = $this->store->table('place')->where('id', $id);
            $rows[$id] = isset($updates[$id]) ? $query->lockForUpdate()->first() : $query->sharedLock()->first();
        }

        return $rows;
    }
}
