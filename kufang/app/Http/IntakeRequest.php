<?php

namespace App\Http;

use App\Domain\Access\Access;
use App\Domain\Commissioning\Commissioning;
use App\Domain\Intake\Admission;
use App\Domain\Intake\IntakeEvidence;
use App\Domain\Intake\IntakeInput;
use App\Domain\Intake\IntakePlans;
use App\Domain\Intake\IntakeScope;
use App\Domain\Intake\Token;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\DatabaseFailure;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

final class IntakeRequest
{
    public const EVIDENCE = 'POST /intake/evidence';

    public const GO_LIVE = 'POST /intake/rooms/{id}/go-live';

    public const STATUS = 'GET /intake/plans/{planId}/versions/{version}';

    public function handle(Request $request, string $command): Response
    {
        $read = in_array($command, ['POST /intake/basis', 'POST /intake/preview', self::STATUS], true);
        $now = null;
        try {
            $encoding = $request->headers->all('Content-Encoding');
            ApiError::require($encoding === [] || (count($encoding) === 1 && strtolower($encoding[0]) === 'identity'), 'UNSUPPORTED_MEDIA');
            $upload = $command === self::EVIDENCE ? IntakeEvidence::upload($request) : null;
            $body = $upload === null && $command !== self::STATUS ? $this->json($request) : null;
            $store = new Store;
            $hooks = ExecutionContext::for($store, $request);
            $now = $hooks->now();
            $digest = Token::digest($request);
            $actor = $store->db->transaction(function () use ($store, $hooks, $digest, $now): string {
                $store->db->statement('SET TRANSACTION READ ONLY');
                $store->db->statement('SET LOCAL ROLE kufang_app');

                return Admission::authorize($store, $hooks, $digest, $now);
            });
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $response = $store->db->transaction(function () use ($store, $hooks, $request, $command, $read, $body, $upload,
                        $digest, $actor, $attempt): Response {
                        $store->db->statement($read ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY'
                            : 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                        $store->db->statement('SET LOCAL ROLE kufang_app');
                        if (! $read) {
                            $store->db->statement("SET LOCAL lock_timeout = '10s'");
                        }
                        $access = Token::authenticate($store, $actor, $digest, $hooks, ! $read);
                        $plans = new IntakePlans($store, $access);
                        $body = $body === null ? null : Wire::parseBounded($body, IntakeInput::arrayLimit(...));
                        if ($read) {
                            $hooks->gate('Read-Snapshot');
                            $data = match ($command) {
                                'POST /intake/basis' => $plans->basis(IntakeInput::basis($body)),
                                'POST /intake/preview' => $plans->preview(IntakeInput::parse($body, false), $hooks->now()),
                                self::STATUS => $plans->status(Wire::normalize($request->route('planId'), 'uuid', '/planId'),
                                    $this->version($request->route('version'))),
                            };

                            return ApiResponse::data($data);
                        }
                        $target = [];
                        $input = match ($command) {
                            self::EVIDENCE => $this->evidence($request, $upload),
                            self::GO_LIVE => Wire::normalize($body, Wire::schema('POST /rooms/{id}/go-live')),
                            IntakePlans::APPLY => IntakeInput::parse($body, true),
                            default => throw new \LogicException('Unknown intake write'),
                        };
                        if ($command === self::GO_LIVE) {
                            $target['id'] = Wire::normalize($request->route('id'), 'uuid', '/id');
                        }
                        $key = CommandInput::requestKey($request, $command);
                        $verify = static fn (string $at) => Token::recheck($store, $actor, $digest, $at);
                        $result = $input instanceof IntakeInput ? $plans->apply($input, $key, $hooks, $verify)
                            : $this->single($store, $access, $plans, $hooks, $command, $target, $input, $key, $upload, $verify);
                        if (! $result->replayed) {
                            $hooks->gate('Before-Commit');
                            $verify($hooks->now());
                            $hooks->fault($attempt);
                        }

                        return ApiResponse::data($result->data, $result->status, $result->replayed ? ['Idempotency-Replayed' => 'true'] : []);
                    });
                    if (! $read) {
                        $hooks->gate('After-Commit');
                    }

                    return $response;
                } catch (LostConnectionException $error) {
                    DatabaseFailure::report($error, $command);
                    throw new ApiError('RETRYABLE');
                } catch (PDOException $error) {
                    $state = (string) ($error->errorInfo[0] ?? $error->getCode());
                    if (in_array($state, ['40001', '40P01'], true) && $attempt < 2) {
                        continue;
                    }

                    return $this->databaseError($error, $command);
                }
            }
        } catch (ApiError $error) {
            $headers = $error->error === 'THROTTLED' ? ['Retry-After' => Admission::retryAfter($now)] : [];
            if (method_exists(Media::class, 'retryHeaders')) {
                $headers += Media::retryHeaders($request, $error);
            }

            return ApiResponse::error($error, $headers);
        } catch (LostConnectionException|PDOException $error) {
            return $this->databaseError($error, $command);
        }

        throw new \LogicException('Intake transaction attempts exhausted');
    }

    private function json(Request $request): string
    {
        $body = IntakeEvidence::body($request);
        $contentType = $request->headers->all('Content-Type');
        ApiError::require(count($contentType) === 1
            && preg_match('/\Aapplication\/json(?:[ \t]*;[ \t]*charset=(?:utf-8|"utf-8"))?\z/i', trim($contentType[0])),
            'UNSUPPORTED_MEDIA');

        ApiError::require(json_validate($body), 'BAD_JSON');

        return $body;
    }

    private function version(mixed $value): int
    {
        ApiError::require(is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1, 'INVALID_FIELD', '/version');

        return Wire::normalize((int) $value, 'version', '/version');
    }

    /**
     * @param  array<array-key, mixed>  $upload
     * @return array<array-key, mixed>
     */
    private function evidence(Request $request, array $upload): array
    {
        $headers = $request->headers->all('X-Content-Sha256');
        $digest = Wire::normalize(count($headers) === 1 ? $headers[0] : null, 'digest', '/digest');
        ApiError::require(hash_equals($digest, hash('sha256', $upload['bytes'])), 'INVALID_FIELD', '/digest');

        return ['digest' => $digest, 'mediaType' => $upload['type']];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<array-key, mixed>  $target
     * @param  array<array-key, mixed>  $upload
     */
    private function single(Store $store, Access $access, IntakePlans $plans, ExecutionContext $hooks, string $command,
        array $target, array $input, string $key, ?array $upload, callable $verify): CommandResult
    {
        $receiptKey = ['actor_id' => $access->actor, 'command' => $command, 'request_key' => $key];
        $store->guard('receipt', Wire::canonical(array_values($receiptKey)));
        $hooks->gate('After-Claim');
        $stored = $store->table('request_receipt')->where($receiptKey)->first();
        $id = $target['id'] ?? null;
        $places = $locks = [];
        if ($id !== null) {
            $access->lockTopology();
            $access->visiblePlace($id);
            $places = $access->descendants($id, true, true);
            foreach ($places as $place) {
                $access->visiblePlace($place);
            }
            $locks = $access->lockPlaces($places, [$id]);
        }
        $digest = IntakePlans::digest($command, $target, $input);
        if ($stored !== null) {
            $scope = json_decode($stored->targets, true, 512, JSON_THROW_ON_ERROR);
            IntakeScope::visibleStored($access, $store, $scope['intakeScope'] ?? []);
            if (isset($scope['uploadId'])) {
                ApiError::require($store->table('staged_upload')->where(['id' => $scope['uploadId'], 'actor_id' => $access->actor])->exists(), 'NOT_FOUND');
            }
            ApiError::require(hash_equals($stored->digest, $digest), 'KEY_CONFLICT');
            $verify($hooks->now());

            return IntakePlans::replay($stored);
        }
        $hooks->gate('After-Guards');
        $now = $hooks->now();
        $verify($now);
        if ($id === null) {
            $data = (new Media($store))->stage($input['digest'], $input['mediaType'], $upload['bytes'], $access, $now);
            $scope = ['uploadId' => $data['uploadId']];
            $status = 201;
        } else {
            $data = (new Commissioning($store, $access, $locks, $now))->goLive($id, $input['expectedRevision'], $places);
            $scope = ['intakeScope' => ['place' => array_values(array_unique([$id, ...$places]))]];
            $status = 200;
        }
        $plans->record($receiptKey, $digest, $data, $status, $scope);

        return new CommandResult($data, $status);
    }

    private function databaseError(PDOException|LostConnectionException $error, string $command): Response
    {
        $correlation = DatabaseFailure::report($error, $command);
        $state = $error instanceof PDOException ? (string) ($error->errorInfo[0] ?? $error->getCode()) : '';
        if (in_array($state, ['40001', '40P01', '55P03'], true) || str_starts_with($state, '57P') || str_starts_with($state, '08')
            || $error instanceof LostConnectionException || (new LostConnectionDetector)->causedByLostConnection($error->getPrevious() ?? $error)) {
            return ApiResponse::error(new ApiError('RETRYABLE'));
        }
        if ($state === '23505') {
            return ApiResponse::error(new ApiError('IDENTITY_CONFLICT'));
        }

        return ApiResponse::internal($correlation);
    }
}
