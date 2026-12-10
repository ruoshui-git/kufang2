<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Access\Session;
use App\Domain\Media\Media;
use App\Domain\Notifications\PushDevices;
use App\Domain\Print\PrintJobs;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\DatabaseFailure;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandBus;
use App\Http\M4\Endpoints;
use App\Http\M4\MediaEndpoints;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

final class ApiRequest
{
    /**
     * @param  null|callable(Store, Access, string, array<string, string>, Request, string): array<array-key, mixed>  $read
     */
    public function handle(Request $request, string $command, ?callable $read = null): Response
    {
        try {
            $recoverLogoutToken = $command === 'POST /session/logout-token';
            $write = ! $recoverLogoutToken && ! str_starts_with($command, 'GET ');
            $endpoint = $write ? null : Endpoints::forCommand($command);
            $upload = match ($command) {
                'POST /uploads' => Media::upload($request),
                'POST /media/uploads' => MediaEndpoints::upload($request),
                default => null,
            };
            $body = ($write || $recoverLogoutToken) && $upload === null && $command !== 'DELETE /session' ? CommandInput::transport($request) : null;
            $grantTarget = $command === 'PUT /admin/grants' ? CommandInput::tentativeAccount($body) : null;
            $store = new Store;
            $hooks = ExecutionContext::for($store, $request);
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $response = $store->db->transaction(function () use ($store, $hooks, $request, $grantTarget, $command, $write, $body, $attempt, $upload, $read, $endpoint): Response {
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
                        if ($command === 'POST /session/logout-token') {
                            return Session::recoverLogoutToken($request, $access, $body);
                        }
                        if ($command === 'DELETE /session') {
                            return (new Session($store, $hooks))->logout($request, $access);
                        }
                        $target = [];
                        foreach ($request->route()->parameters() as $key => $value) {
                            $rule = match ($key) {
                                'E' => 'event',
                                'code' => 'nonempty',
                                'parentType' => 'nonempty',
                                'id' => match ($request->route('parentType')) {
                                    'event' => 'event',
                                    'room', null => 'uuid',
                                    default => 'nonempty',
                                },
                                'kind' => str_contains($command, '/preferences/') ? 'receipt|transfer' : 'item|place|lot|unit',
                                default => 'uuid',
                            };
                            $target[$key] = Wire::normalize($value, $rule, '/'.$key);
                        }
                        if (! $write) {
                            $hooks->gate('Read-Snapshot');

                            if ($endpoint !== null) {
                                $data = $endpoint::read($store, $access, $command, $target, $request, $hooks->now());

                                return $data instanceof Response ? $data : ApiResponse::data($data);
                            }
                            if (str_starts_with($command, 'GET /attachments/')) {
                                return (new Media($store))->delivery($target['id'], str_ends_with($command, '/thumbnail'), $access);
                            }
                            if ($command === 'GET /print-jobs/{id}/pdf') {
                                return (new PrintJobs($store, $access, $hooks->now()))->download($target['id']);
                            }

                            $read ??= InventoryQueries::read(...);

                            return ApiResponse::data($read($store, $access, $command, $target, $request, $hooks->now()));
                        }
                        if ($upload !== null) {
                            $digest = Wire::normalize($request->header('X-Content-Sha256'), 'digest', '/digest');
                            ApiError::require(hash_equals($digest, hash('sha256', $upload['bytes'])), 'INVALID_FIELD', '/digest');
                            $body = (object) ['digest' => $digest, 'mediaType' => $upload['type']];
                        }
                        $writer = Endpoints::forWrite($command);
                        if ($writer !== null) {
                            $input = $writer::normalize($command, $body);
                            $key = CommandInput::requestKey($request, $command);
                            $result = (new CommandBus)->executeM4($store, $access, $hooks, $writer, $command, $target, $input,
                                $key, $attempt, $upload['bytes'] ?? null, Session::tokenDigest($request));

                            $response = ApiResponse::data($result->data, $result->status, $result->replayed ? ['Idempotency-Replayed' => 'true'] : []);
                            if ($command === 'POST /push/devices' && ! $result->replayed) {
                                $response->withCookie((new PushDevices($store, $access))->provisionProof((string) ((array) $result->data)['id']));
                            }

                            return $response;
                        }
                        $input = CommandInput::normalize($command, $body);
                        ApiError::require(! isset($target['code'], $input['code']) || $target['code'] === $input['code'], 'INVALID_FIELD', '/code');
                        $key = CommandInput::requestKey($request, $command);
                        if ($command !== 'PUT /drafts/{id}') {
                            Wire::limitAllocations($input['input']['correction'] ?? $input['input'] ?? $input);
                        }

                        $submittedIndices = CommandInput::submittedIndices($command, $body);
                        $damageIndices = CommandInput::damageIndices($body);

                        $result = (new CommandBus)->execute($store, $access, $hooks, $command, $target, $input, $key, $attempt,
                            $submittedIndices, $damageIndices, CommandInput::evidenceIndices($command, $body),
                            $upload['bytes'] ?? null, Session::tokenDigest($request), $participants);

                        return ApiResponse::data($result->data, $result->status, $result->replayed ? ['Idempotency-Replayed' => 'true'] : []);
                    });
                    if ($write) {
                        $hooks->gate('After-Commit');
                    }

                    return $response;
                } catch (LostConnectionException $exception) {
                    DatabaseFailure::report($exception, $command);
                    throw new ApiError('RETRYABLE');
                } catch (PDOException $exception) {
                    $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                    if (in_array($state, ['40001', '40P01'], true) && $attempt < 2) {
                        continue;
                    }
                    $correlationId = DatabaseFailure::report($exception, $command);
                    if (str_starts_with($state, '57P') || str_starts_with($state, '08')
                        || (new LostConnectionDetector)->causedByLostConnection($exception->getPrevious() ?? $exception)) {
                        throw new ApiError('RETRYABLE');
                    }
                    if (in_array($state, ['40001', '40P01', '55P03'], true)) {
                        throw new ApiError('RETRYABLE');
                    }
                    if ($state === '23505') {
                        throw new ApiError('IDENTITY_CONFLICT');
                    }

                    return ApiResponse::internal($correlationId);
                }
            }
        } catch (ApiError $error) {
            return ApiResponse::error($error, Media::retryHeaders($request, $error));
        }

        throw new \LogicException('Transaction attempts exhausted');
    }
}
