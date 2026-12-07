<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Media\Media;
use App\Domain\People\Attribution;
use App\Domain\People\PostingContacts;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use stdClass;

final class Posting
{
    public readonly Ledger $ledger;

    /**
     * @param  array<string, array<string, int>>  $damageIndices
     * @param  array<string, int>  $evidenceIndices
     * @param  array<string, stdClass>  $locks
     * @param  array<array-key, mixed>  $pin
     */
    public function __construct(
        private readonly Store $store,
        private readonly Access $access,
        private readonly array $locks,
        public readonly string $now,
        array $damageIndices = [],
        private readonly array $evidenceIndices = [],
        private readonly ?string $reviewer = null,
        private readonly ?array $pin = null,
        private readonly bool $proposal = false,
    ) {
        $this->ledger = new Ledger($store, $access, $damageIndices);
    }

    /** @param list<string> $places */
    public function live(array $places, bool $provenance = false): void
    {
        foreach ($places as $id) {
            $place = $this->locks[$id];
            $eligible = $place->storable || ($provenance && $place->kind === 'room');
            ApiError::require($eligible && $this->active($id), 'PLACE_INELIGIBLE');
            $room = $this->locks[$place->room_id] ?? null;
            ApiError::require($room !== null && $room->phase === 'live', 'ROOM_PHASE');
        }
    }

    public function active(string $place): bool
    {
        foreach ($this->access->path($place) as $id) {
            if ($this->locks[$id]->retired) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function time(?string $supplied, array $places, bool $checkBackdate = true): array
    {
        if ($this->pin !== null) {
            $this->authorizeBackdate($supplied, $places);
            ApiError::require($this->pin['effectiveAt'] <= $this->now, 'INVALID_TIME');

            return [$this->pin['effectiveAt'], $this->pin['explicitBackdate']];
        }
        if ($supplied === null) {
            return [$this->now, false];
        }
        $max = (new DateTimeImmutable($this->now))->modify('+5 minutes')->format(Wire::INSTANT);
        ApiError::require($supplied <= $max, 'INVALID_TIME');

        return [$this->appliedCutoff($supplied), $checkBackdate
            ? $this->authorizeBackdate($supplied, $places) : $supplied < $this->now];
    }

    public function appliedCutoff(?string $supplied): string
    {
        return min($supplied ?? $this->now, $this->now);
    }

    /** @param list<string> $places */
    public function authorizeBackdate(?string $supplied, array $places): bool
    {
        $backdate = $this->pin['explicitBackdate'] ?? ($supplied !== null && $supplied < $this->now);
        if ($backdate) {
            $this->access->action('backdate', $places);
        }

        return $backdate;
    }

    /** @param list<string> $places */
    public function boundary(array $places, string $effective, ?stdClass $original = null): void
    {
        $boundary = $this->store->table('count_scope as s')->join('count_session as c', 'c.id', '=', 's.count_id')
            ->join('event as e', 'e.id', '=', 'c.event_id')->whereIn('s.place_id', $places)
            ->orderByDesc('e.effective_at')->orderByDesc('e.id')->first(['e.id', 'e.effective_at']);
        if ($boundary !== null) {
            $time = Wire::instant($boundary->effective_at);
            ApiError::require($effective >= $time && ($original === null
                || [Wire::instant($original->effective_at), $original->id] > [$time, $boundary->id]), 'COUNT_BOUNDARY');
        }
    }

    /**
     * @param  array<array-key, mixed>  $expired
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private function event(string $kind, string $effective, array $input, ?string $original, array $expired = []): array
    {
        return [
            'kind' => $kind, 'effective_at' => $effective, 'recorded_at' => $this->now,
            'approver_id' => $this->reviewer,
            'note' => $input['note'] ?? null, 'reason' => $input['reason'] ?? null, 'original_id' => $original,
            'donor_id' => $input['donorId'] ?? null, 'declared_value' => $input['declared']['amount'] ?? null,
            'currency' => $input['declared']['currency'] ?? null,
            'context' => Wire::canonical((object) array_filter([
                'expiredLotIds' => $expired,
                'replacesCorrectionId' => $input['replacesCorrectionId'] ?? null,
            ])),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $places
     */
    public function authorizeBasic(string $kind, array $input, array $places): void
    {
        $purpose = $input['purpose'] ?? $kind;
        $operation = self::operation($kind, $purpose);
        $this->access->action($operation, $places, ($this->proposal || $this->pin !== null) && in_array($operation, ['adjust', 'dispose'], true));
        if (($input['evidence'] ?? []) !== []) {
            foreach ($places as $place) {
                ApiError::require($this->access->mode('attach', $place) === 'direct', 'FORBIDDEN');
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $places
     */
    public function basic(string $kind, array $input, array $places): string
    {
        $this->authorizeBasic($kind, $input, $places);
        $this->live($places);
        [$effective] = $this->time($input['effectiveAt'], $places);
        $this->boundary($places, $effective);
        $snapshots = $this->basicReferences($kind, $input, $places);
        $lines = $this->basicLines($kind, $input, $effective);
        $expired = $this->checkExpiry($lines, $kind, $effective);
        $id = $this->ledger->publish(
            $this->event($kind, $effective, $input, null, $expired), $places, $lines, $this->locks,
            ['input' => $input], $kind === 'checkout' ? $input : null,
        );
        (new Attribution($this->store, $this->access))->save($id, $snapshots);
        (new Media($this->store))->attach($input['evidence'] ?? [], $id, $this->access, $this->now, $this->evidenceIndices);

        return $id;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function basicReferences(string $kind, array $input, array $places): array
    {
        (new PostingContacts($this->store))->check($kind === 'checkout' ? $input['memberId'] : null, $input['donorId'] ?? null);
        $snapshots = (new Attribution($this->store, $this->access))->snapshots($input, $places);
        $this->replacement($input);

        return $snapshots;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  (callable(stdClass, array<array-key, mixed>, string): void)|null  $subset
     * @return array<array-key, mixed>
     */
    public function basicLines(string $kind, array $input, string $effective, ?callable $subset = null): array
    {
        ApiError::require($input['lines'] !== [], 'INVALID_FIELD', '/lines');
        $lines = $kind === 'settle' ? $this->settlements($input['lines'], $effective)
            : $this->operations($kind, $input['purpose'] ?? $kind, $input['lines'], $subset);
        $this->ledger->validateDamageAmounts($lines, $kind);

        return $lines;
    }

    /** @param array<array-key,mixed> $input */
    public function declareOpening(array $input): string
    {
        $place = $input['placeId'];
        $itemId = $input['itemId'];
        $this->access->action('open_stock', [$place]);
        $this->live([$place]);
        [$effective] = $this->time($input['effectiveAt'], [$place]);
        $this->boundary([$place], $effective);
        $this->requireFirstStock($itemId, $place);
        $item = $this->item($itemId, true);
        try {
            $lines = $this->operations('opening_declaration', 'opening_declaration', [[
                'itemId' => $itemId, 'to' => $place, 'entryUnit' => $item->base_unit, 'qty' => $input['qty'],
                'condition' => $input['condition'], 'allocations' => $input['allocations'],
            ]]);
        } catch (ApiError $error) {
            $field = $error->field;
            if ($field !== null && str_starts_with($field, '/lines/0/')) {
                $field = substr($field, strlen('/lines/0'));
            }
            throw new ApiError($error->error, $field);
        }
        $event = $this->ledger->publish($this->event('opening_declaration', $effective, $input, null), [$place],
            $lines, $this->locks, ['input' => $input]);
        $this->store->table('opening_declaration')->insert(['event_id' => $event, 'item_id' => $itemId, 'place_id' => $place]);

        return $event;
    }

    private function requireFirstStock(string $item, string $place): void
    {
        $liveEffects = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->join('event as e', 'e.id', '=', 'd.event_id')
            ->where(['h.item_id' => $item, 'h.place_id' => $place])
            ->where('e.kind', '<>', 'reverse')
            ->whereNotExists($this->store->table('event as inverse')->whereColumn('inverse.original_id', 'e.id')->where('inverse.kind', 'reverse'));
        $openLoan = $this->store->loan()->where(['a.item_id' => $item, 'la.source_place_id' => $place])->where('la.remaining', '>', 0);
        ApiError::require(! $liveEffects->exists() && ! $openLoan->exists(), 'REFERENCE_IN_USE');
    }

    public static function operation(string $kind, string $purpose): string
    {
        return match ($kind) {
            'checkout' => 'lend',
            'opening_declaration' => 'open_stock',
            'issue' => match ($purpose) {
                'dispose' => 'dispose',
                'loss' => 'adjust',
                default => 'issue',
            },
            'custody_recovery' => 'recover_custody',
            'correction', 'provenance', 'reverse' => 'correct',
            'opening' => 'commission',
            default => $kind,
        };
    }

    /** @param array<array-key, mixed> $input */
    private function replacement(array $input): void
    {
        if ($input['replacesCorrectionId'] === null) {
            return;
        }
        $event = $this->store->table('event')->where('id', $input['replacesCorrectionId'])->first();
        ApiError::require($event !== null && in_array($event->kind, ['reverse', 'correction', 'provenance'], true), 'DEPENDENCY');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private function operations(string $kind, string $purpose, array $input, ?callable $subset = null): array
    {
        $converted = [];
        foreach (array_chunk($input, 250, true) as $batch) {
            $items = $this->lineConversions($batch);
            foreach ($batch as $index => $line) {
                $path = '/lines/'.$index;
                $item = $items[$index] ?? null;
                ApiError::require($item !== null, 'NOT_FOUND');
                ApiError::require($item->entry_factor !== null && $item->entry_scale !== null, 'UNREPRESENTABLE_QTY', $path.'/entryUnit');
                $entered = self::quantity($line['qty'], $item->entry_scale, $path.'/qty');
                $base = self::quantity($entered->multipliedBy($item->entry_factor), $item->quantity_scale, $path.'/qty');
                $converted[] = [$line, $path, $item, $entered, $item->entry_factor, $base];
            }
        }
        foreach ($converted as [, $path, $item]) {
            ApiError::require(! $item->retired, 'DEPENDENCY', $path.'/itemId');
        }

        $lines = [];
        $loanIds = [];
        foreach ($converted as [$line, $path, $item, $entered, $factor, $base]) {
            $result = $this->line($item, $purpose, $path, $line['entryUnit'], Wire::decimal($entered), Wire::decimal($factor), Wire::decimal($base), $line['confirmExpired'] ?? false);
            $distinct = [];
            $total = BigDecimal::zero();
            if ($kind === 'checkout') {
                ApiError::require(count($line['loanAllocationIds']) === count($line['allocations']), 'ALLOCATION_MISMATCH', $path.'/loanAllocationIds');
            }
            foreach ($line['allocations'] as $idx => $allocation) {
                $allocationPath = $path.'/allocations/'.$idx;
                $trace = $allocation['lotId'] ?? $allocation['unitId'] ?? '';
                ApiError::require(! isset($distinct[$trace]), 'ALLOCATION_MISMATCH', $allocationPath);
                $distinct[$trace] = true;
                if ($subset !== null) {
                    $subset($item, $allocation, $allocationPath);
                }
                $a = $this->allocation($item, $allocation, $allocationPath);
                $total = $total->plus($a['qty']);
                $condition = $line['condition'] ?? ($kind === 'repair' ? 'damaged' : 'fit');
                ApiError::require($purpose !== 'distribution' || $condition === 'fit', 'ALLOCATION_MISMATCH', $path.'/condition');
                $destinationCondition = match ($kind) {
                    'damage' => 'damaged',
                    'repair' => 'fit',
                    default => $condition,
                };
                if (isset($line['from'])) {
                    $from = Ledger::key($line['from'], $item->id, $a['lotId'], $a['unitId'], $condition);
                    $a['legs'][] = Ledger::leg($from, BigDecimal::of($a['qty'])->negated(), $allocation['damageFrom'], $allocationPath.'/damageFrom');
                } else {
                    ApiError::require($allocation['damageFrom'] === [], 'ALLOCATION_MISMATCH', $allocationPath.'/damageFrom');
                }
                if (isset($line['to'])) {
                    $to = Ledger::key($line['to'], $item->id, $a['lotId'], $a['unitId'], $destinationCondition);
                    ApiError::require(! isset($from) || $from !== $to, 'ALLOCATION_MISMATCH', $path.'/to');
                    $a['legs'][] = Ledger::leg($to, $a['qty']);
                }
                unset($from);
                if ($kind === 'checkout') {
                    $id = $line['loanAllocationIds'][$idx];
                    ApiError::require(! isset($loanIds[$id]) && ! $this->store->table('loan_allocation')->where('id', $id)->exists(), 'IDENTITY_CONFLICT');
                    $loanIds[$id] = true;
                    $a['loan'] = ['id' => $id, 'origin' => $line['from'], 'outcome' => 'checkout', 'qty' => $a['qty']];
                }
                $result['allocations'][] = $a;
            }
            ApiError::require($total->isEqualTo($base), 'ALLOCATION_MISMATCH', $path.'/allocations');
            $lines[] = $result;
        }

        return $lines;
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<int, stdClass>
     */
    private function lineConversions(array $lines): array
    {
        $requested = [];
        foreach ($lines as $index => $line) {
            $requested[] = ['ordinal' => $index, 'item_id' => $line['itemId'], 'entry_unit' => $line['entryUnit']];
        }
        $rows = $this->store->db->select(
            "SELECT r.ordinal, i.*, base.quantity_scale, entry.quantity_scale AS entry_scale,
                   CASE WHEN i.base_unit = r.entry_unit THEN '1' ELSE c.factor::text END AS entry_factor
            FROM jsonb_to_recordset(?::jsonb) AS r(ordinal integer, item_id uuid, entry_unit text)
            JOIN item i ON i.id = r.item_id
            JOIN unit base ON base.code = i.base_unit
            LEFT JOIN unit entry ON entry.code = r.entry_unit
            LEFT JOIN conversion c ON c.item_id = i.id AND c.entry_unit = r.entry_unit",
            [json_encode($requested, JSON_THROW_ON_ERROR)],
        );

        return array_column($rows, null, 'ordinal');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private function settlements(array $input, string $effective): array
    {
        $lines = [];
        $prior = [];
        foreach ($input as $index => $entry) {
            $path = '/lines/'.$index;
            $loan = $this->store->loan()->where('la.id', $entry['loanAllocationId'])->first();
            ApiError::require($loan !== null && $entry['memberId'] === $loan->member_id
                && $entry['lotId'] === $loan->lot_id && $entry['unitId'] === $loan->tracked_unit_id, 'DEPENDENCY', $path);
            ApiError::require(($entry['outcome'] === 'lost') === ($entry['to'] === null), 'ALLOCATION_MISMATCH', $path.'/to');
            $item = $this->item($loan->item_id, true);
            $allocation = $this->allocation($item, $entry, $path);
            $qty = $allocation['qty'];
            $allocation['loan'] = ['id' => $loan->id, 'outcome' => $entry['outcome'], 'qty' => Wire::decimal(BigDecimal::of($qty)->negated())];
            if ($entry['to'] !== null) {
                $key = Ledger::key($entry['to'], $item->id, $entry['lotId'], $entry['unitId'], $entry['outcome'] === 'damaged' ? 'damaged' : 'fit');
                $allocation['legs'][] = Ledger::leg($key, $qty);
            }
            $line = $this->line($item, $entry['outcome'], $path, $item->base_unit, $qty, '1', $qty);
            $line['allocations'][] = $allocation;
            $lines[] = $line;
            $prior[] = [$loan, $qty, $path];
        }
        $remaining = [];
        foreach ($prior as [$loan, $qty, $path]) {
            ApiError::require($effective >= Wire::instant($loan->effective_at), 'LOAN_CHRONOLOGY', $path);
            $remaining[$loan->id] = ($remaining[$loan->id] ?? BigDecimal::of($loan->remaining))->minus($qty);
            ApiError::require(! $remaining[$loan->id]->isNegative(), 'LOAN_REMAINDER', $path);
        }

        return $lines;
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<array-key, mixed>
     */
    public function checkExpiry(array $lines, string $kind, string $effective, bool $includeIssues = false): array
    {
        $lots = [];
        foreach ($lines as $line) {
            foreach ($line['allocations'] as $allocation) {
                $lot = $allocation['lot'];
                if ($lot !== null && $lot->expiry_last !== null && Wire::siteDate($effective) > $lot->expiry_last) {
                    if ($kind === 'receipt' || ($includeIssues && $line['purpose'] === 'distribution')) {
                        $lots[$allocation['lotId']] = true;
                    }
                    if ($line['purpose'] === 'distribution') {
                        ApiError::require($line['confirmExpired'], 'EXPIRED_CONFIRMATION_REQUIRED', $line['pointer'].'/confirmExpired');
                    }
                }
            }
        }
        $ids = array_keys($lots);
        sort($ids, SORT_STRING);

        return $ids;
    }

    public function item(string $id, bool $existing = false): stdClass
    {
        $item = $this->store->table('item as i')->join('unit as u', 'u.code', '=', 'i.base_unit')
            ->where('i.id', $id)->first(['i.*', 'u.quantity_scale']);
        ApiError::require($item !== null, 'NOT_FOUND');
        ApiError::require($existing || ! $item->retired, 'PLACE_INELIGIBLE');

        return $item;
    }

    public static function quantity(BigDecimal|string $qty, int $scale, ?string $path = null): BigDecimal
    {
        $decimal = BigDecimal::of(Wire::decimal($qty));
        ApiError::require($decimal->getScale() <= $scale && $decimal->abs()->isLessThan('1000000000000000'), 'UNREPRESENTABLE_QTY', $path);

        return $decimal;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public function allocation(stdClass $item, array $input, string $path, bool $zero = false): array
    {
        $lotId = $input['lotId'];
        $unitId = $input['unitId'];
        $lot = $lotId === null ? null : $this->store->lot($lotId);
        $unit = $unitId === null ? null : $this->store->table('tracked_unit')->where('id', $unitId)->first();
        self::checkAllocation($item, $input, $lot, $unit, $path, $zero);

        return [
            'lotId' => $lotId, 'lotRevision' => $lot->revision ?? null, 'lot' => $lot,
            'unitId' => $unitId, 'qty' => Wire::decimal($input['qty']), 'legs' => [], 'loan' => null,
        ];
    }

    /** @param array<array-key, mixed> $input */
    public static function checkAllocation(stdClass $item, array $input, ?stdClass $lot, ?stdClass $unit, string $path, bool $zero = false): void
    {
        $qty = self::quantity($input['qty'], $item->quantity_scale, $path.'/qty');
        $valid = match ($item->tracking) {
            'none' => $input['lotId'] === null && $input['unitId'] === null,
            'lot' => $input['unitId'] === null && $lot !== null && $lot->item_id === $item->id,
            'serial' => $input['lotId'] === null && $unit !== null && $unit->item_id === $item->id
                && ($qty->isEqualTo(1) || ($zero && $qty->isZero())),
            default => false,
        };
        ApiError::require($valid, 'ALLOCATION_MISMATCH', $path);
    }

    /** @return array<array-key, mixed> */
    private function line(stdClass $item, string $purpose, string $path, string $entry, string $entered, string $factor, string $base, bool $confirm = false): array
    {
        return [
            'itemId' => $item->id, 'purpose' => $purpose, 'pointer' => $path, 'entryUnit' => $entry,
            'entered' => $entered, 'factor' => $factor, 'base' => $base, 'confirmExpired' => $confirm, 'allocations' => [],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $damage
     * @param  array<array-key, mixed>  $key
     * @return array<array-key, mixed>
     */
    public function adjustment(array $key, BigDecimal $delta, array $damage, string $kind, string $path): array
    {
        $item = $this->item($key['itemId'], $delta->isNegative() || in_array($kind, ['correction', 'custody_recovery'], true));
        $qty = Wire::decimal($delta->abs());
        $allocation = $this->allocation($item, $key + ['qty' => $qty], $path);
        $allocation['legs'][] = Ledger::leg($key, $delta, $damage, $kind === 'correction' ? $path.'/damageFrom' : null);
        $line = $this->line($item, $kind, $path, $item->base_unit, $qty, '1', $qty);
        $line['allocations'][] = $allocation;

        return $line;
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @param  list<string>  $places
     * @param  array<array-key, mixed>  $session
     */
    public function count(array $session, array $places, array $lines): string
    {
        $this->ledger->validateDamageAmounts($lines, 'count');

        return $this->ledger->publish($this->event('count', $session['observedAt'], [], null), $places, $lines,
            $this->locks, ['countId' => $session['id'], 'reviewDigest' => $session['reviewDigest']]);
    }

    /**
     * @param  array<array-key, mixed>  $evidence
     * @param  array<array-key, mixed>  $lines
     * @param  list<string>  $places
     */
    public function opening(array $places, array $lines, array $evidence): string
    {
        $this->ledger->validateDamageAmounts($lines, 'opening');

        return $this->ledger->publish($this->event('opening', $this->now, [], null), $places ?: [$evidence['room_id']], $lines,
            $this->locks, ['roomId' => $evidence['room_id']], opening: $evidence);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, int>  $submittedIndices
     */
    public function correction(string $id, array $input, array $submittedIndices): string
    {
        $original = $this->store->table('event')->where('id', $id)->first();
        $places = $this->access->eventScope($id);
        ApiError::require($places !== [], 'NOT_FOUND');
        $kind = match ($input['mode']) {
            'adjust' => 'correction',
            'reverse' => 'reverse',
            'provenance' => 'provenance',
            default => throw new ApiError('INVALID_FIELD', '/mode'),
        };
        if ($kind !== 'provenance') {
            ApiError::require(! $this->store->table('event')->where('original_id', $id)->whereIn('kind', ['reverse', 'correction'])->exists(), 'ALREADY_COMPENSATED');
        }
        $this->access->action('correct', $places);
        $isCount = $original->kind === 'count';
        if ($isCount) {
            $this->access->action('count', $places);
        } else {
            if ($kind === 'correction' || ($kind === 'reverse' && $this->store->table('stock_delta')->where('event_id', $id)->exists())) {
                $this->access->action('adjust', $places, $this->proposal || $this->pin !== null);
            }
            if ($kind === 'reverse') {
                foreach ($this->store->table('event_line')->where('event_id', $id)->distinct()->pluck('purpose') as $purpose) {
                    $operation = self::operation($original->kind, $purpose);
                    $this->access->action($operation, $places, ($this->proposal || $this->pin !== null) && in_array($operation, ['adjust', 'dispose'], true));
                }
            }
        }
        $this->live($places, provenance: $kind === 'provenance');
        [$effective] = $this->time($input['effectiveAt'], $places);
        $this->boundary($places, $effective, $kind === 'reverse' && ! $isCount ? $original : null);
        ApiError::require(! $isCount, 'DEPENDENCY');
        ApiError::require($input['replacesCorrectionId'] === null, 'INVALID_FIELD', '/replacesCorrectionId');
        ApiError::require(($kind === 'correction') === ($input['adjustments'] !== []), 'INVALID_FIELD', '/adjustments');
        $lines = [];
        if ($kind === 'reverse') {
            ApiError::require(! in_array($original->kind, ['opening', 'reverse', 'provenance'], true), 'DEPENDENCY');
            ApiError::require($effective >= Wire::instant($original->effective_at), 'DEPENDENCY');
            $lines = $this->reverse($id);
        } elseif ($kind === 'correction') {
            foreach ($input['adjustments'] as $adjustment) {
                $key = $adjustment['key'];
                ApiError::require(in_array($key['placeId'], $places, true), 'DEPENDENCY');
                $index = $submittedIndices[Wire::canonical($key)];
                $lines[] = $this->adjustment($key, BigDecimal::of($adjustment['delta']), $adjustment['damageFrom'], 'correction', '/adjustments/'.$index);
            }
        }

        $this->ledger->validateDamageAmounts($lines, $kind);

        return $this->ledger->publish($this->event($kind, $effective, $input, $id), $places, $lines, $this->locks, ['input' => $input]);
    }

    /** @return array<array-key, mixed> */
    private function reverse(string $id): array
    {
        $lines = [];
        foreach ($this->store->table('event_line')->where('event_id', $id)->orderBy('line_no')->get() as $source) {
            $line = $this->line((object) ['id' => $source->item_id], $source->purpose, '', $source->entry_unit,
                $source->entered_qty, $source->factor, $source->base_qty, $source->expiry_confirmed);
            foreach ($this->store->table('allocation')->where('event_id', $id)->where('line_no', $source->line_no)->orderBy('allocation_no')->get() as $a) {
                $coordinate = ['event_id' => $id, 'line_no' => $source->line_no, 'allocation_no' => $a->allocation_no];
                $allocation = ['lotId' => $a->lot_id, 'lotRevision' => $a->lot_revision, 'unitId' => $a->tracked_unit_id,
                    'qty' => $a->qty, 'legs' => [], 'loan' => null];
                foreach ($this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
                    ->where('d.event_id', $id)->where('d.line_no', $source->line_no)->where('d.allocation_no', $a->allocation_no)
                    ->orderBy('d.id')->get(['d.*', 'h.item_id', 'h.place_id', 'h.condition', 'h.lot_id', 'h.tracked_unit_id']) as $delta) {
                    $qty = BigDecimal::of($delta->qty)->negated();
                    $use = [];
                    if ($delta->condition === 'damaged') {
                        if ($qty->isNegative()) {
                            $use[] = ['deltaId' => (string) $delta->id, 'qty' => Wire::decimal($qty->negated())];
                        } else {
                            foreach ($this->store->table('damage_use')->where('effect_id', $delta->id)->orderBy('arrival_id')->get() as $original) {
                                $use[] = ['deltaId' => (string) $original->arrival_id, 'qty' => Wire::decimal(BigDecimal::of($original->qty)->negated()), 'undoOf' => $delta->id];
                            }
                        }
                    }
                    $allocation['legs'][] = Ledger::leg(Store::key($delta), $qty, $use);
                }
                $loan = $this->store->table('loan_delta')->where($coordinate)->first();
                if ($loan !== null) {
                    if ($loan->outcome === 'checkout') {
                        $subject = $this->store->loan()->where('la.id', $loan->loan_allocation_id)->first();
                        ApiError::require(BigDecimal::of($subject->remaining)->isEqualTo($subject->lent), 'DEPENDENCY');
                    }
                    $allocation['loan'] = ['id' => $loan->loan_allocation_id, 'outcome' => 'reverse',
                        'qty' => Wire::decimal(BigDecimal::of($loan->qty)->negated())];
                }
                $line['allocations'][] = $allocation;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /** @param array<array-key, mixed> $input */
    public function recover(array $input): string
    {
        $unit = $input['unitId'];
        $source = $input['sourceEventId'];
        $sourceEvent = $this->store->table('event')->where('id', $source)->first();
        $priorRecovery = $this->store->reversedRecovery($source, $unit);
        $loan = $input['loanAllocationId'] === null ? null : $this->store->loan()->where('la.id', $input['loanAllocationId'])->first();
        $physicalOrigin = null;
        if ($sourceEvent->kind === 'issue') {
            $physicalOrigin = $this->store->physicalLossOrigin($source, $unit);
        }
        $origin = $priorRecovery->origin_id ?? $loan->source_place_id ?? $physicalOrigin;
        $places = $origin === null || $origin === $input['to'] ? [$input['to']] : [$origin, $input['to']];
        sort($places, SORT_STRING);
        $this->access->action('recover_custody', $places);
        $this->live($places);
        [$effective] = $this->time($input['effectiveAt'], $places);
        $this->boundary($places, $effective);

        $last = $this->store->table('allocation as a')->join('event as e', 'e.id', '=', 'a.event_id')
            ->where('a.tracked_unit_id', $unit)->orderByDesc('e.effective_at')->orderByDesc('e.id')->first(['e.*', 'a.item_id']);
        ApiError::require($origin !== null && $last !== null && (string) $last->id === $source
            && ! $this->store->table('custody_recovery')->where('source_event_id', $source)->where('tracked_unit_id', $unit)->exists(), 'DEPENDENCY');
        ApiError::require($loan === null || $loan->tracked_unit_id === $unit, 'DEPENDENCY');
        if ($priorRecovery !== null) {
            ApiError::require($input['fromState'] === $priorRecovery->from_state && $input['loanAllocationId'] === $priorRecovery->loan_allocation_id, 'DEPENDENCY');
        } elseif ($input['fromState'] === 'on_loan') {
            ApiError::require($loan !== null && (string) $loan->checkout_id === $source, 'DEPENDENCY');
        } elseif ($input['loanAllocationId'] !== null) {
            ApiError::require($loan !== null && $this->store->table('loan_delta')->where('event_id', $source)
                ->where('loan_allocation_id', $loan->id)->where('outcome', 'lost')->exists(), 'DEPENDENCY');
        } else {
            ApiError::require($physicalOrigin !== null, 'DEPENDENCY');
        }
        ApiError::require($input['fromState'] === 'on_loan' ? $loan !== null && BigDecimal::of($loan->remaining)->isEqualTo(1)
            : ($loan === null || BigDecimal::of($loan->remaining)->isZero()), 'DEPENDENCY');
        ApiError::require($effective >= Wire::instant($last->effective_at) && $input['replacesCorrectionId'] === null
            && ! $this->store->table('holding')->where('tracked_unit_id', $unit)->where('qty', '>', 0)->exists(), 'DEPENDENCY');
        $item = $this->item($last->item_id, true);
        $key = Ledger::key($input['to'], $item->id, null, $unit, $input['condition']);
        $line = $this->adjustment($key, BigDecimal::one(), [], 'custody_recovery', '/unitId');
        if ($input['fromState'] === 'on_loan') {
            $line['allocations'][0]['loan'] = ['id' => $loan->id, 'outcome' => 'recovered_by_staff', 'qty' => '-1'];
        }

        return $this->ledger->publish(
            $this->event('custody_recovery', $effective, $input, $source), $places, [$line], $this->locks, ['input' => $input],
            recovery: [
                'tracked_unit_id' => $unit, 'source_event_id' => $source, 'loan_allocation_id' => $input['loanAllocationId'],
                'origin_id' => $origin, 'destination_id' => $input['to'], 'from_state' => $input['fromState'],
            ],
        );
    }
}
