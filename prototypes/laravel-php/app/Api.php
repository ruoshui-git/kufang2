<?php

namespace App;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDOException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class Api
{
    public const READS = [
        '/items/{id}', '/scan', '/places/{id}', '/loans/{E}', '/events/{E}',
        '/balances', '/fefo', '/losses', '/holdings', '/session',
        '/counts/{id}', '/drafts/{id}', '/approvals/{id}', '/reports/{id}', '/jobs/{E}',
        '/attachments/{id}/original', '/attachments/{id}/thumbnail',
    ];

    public const WRITES = [
        'POST /items', 'PUT /items/{id}', 'POST /lots', 'PUT /lots/{id}', 'POST /units/tracked',
        'POST /places/{id}/retire', 'POST /receipts', 'POST /issues', 'POST /transfers',
        'POST /loans', 'POST /settlements', 'POST /damage', 'POST /repairs',
        'POST /custody-recoveries', 'POST /events/{E}/corrections', 'POST /counts',
        'POST /counts/{id}/confirm', 'POST /openings/replace', 'POST /rooms/{id}/go-live',
        'PUT /admin/grants', 'POST /session', 'DELETE /session',
        'POST /drafts', 'PUT /drafts/{id}', 'DELETE /drafts/{id}',
        'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue',
        'POST /approvals', 'POST /approvals/{id}/approve', 'POST /uploads', 'POST /reports',
    ];

    public function handle(Request $request, string $command): Response
    {
        try {
            $write = ! str_starts_with($command, 'GET ');
            $upload = $command === 'POST /uploads' ? Media::upload($request) : null;
            $body = $write && $upload === null && $command !== 'DELETE /session' ? $this->transport($request) : null;
            $grantTarget = $command === 'PUT /admin/grants' ? $this->tentativeAccount($body) : null;
            $store = new Store;
            $hooks = new Harness($store, $request);
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $response = $store->db->transaction(function () use ($store, $hooks, $request, $grantTarget, $command, $write, $body, $attempt, $upload): Response {
                        if ($write) {
                            $store->db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                            $store->db->statement("SET LOCAL lock_timeout = '10s'");
                        } else {
                            $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                        }
                        $store->db->statement('SET LOCAL ROLE kufang_app');
                        if ($command === 'POST /session') {
                            return (new Session($store, $hooks))->login($request, $body);
                        }
                        $participants = [];
                        if ($command === 'POST /approvals/{id}/approve') {
                            $id = $request->route('id');
                            if (is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id)) {
                                $proposer = $store->table('approval')->where('id', $id)->value('proposer_id');
                                if ($proposer !== null) {
                                    $participants[] = $proposer;
                                }
                            }
                        }
                        $access = Access::authenticate($store, $request, $hooks, $write, $grantTarget, $command === 'DELETE /session', $participants);
                        if ($command === 'DELETE /session') {
                            return (new Session($store, $hooks))->logout($request, $access);
                        }
                        $target = [];
                        foreach ($request->route()->parameters() as $key => $value) {
                            $target[$key] = Wire::normalize($value, $key === 'E' ? 'event' : 'uuid', '/'.$key);
                        }
                        if (! $write) {
                            $hooks->gate('Read-Snapshot');

                            if (str_starts_with($command, 'GET /attachments/')) {
                                return (new Media($store))->delivery($target['id'], str_ends_with($command, '/thumbnail'), $access);
                            }

                            return $this->json($this->read($store, $access, $command, $target, $request, $hooks->now()));
                        }
                        if ($upload !== null) {
                            $digest = Wire::normalize($request->header('X-Content-Sha256'), 'digest', '/digest');
                            ApiError::require(hash_equals($digest, hash('sha256', $upload['bytes'])), 'INVALID_FIELD', '/digest');
                            $body = (object) ['digest' => $digest, 'mediaType' => $upload['type']];
                        }
                        $input = $this->normalize($command, $body);
                        $key = $this->requestKey($request, $command);
                        if ($command !== 'PUT /drafts/{id}') {
                            $this->limits($input['input']['correction'] ?? $input['input'] ?? $input);
                        }

                        $submittedIndices = $this->submittedIndices($command, $body);
                        $damageIndices = $this->damageIndices($body);

                        return $this->write($store, $access, $hooks, $command, $target, $input, $key, $attempt,
                            $submittedIndices, $damageIndices, $body, $upload['bytes'] ?? null, Session::tokenDigest($request), $participants);
                    });
                    if ($write) {
                        $hooks->gate('After-Commit');
                    }

                    return $response;
                } catch (LostConnectionException) {
                    throw new ApiError('RETRYABLE');
                } catch (PDOException $exception) {
                    $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                    if (in_array($state, ['40001', '40P01'], true) && $attempt < 2) {
                        continue;
                    }
                    if (str_starts_with($state, '57P') || str_starts_with($state, '08')
                        || (new LostConnectionDetector)->causedByLostConnection($exception->getPrevious() ?? $exception)) {
                        throw new ApiError('RETRYABLE');
                    }
                    throw match ($state) {
                        '40001', '40P01', '55P03' => new ApiError('RETRYABLE'),
                        '23505' => new ApiError('IDENTITY_CONFLICT'),
                        default => $exception,
                    };
                }
            }
        } catch (ApiError $error) {
            return new JsonResponse(['error' => ['code' => $error->error, 'field' => $error->field]], $error->status(), ['Cache-Control' => 'private, no-store']);
        }

        throw new \LogicException('Transaction attempts exhausted');
    }

    private function requestKey(Request $request, string $command): string
    {
        try {
            return Wire::normalize($request->header('Idempotency-Key'), 'uuid', '/Idempotency-Key');
        } catch (ApiError $error) {
            // An invalid header on draft update has no JSON body pointer.
            throw $command === 'PUT /drafts/{id}' ? new ApiError($error->error) : $error;
        }
    }

    private function normalize(string $command, mixed $body): array
    {
        $schema = match ($command) {
            'POST /drafts' => ['id' => 'uuid', 'kind' => 'receipt|issue|transfer', 'input' => 'body'],
            'PUT /drafts/{id}' => ['expectedVersion' => 'version', 'input' => 'body'],
            'DELETE /drafts/{id}', 'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue' => ['expectedVersion' => 'version'],
            'POST /approvals' => ['id' => 'uuid', 'command' => 'dispose|stock_loss|count_confirm|correction', 'input' => 'body'],
            'POST /approvals/{id}/approve' => ['basisDigest' => 'digest'],
            'POST /reports' => ['filters' => Wire::FILTER],
            'POST /uploads' => ['digest' => 'digest', 'mediaType' => 'image/jpeg|image/png'],
            default => Wire::schema($command),
        };
        $input = Wire::normalize($body, $schema);
        if ($command === 'POST /drafts') {
            $input['input'] = Wire::normalize($input['input'], Wire::schema(Drafts::command($input['kind'])), '/input');
        } elseif ($command === 'POST /approvals') {
            $schema = match ($input['command']) {
                'dispose', 'stock_loss' => array_replace(Wire::schema('POST /issues'), [
                    'purpose' => $input['command'] === 'dispose' ? 'literal:dispose' : 'literal:loss',
                ]),
                'count_confirm' => ['countId' => 'uuid', 'reviewDigest' => 'digest'],
                'correction' => ['originalId' => 'event', 'correction' => array_replace(
                    Wire::schema('POST /events/{E}/corrections'), ['mode' => 'reverse|adjust'],
                )],
                default => throw new ApiError('INVALID_FIELD', '/command'),
            };
            $input['input'] = Wire::normalize($input['input'], $schema, '/input');
        }

        return $input;
    }

    private function tentativeAccount(mixed $body): ?string
    {
        try {
            return Wire::normalize($body->accountId ?? null, 'uuid');
        } catch (ApiError) {
            return null;
        }
    }

    private function transport(Request $request): mixed
    {
        $body = $request->getContent();
        ApiError::require(strlen($body) <= 16 * 1024 * 1024, 'LIMIT');
        $contentType = strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0]));
        ApiError::require($contentType === 'application/json', 'UNSUPPORTED_MEDIA');

        return Wire::parse($body);
    }

    private function submittedIndices(string $command, stdClass $body): array
    {
        $field = match ($command) {
            'POST /counts' => 'observations',
            'POST /openings/replace' => 'targets',
            'POST /events/{E}/corrections' => 'adjustments',
            'PUT /admin/grants' => 'grants',
            default => null,
        };
        if ($field === null) {
            return [];
        }
        $rowRule = Wire::schema($command)[$field][1];
        $indices = [];
        foreach ($body->{$field} ?? [] as $index => $submitted) {
            $row = Wire::normalize($submitted, $rowRule);
            $indices[Wire::canonical($row['key'] ?? $row)] = $index;
        }

        return $indices;
    }

    private function damageIndices(stdClass $body): array
    {
        $indices = [];
        foreach ($body->lines ?? [] as $lineIndex => $line) {
            foreach ($line->allocations ?? [] as $allocationIndex => $allocation) {
                foreach ($allocation->damageFrom ?? [] as $index => $source) {
                    $indices["/lines/$lineIndex/allocations/$allocationIndex/damageFrom"][$source->deltaId] = $index;
                }
            }
        }
        foreach ($body->adjustments ?? [] as $rowIndex => $row) {
            foreach ($row->damageFrom ?? [] as $index => $source) {
                $indices["/adjustments/$rowIndex/damageFrom"][$source->deltaId] = $index;
            }
        }

        return $indices;
    }

    private function limits(array $input): void
    {
        $count = 0;
        foreach ($input['lines'] ?? [] as $line) {
            $count += isset($line['allocations']) ? count($line['allocations']) : 1;
        }
        ApiError::require($count <= 5000, 'LIMIT');
    }

    public function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array
    {
        $catalog = new Catalog($store, $access);
        $inventory = new InventoryRead($store, $access, $now);
        $query = '';
        if ($command === 'GET /scan') {
            $query = Wire::normalize((object) $this->query($request), ['code' => 'nonempty'])['code'];
        }
        $filter = in_array($command, ['GET /balances', 'GET /fefo', 'GET /holdings', 'GET /losses'], true)
            ? $this->filter($command, $request) : [];

        return match ($command) {
            'GET /session' => $access->session(),
            'GET /drafts/{id}' => (new Drafts($store, $access))->read($target['id']),
            'GET /approvals/{id}' => (new Approvals($store, $access))->read($target['id']),
            'GET /reports/{id}' => (new Reports($store, $access))->report($target['id']),
            'GET /jobs/{E}' => Worker::job($store, $access, $target['E']),
            'GET /counts/{id}' => (new Workflows($store, $access, [], $now))->review($target['id']),
            'GET /items/{id}' => $catalog->item($target['id']),
            'GET /places/{id}' => $catalog->place($target['id']),
            'GET /scan' => $catalog->scan($query),
            'GET /loans/{E}' => $inventory->loan($target['E']),
            'GET /events/{E}' => $inventory->event($target['E']),
            'GET /balances' => $inventory->balances($filter),
            'GET /fefo' => $inventory->browse($filter, 0, null, true),
            'GET /losses' => $inventory->losses($filter['placeId'], $filter['asOf']),
            'GET /holdings' => $inventory->browse(array_diff_key($filter, ['limit' => 0, 'cursor' => 0]), $filter['limit'], $filter['cursor'], false),
            default => throw new ApiError('NOT_FOUND'),
        };
    }

    private function query(Request $request): array
    {
        $query = [];
        $raw = (string) $request->server('QUERY_STRING');
        if ($raw === '') {
            return [];
        }
        foreach (explode('&', $raw) as $member) {
            [$name, $value] = array_pad(explode('=', $member, 2), 2, '');
            $key = urldecode($name);
            $query[$key] = array_key_exists($key, $query) ? [] : urldecode($value);
        }

        return $query;
    }

    private function filter(string $command, Request $request): array
    {
        $query = $this->query($request);
        $basic = ['placeId' => 'uuid', 'itemId' => 'uuid', 'asOf' => '?instant'];
        if ($command === 'GET /losses') {
            unset($basic['itemId']);
        }
        if ($command !== 'GET /holdings') {
            $filter = Wire::normalize((object) $query, $basic);

            return $filter + array_fill_keys(array_keys(Wire::FILTER), null);
        }
        $query['limit'] ??= '50';

        return Wire::normalize((object) $query, Wire::FILTER + ['cursor' => '?text', 'limit' => 'pageLimit']);
    }

    private function write(Store $store, Access $access, Harness $hooks, string $command, array $target, array $input, string $key, int $attempt, array $submittedIndices, array $damageIndices, stdClass $body, ?string $upload, ?string $session, array $participants): JsonResponse
    {
        $receipt = ['actor_id' => $access->actor, 'command' => $command, 'request_key' => $key];
        $store->guard('receipt', Wire::canonical(array_values($receipt)));
        $hooks->gate('After-Claim');
        $receiptRow = $store->table('request_receipt')->where($receipt)->first();
        $storedTargets = $receiptRow === null ? null : json_decode($receiptRow->targets, true, 512, JSON_THROW_ON_ERROR);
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
                    $this->limits($input['input']);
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
            foreach (['itemId' => 'item', 'lotId' => 'lot', 'unitId' => 'tracked_unit'] as $field => $table) {
                $scope->ref($table, $filter[$field]);
            }
        } else {
            $scope->discover($command, $input, $target);
        }
        $digest = Wire::digest(['contractVersion' => 1, 'command' => $command, 'target' => (object) $target, 'input' => (object) $input]);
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

            return $this->json($data, $receiptRow->http_status, ['Idempotency-Replayed' => 'true']);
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
        $evidenceBody = in_array($command, ['POST /drafts', 'PUT /drafts/{id}'], true) ? $body->input : $body;
        $evidenceIndices = [];
        foreach ($evidenceBody->evidence ?? [] as $index => $entry) {
            $evidenceIndices[$entry->uploadId] = $index;
        }

        $catalog = new Catalog($store, $access);
        $workflows = new Workflows($store, $access, $locks, $now);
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
            'POST /places/{id}/retire' => $catalog->retire($target['id'], $places, $locks, $input['expectedRevision'], $now),
            'POST /rooms/{id}/go-live' => $workflows->goLive($target['id'], $input['expectedRevision'], $places),
            'POST /openings/replace' => $workflows->opening($input, $places, $submittedIndices),
            'POST /counts' => $workflows->preview($input, $submittedIndices),
            'POST /counts/{id}/confirm' => $inventory->posted($workflows->confirm($target['id'], $input['reviewDigest'])),
            'POST /events/{E}/corrections' => $inventory->posted($posting->correction($target['E'], $input, $submittedIndices)),
            'POST /custody-recoveries' => $inventory->posted($posting->recover($input)),
            'PUT /admin/grants' => $catalog->grants($input, $now, $submittedIndices),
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

        return $this->json($result, $status);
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

    private function json(array|stdClass $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, $headers + ['Cache-Control' => 'private, no-store']);
    }
}
