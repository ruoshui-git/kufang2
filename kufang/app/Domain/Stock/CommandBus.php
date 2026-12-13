<?php

namespace App\Domain\Stock;

use App\Domain\Access\Access;
use App\Domain\Access\GrantReplacement;
use App\Domain\Approvals\Approvals;
use App\Domain\Catalog\Catalog;
use App\Domain\Catalog\CatalogMaintenance;
use App\Domain\Catalog\Identifiers;
use App\Domain\Commissioning\Commissioning;
use App\Domain\Counts\Counts;
use App\Domain\Drafts\DraftReviews;
use App\Domain\Drafts\Drafts;
use App\Domain\Media\Media;
use App\Domain\People\People;
use App\Domain\Places\Destinations;
use App\Domain\Places\DisplayPreferences;
use App\Domain\Places\PlaceMaintenance;
use App\Domain\Places\Places;
use App\Domain\Print\PrintJobs;
use App\Domain\Reports\Reports;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Http\M4\ExportEndpoints;
use App\Http\M4\MediaEndpoints;
use App\Http\M4\NotificationEndpoints;
use App\Http\M4\ReportEndpoints;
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
        $data = $receiptRow === null ? null : json_decode($receiptRow->response, false, 512, JSON_THROW_ON_ERROR)->data;
        $storedCountId = match ($command) {
            'POST /counts' => $data->id ?? null,
            'POST /drafts/{id}/review' => $data->countId ?? null,
            default => null,
        };
        $draftReviews = new DraftReviews($store, $access);
        $binding = $linkedDraft = null;
        if ($receiptRow !== null && in_array($command, ['POST /drafts', 'POST /drafts/{id}/queue'], true)) {
            $access->lockTopology();
            WriteScope::visibleStored($store, $access, $storedTargets);
            $this->requireMatchingReceipt($receiptRow, $command, $target, $input, 'IDEMPOTENCY_CONFLICT');
            $access->assertSessionAt($hooks->now());

            return new CommandResult($data, $receiptRow->http_status, replayed: true);
        }
        if (str_starts_with($command, 'POST /counts')) {
            $countId = $target['id'] ?? $input['id'];
            if ($command === 'POST /counts/{id}/confirm') {
                $binding = $draftReviews->binding('count', $countId);
                if ($binding !== null) {
                    $linkedDraft = $draftReviews->lockDraft($binding->draft_id);
                }
            }
            if ($receiptRow === null || $storedCountId !== null) {
                $draftReviews->lockCounts($countId, $storedCountId);
            } else {
                $store->guard('count', $countId);
            }
        }
        $scope = new WriteScope($store, $access);
        $id = $target['id'] ?? $input['id'] ?? null;
        $draft = $draftCount = $approval = null;
        $drafts = new Drafts($store, $access);
        $approvals = new Approvals($store, $access);
        $reportPlaces = [];
        if (str_contains($command, ' /drafts')) {
            if ($command === 'POST /drafts') {
                $store->guard('draft', $id);
            } else {
                $lockedDraft = $draftReviews->lockDraft($id);
                if ($lockedDraft?->owner_id === $access->actor && $lockedDraft->kind === 'count'
                    && in_array($command, ['POST /drafts/{id}/review', 'POST /drafts/{id}/confirm'], true)) {
                    $draftCount = $draftReviews->count($lockedDraft);
                }
                $draftReviews->lockCounts($draftCount?->id, $storedCountId);
            }
            if ($command === 'POST /drafts/{id}/review' && isset($input['approvalId'])) {
                $store->guard('approval', $input['approvalId']);
            }
            $access->lockTopology();
            if ($command !== 'POST /drafts') {
                $sameDraft = array_any($storedTargets['resources'] ?? [],
                    static fn ($resource) => $resource['type'] === 'draft' && $resource['id'] === $id);
                $draft = $drafts->visible($id, retainedScope: $sameDraft ? $storedTargets : null,
                    guardedScope: $storedCountId === null ? null : $scope);
                if (! $draft->removed) {
                    if ($storedCountId === null) {
                        Drafts::discover($scope, $draft->kind, Drafts::input($draft));
                    }
                    if ($draftCount !== null && $draftCount->id !== $storedCountId) {
                        $scope->wholeCount($draftCount->id, checkUnits: $storedCountId === null);
                    }
                }
                if ($command === 'PUT /drafts/{id}') {
                    $input['input'] = Drafts::normalize($draft->kind, $input['input']);
                    Wire::limitAllocations($input['input']['correction'] ?? $input['input']);
                }
            }
            if (isset($input['input'])) {
                Drafts::discover($scope, $input['kind'] ?? $draft->kind, $input['input']);
            }
            $scope->resources[] = ['type' => 'draft', 'id' => $id, 'ownerId' => $access->actor];
        } elseif ($command === 'POST /approvals') {
            if ($input['command'] === 'count_confirm') {
                $countId = $input['input']['countId'];
                $binding = $draftReviews->binding('count', $countId);
                if ($binding !== null) {
                    $linkedDraft = $draftReviews->lockDraft($binding->draft_id);
                }
                $draftReviews->lockCount($countId);
            }
            $store->guard('approval', $id);
            $access->lockTopology();
            Approvals::discover($scope, $input['command'], $input['input']);
        } elseif ($command === 'POST /approvals/{id}/approve') {
            $tentative = $store->table('approval')->where('id', $id)->first();
            ApiError::require($tentative !== null && in_array($tentative->proposer_id, $participants, true), 'NOT_FOUND');
            $binding = $draftReviews->binding('approval', $id);
            if ($binding !== null) {
                $linkedDraft = $draftReviews->lockDraft($binding->draft_id);
            }
            if ($tentative->command === 'count_confirm') {
                $countId = json_decode($tentative->input, true, 512, JSON_THROW_ON_ERROR)['countId'];
                $draftReviews->lockCount($countId);
            }
            $store->guard('approval', $id);
            $store->table('approval')->where('id', $id)->lockForUpdate()->first();
            $access->lockTopology();
            ['approval' => $approval] = $approvals->discoverReview($id, $scope);
        } elseif ($command === 'POST /print-jobs') {
            $printJobs = new PrintJobs($store, $access, $hooks->now());
            $printJobs->lockSource($input['kind'], $input['id']);
            $access->lockTopology();
            $printJobs->discover($scope, $input['kind'], $input['id']);
        } elseif ($command === 'POST /reports') {
            $access->lockTopology();
            $filter = $input['filters'];
            $reportPlaces = (new InventoryRead($store, $access, $hooks->now()))->filterScope($filter);
            $scope->place($filter['placeId'], false);
            if ($filter['itemId'] !== null) {
                $scope->ref('item', $filter['itemId']);
            }
        } else {
            $access->lockTopology(in_array($command, ['POST /places', 'PUT /places/{id}', 'DELETE /places/{id}'], true));
            if (! ($receiptRow !== null && isset($storedTargets['deleted']))) {
                $scope->discover($command, $input, $target);
            }
        }
        if ($storedCountId !== null) {
            $scope->wholeCount($storedCountId, checkUnits: false);
        }
        $storedApproval = $data === null ? null : match ($command) {
            'POST /approvals' => $data->id,
            'POST /approvals/{id}/approve' => $store->table('approval')->where('event_id', $data->eventId)->value('id'),
            'POST /drafts/{id}/review' => $data->approvalId ?? null,
            default => null,
        };
        if ($storedApproval !== null && $approval?->id !== $storedApproval) {
            $approvals->discoverReview($storedApproval, $scope);
        }
        $approvalWrite = $command === 'POST /approvals' || $approval !== null || $storedApproval !== null
            || ($command === 'POST /drafts/{id}/review' && isset($input['approvalId']));
        if ($approvalWrite) {
            $scope->requireCurrentUnits(check: false);
        } elseif ($binding !== null) {
            $scope->requireCurrentUnits();
        }
        $digest = self::digest($command, $target, $input);
        $matchesReceipt = $receiptRow !== null && hash_equals($receiptRow->digest, $digest);
        $countPreview = match (true) {
            $command === 'POST /counts' => $input,
            $command === 'POST /drafts/{id}/review' && $draft?->kind === 'count' && ! $draft->removed
                && $draftCount === null && ! isset($input['approvalId']) => Drafts::input($draft),
            default => null,
        };
        $checkBaseline = $countPreview !== null && ! $matchesReceipt;
        $places = array_keys($scope->places);
        sort($places, SORT_STRING);
        $locks = [];
        if ($receiptRow === null || $approvalWrite || $storedCountId !== null) {
            $locks = $access->lockPlaces($places, array_keys($scope->updates));
            if ($checkBaseline) {
                $scope->includeExistingInventory($countPreview['placeIds'], locksOnly: true);
            } elseif ($receiptRow === null && ($command === 'POST /openings/replace'
                || ($input['command'] ?? $approval?->command) === 'count_confirm'
                || ($command === 'POST /drafts/{id}/review' && $draft?->kind === 'count'))) {
                $scope->includeExistingInventory($places);
            }
            $scope->guardMasters();
            if ($storedCountId !== null) {
                $hooks->gate('After-Guards');
            }
            $scope->recheckMasters();
            $access->clearItemVisibility();
            WriteScope::visibleStored($store, $access, $scope->targets());
        }
        if ($receiptRow !== null) {
            WriteScope::visibleStored($store, $access, $storedTargets);
            if ($checkBaseline) {
                (new Counts($store, $access, $locks, $hooks->now()))->visibleBaseline($countPreview);
            }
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
            if ($command === 'PUT /admin/grants') {
                $access->action('manage_grants');
            } elseif (str_contains($command, ' /people/') || str_contains($command, ' /activities')) {
                $access->action('manage_people');
            }
            if (isset($storedTargets['deleted'])) {
                ApiError::require(($target['id'] ?? null) === $storedTargets['deleted']['id'], 'NOT_FOUND');
            }
            ApiError::require($matchesReceipt, 'KEY_CONFLICT');
            $access->assertSessionAt($hooks->now());

            return new CommandResult($data, $receiptRow->http_status, replayed: true);
        }

        if ($command === 'POST /custody-recoveries') {
            $access->visibleUnit($input['unitId']);
        }
        $hooks->gate('After-Guards');
        $now = $hooks->now();
        $access->assertSessionAt($now);
        $workflows = new Counts($store, $access, $locks, $now);
        $baseline = $countPreview === null ? [] : $workflows->visibleBaseline($countPreview);
        foreach ($baseline as $row) {
            $scope->ref('item', $row['key']['itemId']);
        }
        $draftReviews->requireCurrent($binding, $linkedDraft);
        $catalog = new Catalog($store, $access);
        $posting = new Posting($store, $access, $locks, $now, $damageIndices, $evidenceIndices);
        $inventory = new InventoryRead($store, $access, $now);
        $result = match ($command) {
            'POST /drafts', 'PUT /drafts/{id}', 'DELETE /drafts/{id}', 'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue' => $drafts->change($command, $id, $input, $draft, $locks, $places, $now, $session, $evidenceIndices, $submittedIndices),
            'POST /drafts/{id}/review' => $draftReviews->review($draft, $input, $places, $locks, $now, $baseline),
            'POST /drafts/{id}/receipt-lots' => $drafts->receiptLots($id, $input, $draft, $locks, $places, $now, $evidenceIndices, $submittedIndices),
            'POST /approvals' => $draftReviews->propose($binding === null ? null : [
                'draft_id' => $binding->draft_id, 'draft_version' => $binding->draft_version,
            ], $input, $places, $locks, $now),
            'POST /approvals/{id}/approve' => $approvals->approve($approval, $input['basisDigest'], $places, $locks, $now),
            'POST /uploads' => (new Media($store))->stage($input['digest'], $input['mediaType'], $upload, $access, $now),
            'POST /events/{E}/signed-evidence' => (new Media($store))->signedReceipt($target['E'], $input, $access, $now),
            'POST /print-jobs' => (new PrintJobs($store, $access, $now))->request($input, $scope, $session),
            'POST /reports' => (new Reports($store, $access))->request($input['filters'], $reportPlaces, $now),
            'POST /items' => $catalog->saveItem($input['id'], $input, $now, true, $submittedIndices),
            'PUT /items/{id}' => $catalog->saveItem($target['id'], $input, $now, false, $submittedIndices),
            'DELETE /items/{id}' => $catalog->deleteItem($id, $input['expectedVersion'], $now),
            'PUT /operator/catalog/categories/{id}/archive' => (new CatalogMaintenance($store, $access))->archiveCategory($id, $input['expectedVersion'], $now),
            'POST /catalog/categories', 'PUT /catalog/categories/{id}', 'DELETE /catalog/categories/{id}' => (new CatalogMaintenance($store, $access))->category($command, $id, $input, $now),
            'POST /catalog/unit-categories', 'PUT /catalog/unit-categories/{code}', 'POST /catalog/units', 'PUT /catalog/units/{code}' => (new CatalogMaintenance($store, $access))->unit($command, $target['code'] ?? $input['code'], $input, $now),
            'POST /lots' => $catalog->saveLot($input['id'], $input, $now, true),
            'PUT /lots/{id}' => $catalog->saveLot($target['id'], $input, $now, false),
            'POST /units/tracked' => $catalog->saveUnit($input, $now),
            'PUT /units/tracked/{id}' => (new Identifiers($store, $access))->updateSerial($id, $input, $now),
            'PUT /identifiers/{kind}/{id}/barcodes' => (new Identifiers($store, $access))->replaceBarcodes($target['kind'], $id, $input['barcodes'], $now),
            'POST /places', 'PUT /places/{id}', 'DELETE /places/{id}' => (new PlaceMaintenance($store, $access))->write($command, $id, $input, $locks, $now),
            'POST /people/members', 'PUT /people/members/{id}', 'POST /people/attributions', 'PUT /people/attributions/{id}',
            'POST /activities/types', 'PUT /activities/types/{id}', 'DELETE /activities/types/{id}',
            'POST /activities', 'PUT /activities/{id}', 'DELETE /activities/{id}' => (new People($store, $access))->write($command, $id, $input, $now),
            'PUT /preferences/destinations/{kind}' => (new Destinations($store, $access))->save($target['kind'], $input['placeId'], $locks, $now),
            'PUT /preferences/display' => (new DisplayPreferences($store, $access))->save($input, $now),
            'PUT /operator/preferences/display' => (new DisplayPreferences($store, $access))->saveOperator($input, $now),
            'PUT /operator/preferences/date-range' => (new DisplayPreferences($store, $access))->saveDateRange($input, $now),
            'POST /openings/declare' => $inventory->posted($posting->declareOpening($input)),
            'POST /places/{id}/retire' => (new Places($store, $access))->retire($target['id'], $places, $locks, $input['expectedRevision'], $now),
            'POST /rooms/{id}/go-live' => (new Commissioning($store, $access, $locks, $now))->goLive($target['id'], $input['expectedRevision'], $places),
            'POST /openings/replace' => (new Commissioning($store, $access, $locks, $now))->opening($input, $places, $submittedIndices),
            'POST /counts' => $workflows->preview($input, $submittedIndices, $baseline),
            'POST /counts/{id}/confirm' => $inventory->posted($workflows->confirm($target['id'], $input['reviewDigest'])),
            'POST /events/{E}/corrections' => $inventory->posted($posting->correction($target['E'], $input, $submittedIndices)),
            'POST /custody-recoveries' => $inventory->posted($posting->recover($input)),
            'PUT /admin/grants' => (new GrantReplacement($store, $access))->grants($input, $now, $submittedIndices),
            default => $inventory->posted($posting->basic(self::kind($command), $input, $places)),
        };
        if ($binding !== null && isset($result['eventId'])) {
            $draftReviews->complete($binding, $result['eventId']);
        }
        $status = match (true) {
            in_array($command, ['POST /drafts/{id}/queue', 'POST /reports', 'POST /print-jobs'], true) => 202,
            str_starts_with($command, 'PUT '), str_starts_with($command, 'DELETE '),
            in_array($command, ['POST /places/{id}/retire', 'POST /rooms/{id}/go-live', 'POST /drafts/{id}/receipt-lots'], true) => 200,
            default => 201,
        };

        $targets = $scope->targets();
        if (($result['deleted'] ?? false) && in_array($command, [
            'DELETE /items/{id}', 'DELETE /places/{id}', 'DELETE /catalog/categories/{id}', 'DELETE /activities/types/{id}', 'DELETE /activities/{id}',
        ], true)) {
            $targets['deleted'] = ['kind' => match ($command) {
                'DELETE /items/{id}' => 'item', 'DELETE /places/{id}' => 'place',
                'DELETE /catalog/categories/{id}' => 'category', 'DELETE /activities/types/{id}' => 'activity_type',
                default => 'activity',
            }, 'id' => $id];
            $targets['placeIds'] = array_values(array_diff($targets['placeIds'], [$id]));
            $targets['itemIds'] = array_values(array_diff($targets['itemIds'], [$id]));
            $targets['resourceRefs'] = array_values(array_filter($targets['resourceRefs'] ?? [],
                static fn ($ref) => $ref['id'] !== $id));
        }
        $summary = match ($command) {
            'POST /places', 'PUT /places/{id}' => $result,
            'PUT /preferences/destinations/{kind}' => $result['place'],
            default => null,
        };
        if ($summary !== null) {
            $visiblePath = (new Places($store, $access))->visiblePath($summary['id']);
            $disclosed = array_filter([$summary['id'], $summary['parentId'], $summary['roomId'] ?? null, ...$visiblePath]);
            $targets['placeIds'] = array_values(array_unique([...$targets['placeIds'], ...$disclosed]));
            sort($targets['placeIds'], SORT_STRING);
        }
        $createdKind = match ($command) {
            'POST /catalog/categories' => 'category',
            'POST /people/members', 'POST /people/attributions', 'POST /activities/types', 'POST /activities' => People::table($command),
            default => null,
        };
        if ($createdKind !== null) {
            $targets['resourceRefs'][] = ['kind' => $createdKind, 'id' => $id];
        }
        if (isset($result['attachmentIds'])) {
            $targets['attachmentIds'] = $result['attachmentIds'];
        }
        if ($command === 'POST /events/{E}/signed-evidence') {
            $targets['attachmentIds'] = [$result['attachmentId']];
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
        if ($command === 'POST /drafts/{id}/receipt-lots') {
            foreach ($result['input']['lines'] as $line) {
                foreach ($line['allocations'] as $allocation) {
                    if ($allocation['lotId'] !== null) {
                        $targets['resourceRefs'][] = ['kind' => 'lot', 'id' => $allocation['lotId']];
                    }
                }
            }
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
     * @param  class-string<ReportEndpoints|ExportEndpoints|MediaEndpoints|NotificationEndpoints>  $endpoint
     * @param  array<string, string>  $target
     * @param  array<array-key, mixed>  $input
     */
    public function executeM4(Store $store, Access $access, ExecutionContext $hooks, string $endpoint, string $command,
        array $target, array $input, string $key, int $attempt, ?string $upload, ?string $session): CommandResult
    {
        $receipt = ['actor_id' => $access->actor, 'command' => $command, 'request_key' => $key];
        $store->guard('receipt', Wire::canonical(array_values($receipt)));
        $hooks->gate('After-Claim');
        $stored = $store->table('request_receipt')->where($receipt)->first();
        $retained = $stored === null ? null : json_decode($stored->targets, true, 512, JSON_THROW_ON_ERROR);
        $access->lockTopology();
        $targets = $endpoint::targets($store, $access, $command, $target, $input, $hooks->now(), $retained);
        if ($stored !== null) {
            $this->requireMatchingReceipt($stored, $command, $target, $input, 'KEY_CONFLICT');
            $access->assertSessionAt($hooks->now());

            return new CommandResult(json_decode($stored->response, false, 512, JSON_THROW_ON_ERROR)->data, $stored->http_status, replayed: true);
        }
        $hooks->gate('After-Guards');
        $result = $endpoint::write($store, $access, $command, $target, $input, $hooks->now(), $session, $upload);
        if ($endpoint === ExportEndpoints::class) {
            $targets['exportId'] = ((array) $result->data)['id'];
        }
        $store->table('request_receipt')->insert($receipt + [
            'digest' => self::digest($command, $target, $input), 'targets' => Wire::canonical((object) $targets),
            'response' => Wire::canonical(['data' => $result->data]), 'http_status' => $result->status,
        ]);
        $hooks->gate('Before-Commit');
        $access->assertSessionAt($hooks->now());
        $hooks->fault($attempt);

        return $result;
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
