<?php

namespace App\Domain\Drafts;

use App\Domain\Access\Access;
use App\Domain\People\Attribution;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use App\Domain\Stock\Posting;
use App\Domain\Stock\WriteScope;
use Illuminate\Support\Str;
use stdClass;

final class Drafts
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public static function command(string $kind): string
    {
        return match ($kind) {
            'receipt' => 'POST /receipts',
            'issue' => 'POST /issues',
            'transfer' => 'POST /transfers',
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    /** @param array<array-key, mixed>|null $retainedScope */
    public function visible(string $id, ?array $retainedScope = null, string $removedError = 'NOT_FOUND'): stdClass
    {
        $draft = $this->store->table('draft')->where('id', $id)->where('owner_id', $this->access->actor)->first();
        ApiError::require($draft !== null, 'NOT_FOUND');
        if ($draft->removed) {
            ApiError::require($retainedScope !== null, $removedError);
            WriteScope::visibleStored($this->store, $this->access, $retainedScope);

            return $draft;
        }
        $scope = new WriteScope($this->store, $this->access);
        $scope->discover('', self::input($draft), []);
        if ($draft->event_id !== null) {
            $this->access->visibleEvent((string) $draft->event_id);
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

    /**
     * @param  array<string, int>  $evidenceIndices
     * @param  array<array-key, mixed>  $input
     * @param  array<string, stdClass>  $locks
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function change(string $command, string $id, array $input, ?stdClass $draft, array $locks, array $places, string $now, ?string $session = null, array $evidenceIndices = []): array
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
            $scope->discover(self::command($kind), $body, []);
            $operation = Posting::operation($kind, $body['purpose'] ?? $kind);
            $this->access->action($operation, array_keys($scope->places), allowProposal: true);
            (new Attribution($this->store, $this->access))->snapshots($body, array_keys($scope->places));
            $version = $new ? 1 : $draft->version + 1;
            $stored = $body;
            if (isset($stored['evidence'])) {
                // The receipt and response use canonical set order. Save the submitted
                // order so a later confirmation can point to the original array index.
                usort($stored['evidence'], static fn ($a, $b) => $evidenceIndices[$a['uploadId']] <=> $evidenceIndices[$b['uploadId']]);
            }
            $values = ['input' => Wire::canonical($stored), 'version' => $version];
            if ($new) {
                $this->store->table('draft')->insert($values + ['id' => $id, 'owner_id' => $this->access->actor, 'kind' => $kind]);
            } else {
                $this->store->table('draft')->where('id', $id)->update($values);
                (new ReceiptLots($this->store, $this->access))->carry($id, $draft->version, $version, $body);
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
            ApiError::require($session !== null, 'UNAUTHENTICATED');
            $this->store->preview(fn () => $posting->basic($kind, $body, $places));
            $version = $draft->version;
            $job = $this->store->enqueue('draft_post', "$id:$version", $this->access->actor, $now, [
                'draftId' => $id, 'expectedVersion' => $version, 'requestKey' => (string) Str::uuid(), 'sessionDigest' => $session,
            ]);

            $this->store->audit($this->access->actor, $now, 'draft', $id, 'queue', ['version' => $version, 'jobId' => $job]);

            return ['jobId' => $job, 'status' => 'queued'];
        }
        $event = $posting->basic($kind, $body, $places);
        $this->store->table('draft')->where('id', $id)->update(['event_id' => $event]);

        return (new InventoryRead($this->store, $this->access, $now))->posted($event);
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
