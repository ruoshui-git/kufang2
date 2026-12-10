<?php

namespace App\Domain\Drafts;

use App\Domain\Access\Access;
use App\Domain\Counts\Counts;
use App\Domain\Media\Media;
use App\Domain\People\Attribution;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use App\Domain\Stock\Posting;
use App\Domain\Stock\WriteScope;
use Illuminate\Support\Str;
use stdClass;

final class Drafts
{
    public const KINDS = 'receipt|issue|transfer|damage|repair|checkout|settlement|count|correction';

    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public static function command(string $kind): string
    {
        return match ($kind) {
            'receipt' => 'POST /receipts',
            'issue' => 'POST /issues',
            'transfer' => 'POST /transfers',
            'damage' => 'POST /damage',
            'repair' => 'POST /repairs',
            'checkout' => 'POST /loans',
            'settlement' => 'POST /settlements',
            'count' => 'POST /counts',
            'correction' => 'POST /events/{E}/corrections',
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @return array<array-key, mixed> */
    public static function normalize(string $kind, mixed $input): array
    {
        $schema = Wire::schema(self::command($kind));
        $schema = match ($kind) {
            'count' => array_diff_key($schema, ['id' => true]),
            'correction' => ['originalId' => 'event', 'correction' => $schema],
            default => $schema,
        };

        return Wire::normalize($input, $schema, '/input');
    }

    /** @param array<array-key, mixed> $body */
    public static function discover(WriteScope $scope, string $kind, array $body, bool $checkUnits = true): void
    {
        if ($kind === 'correction') {
            $scope->discover(self::command($kind), $body['correction'], ['E' => $body['originalId']]);
            $scope->wholeEvent($body['originalId'], checkUnits: $checkUnits);
        } else {
            $scope->discover($kind === 'count' ? 'draft count' : self::command($kind), $body, []);
        }
        $scope->requireCurrentUnits(check: $checkUnits);
    }

    /** @return array<array-key, mixed> */
    public static function submittedOrder(stdClass $body): array
    {
        $orders = [];
        $rows = $body->observations ?? $body->correction->adjustments ?? null;
        if (is_array($rows)) {
            foreach ($rows as $index => $row) {
                if (($row->key ?? null) instanceof stdClass) {
                    $key = (array) $row->key + ['lotId' => null, 'unitId' => null];
                    $orders[Wire::canonical($key)] = $index;
                }
            }
        }

        return $orders;
    }

    /** @param list<array<array-key, mixed>> $rows
     * @return array<string, int>
     */
    public static function indices(stdClass $draft, array $rows): array
    {
        $indices = json_decode($draft->submitted_order, true, 512, JSON_THROW_ON_ERROR);
        foreach ($rows as $index => $row) {
            $indices[Wire::canonical($row['key'])] ??= $index;
        }

        return $indices;
    }

    /** @param array<array-key, mixed>|null $retainedScope */
    public function visible(string $id, ?array $retainedScope = null, string $removedError = 'NOT_FOUND', ?WriteScope $guardedScope = null): stdClass
    {
        $draft = $this->store->table('draft')->where('id', $id)->where('owner_id', $this->access->actor)->first();
        ApiError::require($draft !== null, 'NOT_FOUND');
        if ($draft->removed) {
            ApiError::require($retainedScope !== null, $removedError);
            if ($guardedScope === null) {
                WriteScope::visibleStored($this->store, $this->access, $retainedScope);
            }

            return $draft;
        }
        $scope = $guardedScope ?? new WriteScope($this->store, $this->access);
        self::discover($scope, $draft->kind, self::input($draft), checkUnits: $guardedScope === null);
        if ($draft->event_id !== null) {
            $scope->wholeEvent((string) $draft->event_id, checkUnits: $guardedScope === null);
        }

        return $draft;
    }

    /** @return array<array-key, mixed> */
    public static function input(stdClass $draft): array
    {
        $body = json_decode($draft->input, true, 512, JSON_THROW_ON_ERROR);
        if (isset($body['evidence'])) {
            usort($body['evidence'], static fn ($a, $b) => strcmp($a['uploadId'], $b['uploadId']));
        }

        return $body;
    }

    /** @return array<array-key, mixed> */
    public function read(string $id): array
    {
        $draft = $this->visible($id);

        return [
            'id' => $id, 'kind' => $draft->kind, 'input' => self::input($draft), 'version' => $draft->version,
            'status' => $draft->event_id === null ? 'draft' : 'posted',
            'eventId' => $draft->event_id === null ? null : (string) $draft->event_id,
        ];
    }

    /** @param array<array-key, mixed> $filter
     * @return array<array-key, mixed>
     */
    public function page(array $filter, bool $operator = false): array
    {
        $resource = $operator ? 'operator-drafts:latest' : 'drafts:latest';
        if ($operator) {
            $filter['_authRevision'] = $this->access->authorizationRevision();
        }
        $after = PageCursor::position($this->access, $resource, $filter);
        $query = $this->store->table('draft')->where(['owner_id' => $this->access->actor, 'removed' => false]);
        if ($operator) {
            if ($filter['kind'] !== null) {
                $query->where('kind', $filter['kind']);
            }
            if ($filter['status'] === 'draft') {
                $query->whereNull('event_id');
            } elseif ($filter['status'] === 'posted') {
                $query->whereNotNull('event_id');
            }
        }
        if ($after !== null) {
            $query->whereRaw('(last_saved_at, id) < (?, ?)', $after);
        }
        $summaries = $operator ? new DraftSummaries($this->store, $this->access) : null;
        $rows = [];
        foreach ($query->orderByDesc('last_saved_at')->orderByDesc('id')->lazy(100) as $entry) {
            try {
                $this->visible($entry->id);
            } catch (ApiError $error) {
                if ($error->error !== 'NOT_FOUND') {
                    throw $error;
                }

                continue;
            }
            $summary = $summaries?->match($entry, $filter['q'] ?? null);
            if ($operator && $summary === null) {
                continue;
            }
            if (count($rows) === $filter['limit']) {
                $last = end($rows);

                return ['rows' => $rows, 'nextCursor' => PageCursor::token($this->access, $resource, $filter,
                    [$last['lastSavedAt'], $last['id']])];
            }
            $row = ['id' => $entry->id, 'kind' => $entry->kind, 'version' => $entry->version,
                'status' => $entry->event_id === null ? 'draft' : 'posted',
                'eventId' => $entry->event_id === null ? null : (string) $entry->event_id,
                'lastSavedAt' => Wire::instant($entry->last_saved_at)];
            $rows[] = $summary === null ? $row : $row + ['summary' => $summary];
        }

        return ['rows' => $rows, 'nextCursor' => null];
    }

    /**
     * @param  array<string, int>  $evidenceIndices
     * @param  array<array-key, mixed>  $input
     * @param  array<string, stdClass>  $locks
     * @param  list<string>  $places
     * @param  array<string, int>  $submittedOrder
     * @return array<array-key, mixed>
     */
    public function change(string $command, string $id, array $input, ?stdClass $draft, array $locks, array $places, string $now, ?string $session = null, array $evidenceIndices = [], array $submittedOrder = []): array
    {
        $new = $command === 'POST /drafts';
        if ($new) {
            ApiError::require(! $this->store->table('draft')->where('id', $id)->exists(), 'IDENTITY_CONFLICT');
        } else {
            ApiError::require($draft !== null && $draft->event_id === null && ! $draft->removed
                && $input['expectedVersion'] === $draft->version, 'STALE_VERSION');
            if (in_array($command, ['PUT /drafts/{id}', 'DELETE /drafts/{id}', 'POST /drafts/{id}/receipt-lots'], true)) {
                ApiError::require($draft->version < 2147483647, 'STALE_VERSION');
            }
        }
        $kind = $new ? $input['kind'] : $draft->kind;
        if ($command === 'DELETE /drafts/{id}') {
            $version = $draft->version + 1;
            $this->store->table('draft')->where('id', $id)->update(['removed' => true, 'version' => $version]);
            $this->store->audit($this->access->actor, $now, 'draft', $id, 'delete', ['version' => $version]);

            return ['id' => $id, 'removed' => true];
        }
        if ($new || in_array($command, ['PUT /drafts/{id}', 'POST /drafts/{id}/receipt-lots'], true)) {
            $body = $input['input'];
            $scope = new WriteScope($this->store, $this->access);
            self::discover($scope, $kind, $body);
            $kindForPosting = self::postingKind($kind);
            $operation = Posting::operation($kindForPosting, $body['purpose'] ?? $kindForPosting);
            $this->access->action($operation, array_keys($scope->places), allowProposal: true);
            if ($kind === 'correction') {
                $this->authorizeCorrection($body, array_keys($scope->places));
            }
            (new Attribution($this->store, $this->access))->snapshots($body, array_keys($scope->places));
            $version = $new ? 1 : $draft->version + 1;
            $stored = $body;
            if (isset($stored['evidence'])) {
                // The receipt and response use canonical set order. Save the submitted
                // order so a later confirmation can point to the original array index.
                usort($stored['evidence'], static fn ($a, $b) => $evidenceIndices[$a['uploadId']] <=> $evidenceIndices[$b['uploadId']]);
            }
            $values = ['input' => Wire::canonical($stored), 'version' => $version,
                'last_saved_at' => $now, 'submitted_order' => Wire::canonical((object) $submittedOrder)];
            if ($new) {
                $this->store->table('draft')->insert($values + ['id' => $id, 'owner_id' => $this->access->actor, 'kind' => $kind]);
            } else {
                $this->store->table('draft')->where('id', $id)->update($values);
                if ($kind === 'receipt') {
                    (new ReceiptLots($this->store, $this->access))->carry($id, $draft->version, $version, $body);
                }
            }

            $action = match ($command) {
                'POST /drafts' => 'create',
                'POST /drafts/{id}/receipt-lots' => 'generate_lots',
                default => 'edit',
            };
            $this->store->audit($this->access->actor, $now, 'draft', $id, $action, ['version' => $version]);

            return ['id' => $id, 'kind' => $kind, 'input' => $body, 'version' => $version, 'status' => 'draft'];
        }
        $stored = json_decode($draft->input, true, 512, JSON_THROW_ON_ERROR);
        $indices = array_flip(array_column($stored['evidence'] ?? [], 'uploadId'));
        $body = self::input($draft);
        $posting = new Posting($this->store, $this->access, $locks, $now, evidenceIndices: $indices);
        if ($command === 'POST /drafts/{id}/queue') {
            ApiError::require(in_array($kind, ['receipt', 'issue', 'transfer'], true), 'DEPENDENCY');
            ApiError::require($session !== null, 'UNAUTHENTICATED');
            // Keep the staged bytes guarded through queue publication, beyond the preview savepoint.
            (new Media($this->store))->guardUploads(array_column($body['evidence'] ?? [], 'uploadId'));
            $this->store->preview(fn () => $posting->basic($kind, $body, $places));
            $version = $draft->version;
            $job = $this->store->enqueue('draft_post', "$id:$version", $this->access->actor, $now, [
                'draftId' => $id, 'expectedVersion' => $version, 'requestKey' => (string) Str::uuid(), 'sessionDigest' => $session,
            ]);

            $this->store->audit($this->access->actor, $now, 'draft', $id, 'queue', ['version' => $version, 'jobId' => $job]);

            return ['jobId' => $job, 'status' => 'queued'];
        }
        $event = match ($kind) {
            'count' => $this->confirmCount($draft, $locks, $now),
            'correction' => $posting->correction($body['originalId'], $body['correction'],
                self::indices($draft, $body['correction']['adjustments'])),
            default => $posting->basic(self::postingKind($kind), $body, $places),
        };
        $this->store->table('draft')->where('id', $id)->update(['event_id' => $event]);

        return (new InventoryRead($this->store, $this->access, $now))->posted($event);
    }

    private static function postingKind(string $kind): string
    {
        return $kind === 'settlement' ? 'settle' : $kind;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $places
     */
    private function authorizeCorrection(array $body, array $places): void
    {
        $mode = $body['correction']['mode'];
        $id = $body['originalId'];
        $originalKind = $this->store->table('event')->where('id', $id)->value('kind');
        if ($originalKind === 'count') {
            $this->access->action('count', $places);

            return;
        }
        if ($mode === 'adjust' || ($mode === 'reverse' && $this->store->table('stock_delta')->where('event_id', $id)->exists())) {
            $this->access->action('adjust', $places, allowProposal: true);
        }
        if ($mode === 'reverse') {
            foreach ($this->store->table('event_line')->where('event_id', $id)->distinct()->pluck('purpose') as $purpose) {
                $operation = Posting::operation($originalKind, $purpose);
                $this->access->action($operation, $places, allowProposal: true);
            }
        }
    }

    /** @param array<string, stdClass> $locks */
    private function confirmCount(stdClass $draft, array $locks, string $now): string
    {
        $reviews = new DraftReviews($this->store, $this->access);
        $count = $reviews->count($draft);
        ApiError::require($count !== null, 'REVIEW_REQUIRED');

        return (new Counts($this->store, $this->access, $locks, $now))->confirm($count->id, $count->review_digest);
    }

    /**
     * @param  array<array-key,mixed>  $input
     * @param  array<string,stdClass>  $locks
     * @param  list<string>  $places
     * @param  array<string,int>  $evidenceIndices
     * @param  array<string,int>  $submittedIndices
     * @return array<array-key,mixed>
     */
    public function receiptLots(string $id, array $input, ?stdClass $draft, array $locks, array $places, string $now,
        array $evidenceIndices, array $submittedIndices): array
    {
        ApiError::require($draft !== null && $draft->kind === 'receipt' && ! $draft->removed && $draft->event_id === null
            && $draft->version === $input['expectedVersion'] && $draft->version < 2147483647, 'STALE_VERSION');
        $this->access->action('catalog_write');
        $destinations = array_values(array_unique(array_column($input['input']['lines'], 'to')));
        $this->access->action('receipt', $destinations);
        $origins = new ReceiptLots($this->store, $this->access);
        [$body, $groups] = $origins->resolve($id, $draft->version, $input, $submittedIndices, $now);
        $saved = $this->change('POST /drafts/{id}/receipt-lots', $id, ['expectedVersion' => $draft->version, 'input' => $body],
            $draft, $locks, $places, $now, evidenceIndices: $evidenceIndices);
        $origins->storeGroups($id, $saved['version'], $groups);

        return $saved;
    }

    /** @return list<array{lineIndex:int,allocationIndex:int,lotId:string}> */
    public function generatedLotGroups(string $id): array
    {
        $draft = $this->visible($id);

        return (new ReceiptLots($this->store, $this->access))->groups($id, $draft->version);
    }
}
