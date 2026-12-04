<?php

namespace App;

use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use stdClass;

final class InventoryRead
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    public static function expiry(?string $first, ?string $last, string $date, bool $lot): string
    {
        return match (true) {
            ! $lot => 'none',
            $last === null => 'unknown',
            $date > $last => 'expired',
            $date > $first && $first !== $last => 'uncertain',
            default => 'valid',
        };
    }

    public function event(string $id): array
    {
        $this->access->visibleEvent($id);

        return $this->posted($id);
    }

    public function posted(string $id): array
    {
        $event = $this->store->table('event')->where('id', $id)->first();
        $context = json_decode($event->context, true, 512, JSON_THROW_ON_ERROR);

        return [
            'eventId' => $id, 'kind' => $event->kind, 'effectiveAt' => Wire::instant($event->effective_at),
            'recordedAt' => Wire::instant($event->recorded_at), 'businessDate' => $event->business_date,
            'lineCount' => $this->store->table('event_line')->where('event_id', $id)->count(),
            'placeIds' => $this->store->table('event_place')->where('event_id', $id)->orderBy('place_id')->pluck('place_id')->all(),
            'originalId' => $event->original_id === null ? null : (string) $event->original_id,
            'loanAllocationIds' => $this->store->table('loan_delta')->where('event_id', $id)
                ->orderBy('line_no')->orderBy('allocation_no')->pluck('loan_allocation_id')->all(),
            'attachmentIds' => $this->store->table('attachment')->where('event_id', $id)->where('detached', false)->orderBy('id')->pluck('id')->all(),
            'expiredLotIds' => $context['expiredLotIds'] ?? [],
        ];
    }

    public function loan(string $id): array
    {
        $this->access->visibleEvent($id);
        $loan = $this->store->table('loan as l')->join('event as e', 'e.id', '=', 'l.checkout_id')
            ->where('l.checkout_id', $id)->where('e.effective_at', '<=', $this->now)->first(['l.*']);
        ApiError::require($loan !== null, 'NOT_FOUND');

        return [
            'checkoutId' => $id, 'memberId' => $loan->member_id, 'dueOn' => $loan->due_on,
            'allocations' => $this->store->loan()->where('la.checkout_id', $id)->orderBy('la.line_no')->orderBy('la.allocation_no')
                ->addSelect(['remaining_at_cutoff' => $this->store->table('loan_delta as d')
                    ->join('event as effect', 'effect.id', '=', 'd.event_id')
                    ->whereColumn('d.loan_allocation_id', 'la.id')->where('effect.effective_at', '<=', $this->now)
                    ->selectRaw('coalesce(sum(d.qty),0)')])->get()->map(static fn ($row) => [
                        'id' => $row->id, 'origin' => $row->source_place_id, 'itemId' => $row->item_id,
                        'lotId' => $row->lot_id, 'unitId' => $row->tracked_unit_id,
                        'lent' => Wire::decimal($row->lent), 'remaining' => Wire::decimal($row->remaining_at_cutoff),
                    ])->all(),
        ];
    }

    private function scope(?string $place): array
    {
        if ($place !== null) {
            $this->access->visiblePlace($place);
        }

        return array_values(array_filter($this->access->descendants($place), fn ($id) => $this->access->mode('read', $id) === 'direct'));
    }

    private function foldCutoff(?string $asOf): ?string
    {
        if ($asOf !== null) {
            return $asOf;
        }

        return $this->store->table('event')->where('effective_at', '>', $this->now)->exists() ? $this->now : null;
    }

    private function stock(array $places, ?string $cutoff): Builder
    {
        $stock = $this->store->table('holding as h')->whereIn('h.place_id', $places);
        if ($cutoff === null) {
            return $stock->selectRaw('h.*, h.qty AS quantity')->where('h.qty', '>', 0);
        }

        return $stock->joinLateral(
            $this->store->table('stock_delta as d')->whereColumn('d.holding_id', 'h.id')
                ->where('d.effective_at', '<=', $cutoff)->selectRaw('sum(d.qty) AS quantity'),
            'fold',
        )->where('fold.quantity', '>', 0)->selectRaw('h.*, fold.quantity');
    }

    public function balances(array $filter): array
    {
        $this->access->visibleTraceItem($filter['itemId']);
        $places = $this->scope($filter['placeId']);
        $item = $this->store->table('item')->where('id', $filter['itemId'])->first();
        $cutoff = $this->foldCutoff($filter['asOf']);
        $physical = $this->store->db->query()->fromSub($this->stock($places, $cutoff)->where('h.item_id', $item->id), 'stock')
            ->selectRaw('condition, sum(quantity) AS qty')->groupBy('condition')->pluck('qty', 'condition')->all();
        $loans = $this->store->loan()->whereIn('la.source_place_id', $places)->where('a.item_id', $item->id);
        if ($cutoff === null) {
            $outstanding = $loans->sum('la.remaining');
        } else {
            $outstanding = $this->store->table('loan_delta as d')->join('event as e', 'e.id', '=', 'd.event_id')
                ->where('e.effective_at', '<=', $cutoff)
                ->whereIn('d.loan_allocation_id', $loans->select('la.id'))->sum('d.qty');
        }
        $fit = BigDecimal::of($physical['fit'] ?? 0);
        $damaged = BigDecimal::of($physical['damaged'] ?? 0);
        $onHand = $fit->plus($damaged);

        return [
            'itemId' => $item->id, 'baseUnit' => $item->base_unit, 'fit' => Wire::decimal($fit),
            'damaged' => Wire::decimal($damaged), 'onHand' => Wire::decimal($onHand),
            'outstanding' => Wire::decimal($outstanding), 'accounted' => Wire::decimal($onHand->plus($outstanding)),
        ];
    }

    public function browse(array $filter, int $limit, ?string $cursor, bool $fefo): array
    {
        $places = $this->filterScope($filter);

        return $this->browsePlaces($filter, $places, $limit, $cursor, $fefo);
    }

    public function filterScope(array $filter): array
    {
        $places = $this->scope($filter['placeId']);
        if ($filter['itemId'] !== null) {
            $this->access->visibleItem($filter['itemId']);
        }
        foreach (['lotId' => 'lot', 'unitId' => 'tracked_unit'] as $name => $table) {
            if ($filter[$name] !== null) {
                $trace = $this->store->table($table)->where('id', $filter[$name])->first();
                ApiError::require($trace !== null, 'NOT_FOUND');
                $this->access->visibleTraceItem($trace->item_id, $name === 'unitId' ? $trace->id : null);
            }
        }

        return $places;
    }

    public function browsePlaces(array $filter, array $places, ?int $limit = null, ?string $cursor = null, bool $fefo = false): array
    {
        $stock = $this->stock($places, $this->foldCutoff($filter['asOf']));
        foreach (['itemId' => 'item_id', 'lotId' => 'lot_id', 'unitId' => 'tracked_unit_id', 'condition' => 'condition'] as $name => $column) {
            if ($filter[$name] !== null) {
                $stock->where('h.'.$column, $filter[$name]);
            }
        }
        $date = Wire::siteDate($filter['asOf'] ?? $this->now);
        $rows = $this->store->db->query()->fromSub($stock, 'h')
            ->join('item as i', 'i.id', '=', 'h.item_id')
            ->join('item_code as c', static fn ($j) => $j->on('c.item_id', 'i.id')->where('c.canonical', true))
            ->leftJoinLateral($this->store->table('lot_revision as r')->whereColumn('r.lot_id', 'h.lot_id')
                ->orderByDesc('r.revision')->limit(1), 'r')
            ->select('h.*', 'i.name', 'i.base_unit', 'c.code', 'r.expiry_first', 'r.expiry_last');
        if ($filter['q'] !== null) {
            $pattern = '%'.strtr($filter['q'], ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%';
            $rows->where(function ($query) use ($pattern) {
                $query->whereRaw('lower(i.name COLLATE "C") LIKE ?', [$pattern])
                    ->orWhereExists($this->store->table('item_code as s')->whereColumn('s.item_id', 'i.id')
                        ->whereRaw('lower(s.code) LIKE ?', [$pattern]));
            });
        }
        $expiry = "CASE WHEN h.lot_id IS NULL THEN 'none' WHEN r.expiry_last IS NULL THEN 'unknown'
                     WHEN ?::date > r.expiry_last THEN 'expired'
                     WHEN ?::date > r.expiry_first AND r.expiry_last <> r.expiry_first THEN 'uncertain' ELSE 'valid' END";
        if ($filter['expiry'] !== null) {
            $rows->whereRaw('('.$expiry.') = ?', [$date, $date, $filter['expiry']]);
        }
        if ($fefo) {
            $rows->whereNotNull('h.lot_id')->where('h.condition', 'fit')
                ->whereRaw('(r.expiry_last IS NULL OR r.expiry_last >= ?::date)', [$date])
                ->orderByRaw('r.expiry_last NULLS LAST, r.expiry_first NULLS LAST, h.lot_id, h.place_id, h.id');

            return ['rows' => $rows->get()->map(fn ($row) => $this->pageRow($row, $date))->all()];
        }

        if ($cursor !== null) {
            [$place, $item, $condition, $lot, $unit, $holding] = $this->decodeCursor($cursor, $filter);
            $nil = '00000000-0000-0000-0000-000000000000';
            $rows->whereRaw('ROW(h.place_id, h.item_id, h.condition COLLATE "C", h.lot_id IS NOT NULL, coalesce(h.lot_id, ?::uuid),
                 h.tracked_unit_id IS NOT NULL, coalesce(h.tracked_unit_id, ?::uuid), h.id)
                 > ROW(?::uuid, ?::uuid, ?::text, ?::boolean, ?::uuid, ?::boolean, ?::uuid, ?::bigint)',
                [$nil, $nil, $place, $item, $condition, $lot !== null, $lot ?? $nil, $unit !== null, $unit ?? $nil, $holding]);
        }
        $rows->orderByRaw('h.place_id, h.item_id, h.condition COLLATE "C", h.lot_id NULLS FIRST, h.tracked_unit_id NULLS FIRST, h.id');
        if ($limit === null) {
            return ['rows' => $rows->get()->map(fn ($row) => $this->pageRow($row, $date))->all()];
        }
        $page = $rows->limit($limit + 1)->get();
        $last = $page->count() > $limit ? $page[$limit - 1] : null;

        return [
            'rows' => $page->take($limit)->map(fn ($row) => $this->pageRow($row, $date))->all(),
            'nextCursor' => $last === null ? null : $this->encodeCursor([...Wire::keyTuple(Store::key($last)), (string) $last->id], $filter),
        ];
    }

    private function pageRow(stdClass $row, string $date): array
    {
        return Store::key($row) + [
            'holdingId' => (string) $row->id, 'qty' => Wire::decimal($row->quantity), 'baseUnit' => $row->base_unit,
            'itemCode' => $row->code, 'itemName' => $row->name,
            'expiry' => self::expiry($row->expiry_first, $row->expiry_last, $date, $row->lot_id !== null),
        ];
    }

    private function encodeCursor(array $key, array $filter): string
    {
        $payload = Wire::canonical(['actor' => $this->access->actor, 'filter' => Wire::digest($filter), 'key' => $key, 'v' => 1]);

        return Wire::base64url($payload).'.'.Wire::base64url($this->signCursor($payload));
    }

    private function decodeCursor(string $cursor, array $filter): array
    {
        $parts = explode('.', $cursor, 3);
        $payload = Wire::decode64($parts[0]);
        $mac = Wire::decode64($parts[1] ?? '');
        ApiError::require(count($parts) === 2 && $payload !== null && $mac !== null
            && hash_equals($this->signCursor($payload), $mac), 'INVALID_FIELD', '/cursor');
        try {
            $value = Wire::parse($payload);
            $key = $value->key ?? null;
            ApiError::require(is_array($key) && count($key) === 6, 'INVALID_FIELD');
            foreach (['uuid', 'uuid', 'fit|damaged', '?uuid', '?uuid', 'event'] as $index => $rule) {
                Wire::normalize($key[$index], $rule);
            }
            ApiError::require(hash_equals($cursor, $this->encodeCursor($key, $filter)), 'INVALID_FIELD');

            return $key;
        } catch (ApiError) {
            throw new ApiError('INVALID_FIELD', '/cursor');
        }
    }

    private function signCursor(string $payload): string
    {
        $key = config('kufang.cursor_key');
        if (! is_string($key) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new \LogicException('Configure the 32-byte cursor key');
        }

        return hash_hmac('sha256', $payload, hex2bin($key), true);
    }

    public function losses(string $place, ?string $asOf): array
    {
        $places = $this->scope($place);
        $cutoff = $asOf ?? $this->now;
        $loan = $this->store->table('loan_delta as d')
            ->join('loan_allocation as la', 'la.id', '=', 'd.loan_allocation_id')
            ->join('allocation as a', static fn ($j) => $j->on('a.event_id', 'd.event_id')->on('a.line_no', 'd.line_no')->on('a.allocation_no', 'd.allocation_no'))
            ->where('d.outcome', 'lost')->whereIn('la.source_place_id', $places)
            ->selectRaw("d.event_id, d.line_no, d.allocation_no, la.source_place_id AS origin, a.item_id, a.lot_id, a.tracked_unit_id, -d.qty AS quantity, 'loan' AS kind");
        $physical = $this->store->table('stock_delta as d')
            ->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->join('event_line as l', static fn ($j) => $j->on('l.event_id', 'd.event_id')->on('l.line_no', 'd.line_no'))
            ->join('event as source', 'source.id', '=', 'd.event_id')
            ->where('source.kind', 'issue')->where('l.purpose', 'loss')->whereIn('h.place_id', $places)
            ->selectRaw("d.event_id, d.line_no, d.allocation_no, h.place_id AS origin, h.item_id, h.lot_id, h.tracked_unit_id, -d.qty AS quantity, 'physical' AS kind");
        $rows = $this->store->db->query()->fromSub($loan->unionAll($physical), 'loss')
            ->join('event as e', 'e.id', '=', 'loss.event_id')->where('e.effective_at', '<=', $cutoff)
            ->whereNotExists($this->store->table('event as reversal')->whereColumn('reversal.original_id', 'e.id')
                ->where('reversal.kind', 'reverse')->where('reversal.effective_at', '<=', $cutoff))
            ->orderBy('e.effective_at')->orderBy('e.id')->orderBy('loss.line_no')->orderBy('loss.allocation_no')
            ->select('loss.*')->get();

        return ['rows' => $rows->map(static fn ($row) => [
            'eventId' => (string) $row->event_id, 'lineNo' => $row->line_no, 'allocationNo' => $row->allocation_no,
            'origin' => $row->origin, 'itemId' => $row->item_id, 'lotId' => $row->lot_id, 'unitId' => $row->tracked_unit_id,
            'qty' => Wire::decimal($row->quantity), 'kind' => $row->kind,
        ])->all()];
    }
}
