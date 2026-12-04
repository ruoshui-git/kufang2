<?php

namespace App;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDOException;
use stdClass;

final class Api
{
    public const READS = [
        '/items/{id}', '/scan', '/places/{id}', '/loans/{E}', '/events/{E}',
        '/balances', '/fefo', '/losses', '/holdings', '/session',
    ];

    public const WRITES = [
        'POST /items', 'PUT /items/{id}', 'POST /lots', 'PUT /lots/{id}', 'POST /units/tracked',
        'POST /places/{id}/retire', 'POST /receipts', 'POST /issues', 'POST /transfers',
        'POST /loans', 'POST /settlements', 'POST /damage', 'POST /repairs',
        'POST /custody-recoveries', 'POST /events/{E}/corrections', 'POST /counts',
        'POST /counts/{id}/confirm', 'POST /openings/replace', 'POST /rooms/{id}/go-live',
        'PUT /admin/grants', 'POST /session', 'DELETE /session',
    ];

    public function handle(Request $request, string $command): JsonResponse
    {
        try {
            $write = ! str_starts_with($command, 'GET ');
            $body = $write && $command !== 'DELETE /session' ? $this->transport($request) : null;
            $grantTarget = $command === 'PUT /admin/grants' ? $this->tentativeAccount($body) : null;
            $store = new Store;
            $hooks = new Harness($store, $request);
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $response = $store->db->transaction(function () use ($store, $hooks, $request, $grantTarget, $command, $write, $body, $attempt): JsonResponse {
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
                        $access = Access::authenticate($store, $request, $hooks, $write, $grantTarget, $command === 'DELETE /session');
                        if ($command === 'DELETE /session') {
                            return (new Session($store, $hooks))->logout($request, $access);
                        }
                        $target = [];
                        foreach ($request->route()->parameters() as $key => $value) {
                            $target[$key] = Wire::normalize($value, $key === 'E' ? 'event' : 'uuid', '/'.$key);
                        }
                        if (! $write) {
                            $hooks->gate('Read-Snapshot');

                            return $this->json($this->read($store, $access, $command, $target, $request, $hooks->now()));
                        }
                        $input = Wire::normalize($body, Wire::schema($command));
                        $key = Wire::normalize($request->header('Idempotency-Key'), 'uuid', '/Idempotency-Key');
                        $this->limits($input);

                        $submittedIndices = $this->submittedIndices($command, $body);
                        $damageIndices = $this->damageIndices($body);

                        return $this->write($store, $access, $hooks, $command, $target, $input, $key, $attempt, $submittedIndices, $damageIndices);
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

    private function write(Store $store, Access $access, Harness $hooks, string $command, array $target, array $input, string $key, int $attempt, array $submittedIndices, array $damageIndices): JsonResponse
    {
        $digest = Wire::digest(['contractVersion' => 1, 'command' => $command, 'target' => (object) $target, 'input' => (object) $input]);
        $receipt = ['actor_id' => $access->actor, 'command' => $command, 'request_key' => $key];
        $store->guard('receipt', Wire::canonical(array_values($receipt)));
        $hooks->gate('After-Claim');
        $receiptRow = $store->table('request_receipt')->where($receipt)->first();
        if (str_starts_with($command, 'POST /counts')) {
            $countId = $target['id'] ?? $input['id'];
            $store->guard('count', $countId);
            if ($receiptRow === null) {
                $store->table('count_session')->where('id', $countId)->lockForUpdate()->first();
            }
        }
        $scope = new WriteScope($store, $access);
        $scope->discover($command, $input, $target);
        if ($receiptRow !== null) {
            WriteScope::visibleStored($store, $access, json_decode($receiptRow->targets, true, 512, JSON_THROW_ON_ERROR));
            $data = json_decode($receiptRow->response, false, 512, JSON_THROW_ON_ERROR)->data;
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
        if (in_array($command, ['POST /counts', 'POST /openings/replace'], true)) {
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
        $workflows = new Workflows($store, $access, $locks, $now);
        $posting = new Posting($store, $access, $locks, $now, $damageIndices);
        $inventory = new InventoryRead($store, $access, $now);
        $result = match ($command) {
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
        $status = str_starts_with($command, 'PUT ') || in_array($command, ['POST /places/{id}/retire', 'POST /rooms/{id}/go-live'], true) ? 200 : 201;

        $targets = $scope->targets();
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
