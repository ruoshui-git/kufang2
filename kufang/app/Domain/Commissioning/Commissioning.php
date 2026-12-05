<?php

namespace App\Domain\Commissioning;

use App\Domain\Access\Access;
use App\Domain\Places\Places;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\Posting;
use Brick\Math\BigDecimal;
use stdClass;

final class Commissioning
{
    private readonly Posting $posting;

    /** @param array<string, stdClass> $locks */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly array $locks,
        string $now,
    ) {
        $this->posting = new Posting($store, $access, $locks, $now);
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private function ordered(array $rows): array
    {
        usort($rows, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));

        return $rows;
    }

    /** @param list<string> $places */
    private function room(string $id, int $expected, array $places): stdClass
    {
        $room = $this->locks[$id];
        ApiError::require($room->revision === $expected && $expected < 2147483647, 'STALE_VERSION');
        $this->access->action('commission', array_values(array_unique([$id, ...$places])));
        ApiError::require($room->kind === 'room' && $this->posting->active($id), 'PLACE_INELIGIBLE');
        ApiError::require($room->phase === 'commissioning', 'ROOM_PHASE');

        return $room;
    }

    /** @param list<string> $places */
    public function checkOpening(string $id, int $expected, array $places): void
    {
        $this->room($id, $expected, $places);
        foreach ($places as $place) {
            ApiError::require($this->posting->active($place) && $this->locks[$place]->room_id === $id, 'PLACE_INELIGIBLE');
        }
        $eventHistory = $this->store->table('event_place as ep')->join('event as e', 'e.id', '=', 'ep.event_id')
            ->whereIn('ep.place_id', $places)->where('e.kind', '!=', 'opening')->exists();
        $stockHistory = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->join('event as e', 'e.id', '=', 'd.event_id')
            ->whereIn('h.place_id', $places)->where('e.kind', '!=', 'opening')->exists();
        $loans = $this->store->table('loan_allocation')->whereIn('source_place_id', $places)->exists();
        $counts = $this->store->table('count_scope as s')->join('count_session as c', 'c.id', '=', 's.count_id')
            ->whereIn('s.place_id', $places)->whereNotNull('c.event_id')->exists();
        ApiError::require(! ($eventHistory || $stockHistory || $loans || $counts), 'ROOM_PHASE');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $places
     * @param  array<string, int>  $submittedIndices
     * @return array<array-key, mixed>
     */
    public function opening(array $input, array $places, array $submittedIndices): array
    {
        $id = $input['roomId'];
        $this->checkOpening($id, $input['expectedRevision'], $places);
        $room = $this->locks[$id];
        $before = [];
        foreach ($this->store->table('holding')->whereIn('place_id', $places)->where('qty', '>', 0)->get() as $row) {
            $key = Store::key($row);
            $before[Wire::canonical($key)] = ['key' => $key, 'qty' => Wire::decimal($row->qty)];
        }
        $after = [];
        foreach ($input['targets'] as $row) {
            $key = $row['key'];
            ApiError::require(in_array($key['placeId'], $places, true), 'PLACE_INELIGIBLE');
            $identity = Wire::canonical($key);
            $this->posting->allocation($this->posting->item($key['itemId']), $key + ['qty' => $row['qty']], '/targets/'.$submittedIndices[$identity], true);
            if ($row['qty'] !== '0') {
                $after[$identity] = $row;
            }
        }
        $lines = [];
        foreach ($this->ordered($before + $after) as $row) {
            $key = $row['key'];
            $identity = Wire::canonical($key);
            $delta = BigDecimal::of($after[$identity]['qty'] ?? 0)->minus($before[$identity]['qty'] ?? 0);
            if ($delta->isZero()) {
                continue;
            }
            $damage = $key['condition'] === 'damaged' && $delta->isNegative() ? $this->oldest($key, $delta->negated()) : [];
            $path = isset($submittedIndices[$identity]) ? '/targets/'.$submittedIndices[$identity] : '/targets';
            $lines[] = $this->posting->adjustment($key, $delta, $damage, 'opening', $path);
        }
        $event = $this->posting->opening($places, $lines, [
            'room_id' => $id, 'basis_revision' => $room->revision,
            'before_rows' => Wire::canonical($this->ordered($before)), 'target_rows' => Wire::canonical($this->ordered($after)),
        ]);

        return ['roomId' => $id, 'revision' => $room->revision + 1, 'eventId' => $event, 'effectiveAt' => $this->posting->now];
    }

    /**
     * @param  array<array-key, mixed>  $key
     * @return array<array-key, mixed>
     */
    private function oldest(array $key, BigDecimal $qty): array
    {
        $id = $this->store->holding($key)->value('id');
        $arrivals = $this->store->table('stock_delta as d')->where('d.holding_id', $id)->where('d.qty', '>', 0)
            ->where('d.effective_at', '<=', $this->posting->now)
            ->whereNotExists($this->store->table('damage_use as u')->whereColumn('u.effect_id', 'd.id')->where('u.qty', '<', 0))
            ->orderBy('d.effective_at')->orderBy('d.event_id')->orderBy('d.id')->get();
        $uses = [];
        foreach ($arrivals as $arrival) {
            $consumed = $this->store->table('damage_use')->where('arrival_id', $arrival->id)->sum('qty');
            $available = BigDecimal::of($arrival->qty)->minus($consumed);
            $take = $qty->isLessThan($available) ? $qty : $available;
            if ($take->isPositive()) {
                $uses[] = ['deltaId' => (string) $arrival->id, 'qty' => Wire::decimal($take)];
                $qty = $qty->minus($take);
            }
            if ($qty->isZero()) {
                break;
            }
        }
        ApiError::require($qty->isZero(), 'DEPENDENCY');

        return $uses;
    }

    /**
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function goLive(string $id, int $expected, array $places): array
    {
        $this->room($id, $expected, $places);
        $review = $this->store->table('opening_revision as o')->join('event as e', 'e.id', '=', 'o.event_id')
            ->where('o.room_id', $id)->orderByDesc('o.event_id')->first(['e.effective_at']);
        ApiError::require($review !== null, 'ROOM_PHASE');
        ApiError::require(Wire::instant($review->effective_at) <= $this->posting->now, 'INVALID_TIME');
        $this->store->table('place')->where('id', $id)->update(['phase' => 'live', 'live_at' => $this->posting->now, 'revision' => $expected + 1]);
        (new Places($this->store, $this->access))->bump(array_values(array_diff($places, [$id])), $this->locks);
        $this->store->audit($this->access->actor, $this->posting->now, 'place', $id, 'go_live', ['revision' => $expected + 1]);

        return ['id' => $id, 'revision' => $expected + 1, 'phase' => 'live', 'liveAt' => $this->posting->now];
    }
}
