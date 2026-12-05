<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Access\GrantReplacement;
use App\Domain\Approvals\Approvals;
use App\Domain\Catalog\Catalog;
use App\Domain\Commissioning\Commissioning;
use App\Domain\Counts\Counts;
use App\Domain\Drafts\Drafts;
use App\Domain\Media\Media;
use App\Domain\Places\Places;
use App\Domain\Reports\Reports;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use stdClass;

final class CommandBus
{
    /**
     * @param  array<string, array<string, int>>  $damageIndices
     * @param  array<array-key, mixed>  $input
     * @param  array<string, int>  $evidenceIndices
     * @param  list<string>  $participants
     * @param  array<string, int>  $submittedIndices
     * @param  array<string, string>  $target
     */
    public function execute(Store $store, Access $access, ExecutionContext $hooks, string $command, array $target, array $input, string $key, int $attempt, array $submittedIndices, array $damageIndices, array $evidenceIndices, ?string $upload, ?string $session, array $participants): CommandResult
    {
        $receipt = ['actor_id' => $access->actor, 'command' => $command, 'request_key' => $key];
        $store->guard('receipt', Wire::canonical(array_values($receipt)));
        $hooks->gate('After-Claim');
        $receiptRow = $store->table('request_receipt')->where($receipt)->first();
        $storedTargets = $receiptRow === null ? null : json_decode($receiptRow->targets, true, 512, JSON_THROW_ON_ERROR);
        if ($receiptRow !== null && in_array($command, ['POST /drafts', 'POST /drafts/{id}/queue'], true)) {
            WriteScope::visibleStored($store, $access, $storedTargets);
            $this->requireMatchingReceipt($receiptRow, $command, $target, $input, 'IDEMPOTENCY_CONFLICT');
            $access->assertSessionAt($hooks->now());

            return new CommandResult(json_decode($receiptRow->response, false, 512, JSON_THROW_ON_ERROR)->data,
                $receiptRow->http_status, replayed: true);
        }
        if (str_starts_with($command, 'POST /counts')) {
            $countId = $target['id'] ?? $input['id'];
            $store->guard('count', $countId);
            if ($receiptRow === null) {
                $store->table('count_session')->where('id', $countId)->lockForUpdate()->first();
            }
        }
        $scope = new WriteScope($store, $access);
        $id = $target['id'] ?? $input['id'] ?? null;
        $draft = $approval = null;
        $drafts = new Drafts($store, $access);
        $approvals = new Approvals($store, $access);
        $reportPlaces = [];
        if (str_contains($command, ' /drafts')) {
            $store->guard('draft', $id);
            if ($command !== 'POST /drafts') {
                $store->table('draft')->where('id', $id)->lockForUpdate()->first();
                $sameDraft = array_any($storedTargets['resources'] ?? [],
                    static fn ($resource) => $resource['type'] === 'draft' && $resource['id'] === $id);
                $draft = $drafts->visible($id, retainedScope: $sameDraft ? $storedTargets : null);
                if (! $draft->removed) {
                    $scope->discover(Drafts::command($draft->kind), Drafts::input($draft), []);
                }
                if ($command === 'PUT /drafts/{id}') {
                    $input['input'] = Wire::normalize($input['input'], Wire::schema(Drafts::command($draft->kind)), '/input');
                    Wire::limitAllocations($input['input']);
                }
            }
            if (isset($input['input'])) {
                $scope->discover(Drafts::command($input['kind'] ?? $draft->kind), $input['input'], []);
            }
            $scope->resources[] = ['type' => 'draft', 'id' => $id, 'ownerId' => $access->actor];
        } elseif ($command === 'POST /approvals') {
            [$innerCommand, $innerInput, $innerTarget] = Approvals::operation($input['command'], $input['input']);
            if ($innerCommand === 'POST /counts/{id}/confirm') {
                $store->guard('count', $innerTarget['id']);
                $store->table('count_session')->where('id', $innerTarget['id'])->lockForUpdate()->first();
            }
            $store->guard('approval', $id);
            $scope->discover($innerCommand, $innerInput, $innerTarget);
        } elseif ($command === 'POST /approvals/{id}/approve') {
            $tentative = $store->table('approval')->where('id', $id)->first();
            ApiError::require($tentative !== null && in_array($tentative->proposer_id, $participants, true), 'NOT_FOUND');
            if ($tentative->command === 'count_confirm') {
                $countId = json_decode($tentative->input, true, 512, JSON_THROW_ON_ERROR)['countId'];
                $store->guard('count', $countId);
                $store->table('count_session')->where('id', $countId)->lockForUpdate()->first();
            }
            $store->guard('approval', $id);
            $store->table('approval')->where('id', $id)->lockForUpdate()->first();
            $approval = $approvals->visible($id, $scope);
        } elseif ($command === 'POST /reports') {
            $filter = $input['filters'];
            $reportPlaces = (new InventoryRead($store, $access, $hooks->now()))->filterScope($filter);
            $scope->place($filter['placeId'], false);
            if ($filter['itemId'] !== null) {
                $scope->items[$filter['itemId']] = true;
            }
        } else {
            $scope->discover($command, $input, $target);
        }
        $digest = self::digest($command, $target, $input);
        if ($receiptRow !== null) {
            WriteScope::visibleStored($store, $access, $storedTargets);
            $data = json_decode($receiptRow->response, false, 512, JSON_THROW_ON_ERROR)->data;
            if ($command === 'POST /reports') {
                $report = (new Reports($store, $access))->visible($data->id);
                (new InventoryRead($store, $access, $hooks->now()))
                    ->filterScope(json_decode($report->query, true, 512, JSON_THROW_ON_ERROR));
            }
            if ($command === 'POST /custody-recoveries') {
                $unit = $store->table('custody_recovery')->where('event_id', $data->eventId)->value('tracked_unit_id');
                ApiError::require($unit !== null, 'NOT_FOUND');
                $access->visibleUnit($unit);
            }
            ApiError::require(hash_equals($receiptRow->digest, $digest), 'KEY_CONFLICT');
            $access->assertSessionAt($hooks->now());

            return new CommandResult($data, $receiptRow->http_status, replayed: true);
        }

        $places = array_keys($scope->places);
        sort($places, SORT_STRING);
        $locks = $access->lockPlaces($places, array_keys($scope->updates));
        if (in_array($command, ['POST /counts', 'POST /openings/replace'], true)
            || ($input['command'] ?? $approval?->command) === 'count_confirm') {
            $scope->includeExistingInventory($places);
        }
        $scope->guardMasters();
        $access->clearItemVisibility();
        WriteScope::visibleStored($store, $access, $scope->targets());
        if ($command === 'POST /custody-recoveries') {
            $access->visibleUnit($input['unitId']);
        }
        $hooks->gate('After-Guards');
        $now = $hooks->now();
        $access->assertSessionAt($now);
        $catalog = new Catalog($store, $access);
        $workflows = new Counts($store, $access, $locks, $now);
        $posting = new Posting($store, $access, $locks, $now, $damageIndices, $evidenceIndices);
        $inventory = new InventoryRead($store, $access, $now);
        $result = match ($command) {
            'POST /drafts', 'PUT /drafts/{id}', 'DELETE /drafts/{id}', 'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue' => $drafts->change($command, $id, $input, $draft, $locks, $places, $now, $session, $evidenceIndices),
            'POST /approvals' => $approvals->propose($input, $places, $locks, $now),
            'POST /approvals/{id}/approve' => $approvals->approve($approval, $input['basisDigest'], $places, $locks, $now),
            'POST /uploads' => (new Media($store))->stage($input['digest'], $input['mediaType'], $upload, $access, $now),
            'POST /reports' => (new Reports($store, $access))->request($input['filters'], $reportPlaces, $now),
            'POST /items' => $catalog->saveItem($input['id'], $input, $now, true),
            'PUT /items/{id}' => $catalog->saveItem($target['id'], $input, $now, false),
            'POST /lots' => $catalog->saveLot($input['id'], $input, $now, true),
            'PUT /lots/{id}' => $catalog->saveLot($target['id'], $input, $now, false),
            'POST /units/tracked' => $catalog->saveUnit($input, $now),
            'POST /places/{id}/retire' => (new Places($store, $access))->retire($target['id'], $places, $locks, $input['expectedRevision'], $now),
            'POST /rooms/{id}/go-live' => (new Commissioning($store, $access, $locks, $now))->goLive($target['id'], $input['expectedRevision'], $places),
            'POST /openings/replace' => (new Commissioning($store, $access, $locks, $now))->opening($input, $places, $submittedIndices),
            'POST /counts' => $workflows->preview($input, $submittedIndices),
            'POST /counts/{id}/confirm' => $inventory->posted($workflows->confirm($target['id'], $input['reviewDigest'])),
            'POST /events/{E}/corrections' => $inventory->posted($posting->correction($target['E'], $input, $submittedIndices)),
            'POST /custody-recoveries' => $inventory->posted($posting->recover($input)),
            'PUT /admin/grants' => (new GrantReplacement($store, $access))->grants($input, $now, $submittedIndices),
            default => $inventory->posted($posting->basic(self::kind($command), $input, $places)),
        };
        $status = match (true) {
            in_array($command, ['POST /drafts/{id}/queue', 'POST /reports'], true) => 202,
            str_starts_with($command, 'PUT '), str_starts_with($command, 'DELETE '),
            in_array($command, ['POST /places/{id}/retire', 'POST /rooms/{id}/go-live'], true) => 200,
            default => 201,
        };

        $targets = $scope->targets();
        if (isset($result['attachmentIds'])) {
            $targets['attachmentIds'] = $result['attachmentIds'];
        }
        if ($command === 'POST /uploads') {
            $targets['uploadIds'][] = $result['uploadId'];
        }
        if ($command === 'POST /reports') {
            $report = $store->table('report')->where('id', $result['id'])->first();
            $targets['placeIds'] = array_values(array_unique([...$targets['placeIds'], ...Reports::places($report)]));
            sort($targets['placeIds'], SORT_STRING);
            $targets['resources'][] = ['type' => 'report', 'id' => $result['id'], 'ownerId' => $access->actor];
        }
        if ($command === 'POST /items') {
            $targets['itemIds'][] = $input['id'];
            sort($targets['itemIds'], SORT_STRING);
        }
        $store->table('request_receipt')->insert($receipt + [
            'digest' => $digest, 'targets' => Wire::canonical($targets),
            'response' => Wire::canonical(['data' => $result]), 'http_status' => $status,
        ]);
        $hooks->gate('Before-Commit');
        $access->assertSessionAt($hooks->now());
        $hooks->fault($attempt);

        return new CommandResult($result, $status);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, string>  $target
     */
    private static function digest(string $command, array $target, array $input): string
    {
        return Wire::digest(['contractVersion' => 1, 'command' => $command, 'target' => (object) $target, 'input' => (object) $input]);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, string>  $target
     */
    private function requireMatchingReceipt(stdClass $receipt, string $command, array $target, array $input, string $error): void
    {
        ApiError::require(hash_equals($receipt->digest, self::digest($command, $target, $input)), $error);
    }

    private static function kind(string $command): string
    {
        return match ($command) {
            'POST /receipts' => 'receipt',
            'POST /issues' => 'issue',
            'POST /transfers' => 'transfer',
            'POST /loans' => 'checkout',
            'POST /settlements' => 'settle',
            'POST /damage' => 'damage',
            'POST /repairs' => 'repair',
            default => throw new ApiError('NOT_FOUND'),
        };
    }
}
