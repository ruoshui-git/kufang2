<?php

namespace App\Domain\Audit;

use App\Domain\Access\Access;
use App\Domain\People\Attribution;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use App\Domain\Stock\WriteScope;
use Brick\Math\BigDecimal;
use stdClass;

final class EventRecords
{
    public const KINDS = 'receipt|issue|transfer|checkout|settle|damage|repair|count|opening|opening_declaration|reverse|correction|provenance|custody_recovery';

    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    /** @param array<array-key, mixed> $filter
     * @return array<array-key, mixed>
     */
    public function page(array $filter): array
    {
        $resource = 'events:effective-desc';
        $query = $this->store->table('event as e');
        if ($filter['placeId'] !== null) {
            $this->access->visiblePlace($filter['placeId']);
            $query->whereIn('e.id', $this->store->table('event_place')->where('place_id', $filter['placeId'])->select('event_id')
                ->union($this->store->table('opening_revision')->where('room_id', $filter['placeId'])->select('event_id')));
        }
        if ($filter['kind'] !== null) {
            $query->where('kind', $filter['kind']);
        }
        $after = PageCursor::position($this->access, $resource, $filter);
        if ($after !== null) {
            $query->whereRaw('(effective_at, id) < (?, ?)', $after);
        }
        $rows = [];
        foreach ($query->orderByDesc('effective_at')->orderByDesc('id')->lazy(100) as $event) {
            if (! $this->readable((string) $event->id)) {
                continue;
            }
            if (count($rows) === $filter['limit']) {
                $last = end($rows);

                return ['rows' => $rows, 'nextCursor' => PageCursor::token($this->access, $resource, $filter,
                    [$last['effectiveAt'], $last['eventId']])];
            }
            $rows[] = $this->posted($event) + ['state' => $this->state((string) $event->id)];
        }

        return ['rows' => $rows, 'nextCursor' => null];
    }

    public function readable(string $id): bool
    {
        try {
            (new WriteScope($this->store, $this->access))->wholeEvent($id);

            return true;
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return false;
        }
    }

    /** @return array<array-key, mixed> */
    private function posted(stdClass $event): array
    {
        $posted = (new InventoryRead($this->store, $this->access, $this->now))->posted((string) $event->id);
        if ($posted['originalId'] !== null && ! $this->readable($posted['originalId'])) {
            $posted['originalId'] = null;
        }
        $posted['attachmentIds'] = $this->store->table('attachment')->where(['event_id' => $event->id, 'detached' => false])
            ->orderBy('id')->get(['id', 'place_id'])->filter(fn ($row) => $row->place_id === null || $this->access->placeVisible($row->place_id))
            ->pluck('id')->all();

        return $posted;
    }

    public function state(string $id): string
    {
        return match ($this->store->table('event')->where('original_id', $id)
            ->whereIn('kind', ['reverse', 'correction'])->value('kind')) {
            'reverse' => 'cancelled',
            'correction' => 'corrected',
            default => 'posted',
        };
    }

    /** @return array<array-key, mixed> */
    public function read(string $id): array
    {
        $scope = new WriteScope($this->store, $this->access);
        $scope->wholeEvent($id);
        $record = $this->store->table('event')->where('id', $id)->first();
        $state = $this->state($id);
        $places = $this->store->table('event_place')->where('event_id', $id)->orderBy('place_id')->get()
            ->map(static fn ($place) => ['id' => $place->place_id, 'path' => self::json($place->path_at_post)])->all();
        $evidence = self::json($this->store->table('audit')->where(['event_id' => $id, 'action' => 'post'])->value('evidence'));
        $attachments = $this->store->table('attachment as a')->leftJoin('signed_receipt_evidence as s', 's.attachment_id', '=', 'a.id')
            ->where(['a.event_id' => $id, 'a.detached' => false])->orderBy('a.id')->get(['a.*', 's.actor_id', 's.attached_at'])
            ->filter(fn ($row) => $row->place_id === null || $this->access->placeVisible($row->place_id))
            ->map(static fn ($a) => ['id' => $a->id, 'filename' => $a->filename, 'digest' => $a->digest,
                'purpose' => $a->actor_id === null ? $a->role : 'signed_copy', 'actorId' => $a->actor_id,
                'attachedAt' => $a->attached_at === null ? null : Wire::instant($a->attached_at)])->values()->all();
        $posted = $this->posted($record);
        $posted['attachmentIds'] = array_column($attachments, 'id');
        $count = $this->store->table('count_session')->where('event_id', $id)->first();
        $opening = $this->store->table('opening_revision')->where('event_id', $id)->first();

        return [
            'posted' => $posted, 'state' => $state, 'actorId' => $record->actor_id, 'approverId' => $record->approver_id,
            'reason' => $record->reason, 'note' => $record->note,
            'source' => $evidence['input']['source'] ?? null, 'receiptPurpose' => $evidence['input']['receiptPurpose'] ?? null,
            'donorId' => $record->donor_id, 'declared' => $record->currency === null ? null
                : ['amount' => Wire::decimal($record->declared_value), 'currency' => $record->currency],
            'attribution' => $this->attribution($id), 'places' => $places, 'lines' => $this->lines($id),
            'links' => $this->links($record), 'attachments' => $attachments,
            'count' => $count === null ? null : $this->count($count),
            'opening' => $opening === null ? null : $this->opening($opening),
            'eligibleActions' => $this->eligible($record, $state, $this->access->eventScope($id)),
            'canAttachSignedCopy' => $record->kind === 'receipt' && $state === 'posted'
                && array_all($this->access->eventScope($id), fn ($place) => $this->access->mode('attach', $place) === 'direct'),
        ];
    }

    /** @return array<string, mixed> */
    public function count(stdClass $count): array
    {
        $rows = $this->store->table('count_row as r')->join('item as i', 'i.id', '=', 'r.item_id')
            ->where('r.count_id', $count->id)->orderBy('r.row_no')->get(['r.*', 'i.name', 'i.base_unit']);
        $places = $this->store->table('count_scope')->where('count_id', $count->id)->orderBy('place_id')->pluck('place_id')->all();

        return ['observedAt' => Wire::instant($count->observed_at), 'placeIds' => $places,
            'rows' => $rows->map(static fn ($row) => [
                'key' => Store::key($row), 'itemName' => $row->name, 'baseUnit' => $row->base_unit,
                'baseline' => Wire::decimal($row->baseline), 'observed' => $row->observed === null ? null : Wire::decimal($row->observed),
                'difference' => $row->observed === null ? null : Wire::decimal(BigDecimal::of($row->observed)->minus($row->baseline)),
                'reason' => $row->reason,
            ])->all()];
    }

    /** @return list<array<array-key, mixed>> */
    private function lines(string $id): array
    {
        $coordinates = static fn (stdClass $row): string => $row->line_no.':'.$row->allocation_no;
        $legs = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->where('d.event_id', $id)->orderBy('d.id')->get(['d.*', 'h.place_id', 'h.condition'])->groupBy($coordinates);
        $loans = $this->store->table('loan_delta as d')->join('loan_allocation as a', 'a.id', '=', 'd.loan_allocation_id')
            ->join('loan as l', 'l.checkout_id', '=', 'a.checkout_id')->where('d.event_id', $id)
            ->get(['d.*', 'a.source_place_id', 'a.checkout_id', 'l.member_id'])->keyBy($coordinates);
        $allocations = $this->store->table('allocation as a')
            ->leftJoin('lot as l', 'l.id', '=', 'a.lot_id')->leftJoin('tracked_unit as u', 'u.id', '=', 'a.tracked_unit_id')
            ->leftJoin('lot_revision as r', static fn ($join) => $join->on('r.lot_id', '=', 'a.lot_id')->on('r.revision', '=', 'a.lot_revision'))
            ->where('a.event_id', $id)->orderBy('a.allocation_no')
            ->get(['a.*', 'l.code', 'u.asset_tag', 'r.expiry_first', 'r.expiry_last'])->groupBy('line_no');
        $lines = $this->store->table('event_line as e')->join('item as i', 'i.id', '=', 'e.item_id')
            ->where('e.event_id', $id)->orderBy('e.line_no')->get(['e.*', 'i.name', 'i.base_unit']);

        return $lines->map(function ($line) use ($allocations, $coordinates, $loans, $legs, $id): array {
            $rows = [];
            foreach ($allocations[$line->line_no] ?? [] as $allocation) {
                $key = $coordinates($allocation);
                $loan = $loans[$key] ?? null;
                $checkout = $loan === null ? null : (string) $loan->checkout_id;
                $checkoutVisible = $checkout !== null && ($checkout === $id || $this->readable($checkout));
                $rows[] = [
                    'qty' => Wire::decimal($allocation->qty), 'lotId' => $allocation->lot_id, 'lotCode' => $allocation->code,
                    'lotRevision' => $allocation->lot_revision, 'expiryFirst' => $allocation->expiry_first,
                    'expiryLast' => $allocation->expiry_last, 'unitId' => $allocation->tracked_unit_id, 'assetTag' => $allocation->asset_tag,
                    'legs' => ($legs[$key] ?? collect())->map(static fn ($leg) => [
                        'placeId' => $leg->place_id, 'condition' => $leg->condition, 'delta' => Wire::decimal($leg->qty),
                    ])->all(),
                    'loan' => $loan === null ? null : ['allocationId' => $loan->loan_allocation_id,
                        'borrowerId' => $loan->member_id, 'sourcePlaceId' => $loan->source_place_id, 'outcome' => $loan->outcome,
                        'checkoutId' => $checkoutVisible ? $checkout : null,
                        'activity' => $checkoutVisible ? ($this->attribution($checkout)['activity'] ?? null) : null],
                ];
            }

            return ['itemId' => $line->item_id, 'itemName' => $line->name, 'entryQty' => Wire::decimal($line->entered_qty),
                'entryUnit' => $line->entry_unit, 'factor' => Wire::decimal($line->factor), 'baseQty' => Wire::decimal($line->base_qty),
                'baseUnit' => $line->base_unit, 'purpose' => $line->purpose, 'expiryConfirmed' => $line->expiry_confirmed,
                'allocations' => $rows];
        })->all();
    }

    /** @return array<array-key, mixed> */
    private function attribution(string $id): array
    {
        $result = array_fill_keys(Attribution::ROLES, null);
        foreach ($this->store->table('event_attribution')->where('event_id', $id)->get() as $row) {
            $result[$row->role] = ['id' => $row->activity_id ?? $row->person_id, 'label' => $row->label];
        }

        return $result;
    }

    /** @return list<array<array-key, mixed>> */
    private function links(stdClass $event): array
    {
        $id = (string) $event->id;
        $context = self::json($event->context);
        $relations = [];
        if ($event->original_id !== null) {
            $relations[(string) $event->original_id] = 'original';
        }
        if (isset($context['replacesCorrectionId'])) {
            $relations[$context['replacesCorrectionId']] = 'replaced_correction';
        }
        foreach ($this->store->table('event')->where('original_id', $id)
            ->orWhereRaw("context->>'replacesCorrectionId' = ?", [$id])->orderBy('id')->get(['id', 'kind', 'original_id']) as $related) {
            $relations[(string) $related->id] = $related->original_id === null ? 'replacement' : $related->kind;
        }
        $prior = $this->store->table('intake_opening')->where('event_id', $id)->value('previous_event_id');
        if ($prior !== null) {
            $relations[(string) $prior] = 'opening_predecessor';
        }
        foreach ($this->store->table('intake_opening')->where('previous_event_id', $id)->whereNotNull('event_id')->orderBy('event_id')->pluck('event_id') as $next) {
            $relations[(string) $next] = 'opening_successor';
        }
        $room = $this->store->table('opening_revision')->where('event_id', $id)->value('room_id');
        if ($room !== null) {
            $openings = $this->store->table('opening_revision')->where('room_id', $room);
            $previous = (clone $openings)->where('event_id', '<', $id)->max('event_id');
            $next = $openings->where('event_id', '>', $id)->min('event_id');
            if ($previous !== null) {
                $relations[(string) $previous] ??= 'opening_predecessor';
            }
            if ($next !== null) {
                $relations[(string) $next] ??= 'opening_successor';
            }
        }
        $links = [];
        foreach ($relations as $relatedId => $relation) {
            if (! $this->readable((string) $relatedId)) {
                continue;
            }
            $row = $this->store->table('event')->where('id', $relatedId)->first();
            $links[] = ['id' => (string) $relatedId, 'relation' => $relation, 'actorId' => $row->actor_id,
                'effectiveAt' => Wire::instant($row->effective_at), 'reason' => $row->reason];
        }

        return $links;
    }

    /** @return array<array-key, mixed> */
    private function opening(stdClass $row): array
    {
        $source = $this->store->table('intake_opening')->where('event_id', $row->event_id)->first();
        $refs = null;
        if ($source !== null) {
            $observations = $this->store->table('intake_opening_observation as r')
                ->where(['r.plan_id' => $source->plan_id, 'r.version' => $source->version, 'r.room_id' => $source->room_id]);
            $files = $this->store->table('intake_evidence_link as e')
                ->where(['e.plan_id' => $source->plan_id, 'e.version' => $source->version])
                ->where(static fn ($where) => $where->where('e.room_id', $source->room_id)
                    ->orWhereExists((clone $observations)->whereColumn('r.observation_id', 'e.observation_id')
                        ->whereColumn('r.observation_revision', 'e.observation_revision')));
            $refs = ['planId' => $source->plan_id, 'version' => $source->version,
                'observations' => $observations->orderBy('r.observation_id')->get(['r.observation_id as id', 'r.observation_revision as revision'])->all(),
                'evidence' => $files->distinct()->orderBy('e.digest')->orderBy('e.filename')->get(['e.digest', 'e.filename'])->all(),
            ];
        }

        return ['roomId' => $row->room_id, 'before' => self::json($row->before_rows),
            'target' => self::json($row->target_rows), 'source' => $refs];
    }

    /** @param list<string> $places
     * @return list<string>
     */
    private function eligible(stdClass $event, string $state, array $places): array
    {
        if ($event->kind === 'count' || $places === []
            || ! array_all($places, fn ($place) => $this->access->mode('correct', $place) === 'direct')) {
            return [];
        }
        $methods = ['provenance'];
        if ($state === 'posted' && array_all($places, fn ($place) => $this->access->mode('adjust', $place) !== 'deny')) {
            $methods[] = 'adjust';
            if (! in_array($event->kind, ['opening', 'reverse', 'provenance'], true)) {
                $methods[] = 'reverse';
            }
        }

        return $methods;
    }

    /** @return array<array-key, mixed> */
    public static function json(?string $value): array
    {
        return $value === null ? [] : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
