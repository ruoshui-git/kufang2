<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use stdClass;

final class IntakePlans
{
    public const APPLY = 'POST /intake/apply';

    /** @var array<array-key, mixed> */
    private array $findings = [];

    private readonly IntakeEvidence $evidence;

    public function __construct(private readonly Store $store, private readonly Access $access)
    {
        $this->evidence = new IntakeEvidence($store, $access);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public function basis(array $input): array
    {
        $rooms = $catalog = $observations = $collections = $covers = [];
        $lineage = new IntakeLineage($this->store, new IntakeInput(['observations' => [], 'collections' => [], 'evidenceLinks' => []],
            null, '', [], []));
        $targetCount = 0;
        $transaction = isset($input['schemaVersion']);
        foreach ($transaction ? [] : $input['roomIds'] as $index => $id) {
            $this->access->visiblePlace($id);
            $room = $this->access->places[$id];
            ApiError::require($room->kind === 'room', 'NOT_FOUND');
            $places = $this->access->descendants($id, true, true);
            foreach ($places as $place) {
                $this->access->visiblePlace($place);
            }
            try {
                $targets = IntakeRooms::currentRows($this->store, $places, 1000 - $targetCount);
            } catch (ApiError $error) {
                throw new ApiError($error->error, '/roomIds/'.$index);
            }
            foreach ($targets as $target) {
                $this->visibleHolding($target['key']);
            }
            $targetCount += count($targets);
            $opening = IntakeRooms::latest($this->store, $id);
            $rooms[] = ['roomId' => $id, 'revision' => $room->revision, 'phase' => $room->phase,
                'openingEventId' => $opening === null ? null : (string) $opening->event_id, 'targets' => $targets];
        }
        $identities = [];
        foreach ($input['catalog'] as $index => $row) {
            $id = $row['id'] ?? $this->store->table('item_code')->where('code', $row['code'])->value('item_id');
            ApiError::require($id !== null, 'NOT_FOUND');
            $catalog[] = IntakeCatalog::read($this->store, $this->access, $row['entity'], $id);
            $key = $row['entity'].':'.$id;
            ApiError::require(! isset($identities[$key]), 'INVALID_FIELD', '/catalog/'.$index);
            $identities[$key] = true;
        }
        foreach ($input['collectionIds'] as $id) {
            $collection = $lineage->collection($id);
            ApiError::require($collection !== null, 'NOT_FOUND');
            $this->access->visiblePlace($collection->place_id);
            $collections[] = ['id' => $id, 'revision' => $collection->revision, 'sourceRevision' => $collection->source_revision];
        }
        foreach ($input['observationIds'] as $id) {
            $observation = $lineage->observation($id);
            ApiError::require($observation !== null, 'NOT_FOUND');
            $this->access->visiblePlace($observation->collection_place_id);
            if ($observation->place_id !== null) {
                $this->access->visiblePlace($observation->place_id);
            }
            if ($observation->item_id !== null) {
                $this->access->visibleItem($observation->item_id);
            }
            foreach (json_decode($observation->snapshot, true, 512, JSON_THROW_ON_ERROR)['reviewedTargets'] as $key) {
                $this->visibleHolding($key);
            }
            $observations[] = ['id' => $id, 'revision' => $observation->revision, 'sourceRevision' => $observation->source_revision];
        }
        foreach ($input['covers'] as $cover) {
            $this->access->visibleItem($cover['itemId']);
            if ($cover['placeId'] !== null) {
                $this->access->visiblePlace($cover['placeId']);
            }
            $covers[] = $cover + ['digest' => $this->evidence->cover($cover['itemId'], $cover['placeId'])];
        }

        $common = compact('catalog', 'observations', 'collections', 'covers');
        if ($transaction) {
            return $this->transactionBasis($input) + $common;
        }

        return ['rooms' => $rooms] + $common;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private function transactionBasis(array $input): array
    {
        $roomBasis = $placeBasis = $owners = [];
        foreach ($input['roomIds'] as $id) {
            $this->access->visiblePlace($id);
            $room = $this->access->places[$id];
            ApiError::require($room->kind === 'room', 'NOT_FOUND');
            $roomBasis[$id] = ['roomId' => $id, 'expectedRevision' => $room->revision, 'phase' => $room->phase];
        }
        foreach ($input['placeIds'] as $id) {
            $this->access->visiblePlace($id);
            $place = $this->access->places[$id];
            $room = $place->room_id;
            ApiError::require($room !== null, 'PLACE_INELIGIBLE');
            $this->access->visiblePlace($room);
            $owners[$room] = true;
            $placeBasis[$id] = ['placeId' => $id, 'roomId' => $room, 'expectedRevision' => $place->revision];
        }
        ApiError::require(array_fill_keys(array_keys($roomBasis), true) == $owners, 'INVALID_FIELD', '/roomIds');
        ksort($roomBasis, SORT_STRING);
        ksort($placeBasis, SORT_STRING);

        return ['roomBasis' => array_values($roomBasis), 'placeBasis' => array_values($placeBasis)];
    }

    /** @param array<array-key, mixed> $key */
    private function visibleHolding(array $key): void
    {
        foreach (['place' => 'placeId', 'item' => 'itemId', 'lot' => 'lotId', 'unit' => 'unitId'] as $entity => $field) {
            if ($key[$field] !== null) {
                IntakeCatalog::visibleReference($this->store, $this->access, $entity, $key[$field]);
            }
        }
    }

    public function status(string $id, int $version): stdClass
    {
        $row = $this->store->table('intake_plan_version as v')->join('intake_plan as p', 'p.id', '=', 'v.plan_id')
            ->where(['v.plan_id' => $id, 'v.version' => $version, 'p.account_id' => $this->access->actor])
            ->first(['v.scope', 'v.result']);
        ApiError::require($row !== null, 'NOT_FOUND');
        $this->visibleStored($row->scope);

        return json_decode($row->result, false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<array-key, mixed> */
    public function preview(IntakeInput $input, string $now): array
    {
        [$catalog, $lineage, $scope, $rooms] = $this->discover($input);
        $this->baselines($input, $catalog, $lineage, $rooms, true);
        $this->checks($input, $catalog, $lineage, $scope, $rooms, $now, true);
        if ($input->transaction()) {
            $transaction = new TransactionPlan($this->store, $this->access, $input, $this->access->places, $now);
            $transaction->evaluate();
            foreach ([...$transaction->basisErrors(), ...array_column($transaction->errors(), 'error')] as $error) {
                $this->findings[] = self::finding($error);
            }

            return ['reviewDigest' => $transaction->matchingBasis() ? $input->reviewDigest() : null,
                'findings' => array_values($this->findings), 'skips' => $input->plan['skips'], 'operations' => $transaction->previews()];
        }

        return ['reviewDigest' => $input->reviewDigest(), 'findings' => array_values($this->findings),
            'skips' => $input->plan['skips'], 'rooms' => array_map($rooms->preview(...), $input->plan['rooms'])];
    }

    public function apply(IntakeInput $input, string $key, ExecutionContext $hooks, callable $checkToken): CommandResult
    {
        $plan = $input->plan;
        $id = $plan['planId'];
        $version = $plan['version'];
        $source = $plan['source'];
        $identity = ['source_system' => $source['system'], 'source_batch_ref' => $source['batchRef'], 'source_part_ref' => $source['partRef']];
        $receiptKey = ['actor_id' => $this->access->actor, 'command' => self::APPLY, 'request_key' => $key];
        $this->store->guard('receipt', Wire::canonical(array_values($receiptKey)));
        $hooks->gate('After-Claim');
        $this->store->guard('intake_plan', $id);
        $this->store->guard('intake_plan_source', Wire::canonical(array_values($identity)));
        $receipt = $this->store->table('request_receipt')->where($receiptKey)->first();
        $owner = $this->store->table('intake_plan')->where('id', $id)->first();
        $sourceOwner = $this->store->table('intake_plan')->where($identity)
            ->whereRaw('intake_text_key(source_batch_ref) = intake_text_key(?)', [$source['batchRef']])
            ->whereRaw('intake_text_key(source_part_ref) IS NOT DISTINCT FROM intake_text_key(?)', [$source['partRef']])->first();
        ApiError::require(($owner === null || $owner->account_id === $this->access->actor)
            && ($sourceOwner === null || $sourceOwner->account_id === $this->access->actor), 'NOT_FOUND');
        $versions = $this->store->table('intake_plan_version')->where('plan_id', $id);
        $accepted = (clone $versions)->where('version', $version)->first();
        $digest = self::digest(self::APPLY, [], ['plan' => $plan, 'approval' => $input->approval]);
        if ($receipt !== null && hash_equals($receipt->digest, $digest)) {
            $this->access->lockTopology();
            $targets = json_decode($receipt->targets, true, 512, JSON_THROW_ON_ERROR);
            IntakeScope::visibleStored($this->access, $this->store, $targets['intakeScope']);
            $checkToken($hooks->now());

            return self::replay($receipt);
        }
        if ($receipt === null && $accepted !== null && hash_equals($accepted->request_digest, $digest)) {
            $this->access->lockTopology();
            $this->visibleStored($accepted->scope);
            $checkToken($hooks->now());

            return new CommandResult(json_decode($accepted->result, false, 512, JSON_THROW_ON_ERROR), $accepted->http_status, true);
        }

        $latest = (clone $versions)->orderByDesc('version')->first(['version', 'scope', 'schema_version']);
        $stale = $accepted !== null || ($latest !== null && $version < $latest->version);
        // Exact matches have the same submitted references as the retained scope.
        // Changed requests must authorize their own references before a conflict.
        $fresh = $receipt === null && ! $stale;
        $lineage = new IntakeLineage($this->store, $input);
        $lineage->guard();
        if ($input->transaction()) {
            TransactionPlan::guardCounts($this->store, $input);
        }
        $this->access->lockTopology($fresh && array_any($plan['catalog'], static fn ($row) => $row['entity'] === 'place'
            && in_array($row['operation'], ['create', 'update'], true)));
        [, , $prospective] = $this->discover($input, $lineage, $fresh);
        $locked = $this->access->lockPlaces(array_keys($prospective->guards->places));
        // A native writer can publish while we wait for a room lock. Refresh the
        // pre-state and discover its exact stock references before taking master guards.
        $this->access->refreshPlaces();
        [, , $discovered] = $this->discover($input, $lineage, $fresh);
        $this->restartIf(array_diff_key($discovered->guards->places, $locked) !== []);
        $discovered->guards->guardMasters();
        $this->access->clearItemVisibility();
        [$catalog, , $scope, $rooms] = $this->discover($input, $lineage, $fresh);
        $this->restartIf(array_diff_key($scope->guards->places, $locked) !== []);
        foreach ($scope->guards->masters as $table => $ids) {
            foreach ($ids as $guard => $exclusive) {
                $original = $discovered->guards->masters[$table][$guard] ?? null;
                $this->restartIf($original === null || ($exclusive && ! $original));
            }
        }

        $retained = $accepted ?? $latest;
        if ($retained !== null) {
            $this->visibleStored($retained->scope);
        }
        if ($sourceOwner !== null && $sourceOwner->id !== $id) {
            $sourceScope = $this->store->table('intake_plan_version')->where('plan_id', $sourceOwner->id)
                ->orderByDesc('version')->value('scope');
            if ($sourceScope !== null) {
                $this->visibleStored($sourceScope);
            }
        }
        if ($receipt !== null) {
            $targets = json_decode($receipt->targets, true, 512, JSON_THROW_ON_ERROR);
            IntakeScope::visibleStored($this->access, $this->store, $targets['intakeScope']);
            throw new ApiError('KEY_CONFLICT');
        }
        ApiError::require(! $stale, 'STALE_VERSION');
        ApiError::require(($sourceOwner === null || $sourceOwner->id === $id)
            && ($owner === null || $sourceOwner?->id === $id), 'IDENTITY_CONFLICT');
        ApiError::require($latest === null || $latest->schema_version === $plan['schemaVersion'], 'IDENTITY_CONFLICT');
        $this->baselines($input, $catalog, $lineage, $rooms, false);
        $rooms->guardDigests($plan['evidence']);
        $hooks->gate('After-Guards');
        $now = $hooks->now();
        $checkToken($now);
        $review = $input->reviewDigest();
        $approval = $input->approval;
        $transaction = null;
        if ($input->transaction()) {
            $transaction = new TransactionPlan($this->store, $this->access, $input, $locked, $now);
            $transaction->evaluate();
            foreach ($transaction->errors() as $failure) {
                if ($failure['rank'] === 5) {
                    throw $failure['error'];
                }
            }
            if ($transaction->computable() && ($basisErrors = $transaction->basisErrors()) !== []) {
                throw $basisErrors[0];
            }
        }
        ApiError::require($approval !== null, 'APPROVAL_REQUIRED');
        if ($transaction === null || $transaction->computable()) {
            ApiError::require(hash_equals($review, $approval['reviewDigest']), 'REVIEW_REQUIRED', '/approval/reviewDigest');
        }
        $catalogOrder = $this->checks($input, $catalog, $lineage, $scope, $rooms, $now, $transaction !== null);
        if ($transaction !== null) {
            $this->requireTransactionChecks($transaction);
        }

        if ($owner === null) {
            $this->store->table('intake_plan')->insert(['id' => $id, 'account_id' => $this->access->actor] + $identity);
        }
        [$results, $retirements] = $this->writeCatalog($catalog, $catalogOrder, $now);
        [$collections, $observations] = $lineage->write();
        $effects = $transaction === null
            ? ['rooms' => array_map(fn ($row) => $rooms->write($row, $observations, $now, $hooks), $plan['rooms'])]
            : ['operations' => $transaction->publish($observations)];
        foreach ($retirements as $row) {
            $results[$row['changeId']] = $catalog->write($row, $now);
        }
        $lineage->writeEvidence($collections, $observations);
        $media = $this->writeMedia($input, $now);
        $result = [
            'planId' => $id, 'version' => $version, 'reviewDigest' => $review, 'acceptedAt' => $now, 'approval' => $approval,
            'catalog' => array_map(static fn ($row) => $results[$row['changeId']], $plan['catalog']),
        ] + $effects + ['observations' => array_values($observations), 'skips' => $plan['skips'], 'media' => $media];
        $scopes = $scope->frozen();
        $this->store->table('intake_plan_version')->insert([
            'plan_id' => $id, 'version' => $version, 'schema_version' => $plan['schemaVersion'], 'plan' => Wire::canonical($plan),
            'request_digest' => $digest, 'review_digest' => $review, 'accepted_at' => $now,
            'http_status' => 201, 'result' => Wire::canonical($result), 'scope' => Wire::canonical($scopes),
        ]);
        $this->store->table('intake_plan_approval')->insert([
            'plan_id' => $id, 'version' => $version, 'account_id' => $this->access->actor,
            'review_digest' => $review, 'artifact_digest' => $approval['artifactDigest'],
            'approved_at' => $approval['approvedAt'], 'reference' => $approval['reference'],
        ]);
        $this->store->audit($this->access->actor, $now, 'intake_plan', $id, 'apply', ['version' => $version, 'reviewDigest' => $review]);
        $this->record($receiptKey, $digest, $result, 201, ['intakeScope' => $scopes]);

        return new CommandResult($result, 201);
    }

    private function restartIf(bool $changed): void
    {
        if ($changed) {
            $this->store->db->unprepared(<<<'SQL'
                DO $$ BEGIN RAISE EXCEPTION 'intake guard discovery changed' USING ERRCODE = '40001'; END $$
                SQL);
        }
    }

    /** @return array<array-key, mixed> */
    private function discover(IntakeInput $input, ?IntakeLineage $lineage = null, bool $fresh = true): array
    {
        $catalog = new IntakeCatalog($this->store, $this->access, $input);
        $lineage ??= new IntakeLineage($this->store, $input);
        $scope = new IntakeScope($this->store, $this->access, $input, $catalog);
        $scope->discover($lineage, $fresh);

        return [$catalog, $lineage, $scope, new IntakeRooms($this->store, $this->access, $input, $scope)];
    }

    private function visibleStored(string $scope): void
    {
        IntakeScope::visibleStored($this->access, $this->store, json_decode($scope, true, 512, JSON_THROW_ON_ERROR));
    }

    private function baselines(IntakeInput $input, IntakeCatalog $catalog, IntakeLineage $lineage, IntakeRooms $rooms, bool $preview): void
    {
        if ($input->transaction()) {
            foreach (['roomBasis', 'placeBasis'] as $list) {
                foreach ($input->submitted($list) as $row) {
                    $this->check(fn () => TransactionPlan::requireBasis($this->access, $row), $preview);
                }
            }
            foreach ($input->plan['operations'] as $row) {
                if ($row['kind'] === 'recount') {
                    $this->check(fn () => ApiError::require(! $this->store->table('count_session')->where('id', $row['id'])->exists(),
                        'IDENTITY_CONFLICT'), $preview);
                }
            }
        }
        foreach ($input->submitted('rooms') as $row) {
            $this->check(fn () => $rooms->baseline($row), $preview);
        }
        foreach ($input->submitted('catalog') as $row) {
            $this->check(fn () => $catalog->baseline($row), $preview);
        }
        foreach (['collections' => 'collection', 'observations' => 'observation'] as $list => $kind) {
            foreach ($input->submitted($list) as $row) {
                $this->check(fn () => $lineage->baseline($kind, $row), $preview);
            }
        }
        foreach ($input->submitted('media') as $row) {
            if ($row['role'] === 'cover') {
                $this->check(fn () => ApiError::require($row['expectedCoverDigest'] === $this->evidence->cover($row['itemId'], $row['placeId']),
                    'STALE_VERSION'), $preview);
            }
        }
    }

    /** @return array<array-key, mixed> */
    private function checks(IntakeInput $input, IntakeCatalog $catalog, IntakeLineage $lineage, IntakeScope $scope, IntakeRooms $rooms, string $now, bool $preview): array
    {
        $submittedRooms = $input->submitted('rooms');
        foreach ($submittedRooms as $row) {
            $this->check(fn () => $rooms->authority($row), $preview);
        }
        foreach ($input->submitted('catalog') as $row) {
            $this->check(fn () => $catalog->authority($row, $scope->projected), $preview);
        }
        foreach ($input->submitted('evidenceLinks') as $row) {
            $this->check(fn () => $this->linkAuthority($input, $scope->projected, $lineage, $row), $preview);
        }
        foreach ($input->submitted('media') as $row) {
            $this->check(function () use ($scope, $row): void {
                $scope->projected->action('catalog_write');
                $scope->projected->action('attach', $row['placeId'] === null ? [] : [$row['placeId']]);
            }, $preview);
        }
        if ($input->approval !== null) {
            $this->check(fn () => ApiError::require($input->approval['approvedAt'] <= $now, 'INVALID_TIME', '/approval/approvedAt'), $preview);
        }
        foreach ($submittedRooms as $row) {
            $this->check(fn () => $rooms->phase($row, $now), $preview);
        }
        foreach ($submittedRooms as $row) {
            if ($row['action'] === 'replace') {
                $this->check(fn () => $rooms->comparison($row, $now), $preview);
            }
        }
        $catalogOrder = $this->check($catalog->ordered(...), $preview);
        foreach (['quantity', 'allocation', 'custody'] as $check) {
            foreach ($submittedRooms as $row) {
                foreach ($input->submittedTargets($row) as $target) {
                    $this->check(fn () => $rooms->{$check}($target, $row), $preview);
                }
            }
        }
        foreach ($input->submitted('catalog') as $row) {
            $this->check(fn () => $catalog->preflight($row, $scope->projected), $preview);
        }
        foreach ($input->submitted('observations') as $row) {
            $this->check(fn () => $lineage->checkMetadata($row, $scope->projected, $rooms), $preview);
        }
        foreach ($submittedRooms as $row) {
            if ($row['action'] === 'verify') {
                $this->check(fn () => $rooms->comparison($row, $now), $preview);
            }
            $this->check(fn () => $rooms->predecessor($row), $preview);
        }
        foreach ($input->submitted('evidence') as $row) {
            $this->check(fn () => ApiError::require($this->evidence->available($row, $now), 'FILE_REQUIRED',
                $input->path('evidence', $row).'/digest'), $preview);
        }

        return $catalogOrder ?? [];
    }

    /** @param array<array-key, mixed> $link */
    private function linkAuthority(IntakeInput $input, Access $projected, IntakeLineage $lineage, array $link): void
    {
        if (($link['operationId'] ?? null) !== null) {
            $projected->action('attach', $input->operationDetails[$link['operationId']]['places']);

            return;
        }
        if ($link['roomId'] !== null) {
            $projected->action('attach', array_values(array_unique([
                $link['roomId'], ...$projected->descendants($link['roomId'], true, true),
            ])));

            return;
        }
        $collections = array_column($input->plan['collections'], null, 'id');
        $observations = array_column($input->plan['observations'], null, 'id');
        if ($link['collectionId'] !== null) {
            $projected->action('attach', [$collections[$link['collectionId']]['placeId']]);

            return;
        }
        $observation = $observations[$link['observationId']];
        $parent = $collections[$observation['collectionId']]['placeId'] ?? $lineage->collection($observation['collectionId'])->place_id;
        $projected->action('attach', array_values(array_unique(array_filter([$parent, $observation['placeId']]))));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $check
     * @return T|null
     */
    private function check(callable $check, bool $preview): mixed
    {
        try {
            return $check();
        } catch (ApiError $error) {
            if (! $preview || in_array($error->error, ['NOT_FOUND', 'LIMIT'], true)) {
                throw $error;
            }
            $this->findings[] = self::finding($error);

            return null;
        }
    }

    /** @return array{severity:string,code:string,field:?string} */
    private static function finding(ApiError $error): array
    {
        return ['severity' => 'blocker', 'code' => $error->error, 'field' => $error->field];
    }

    private function requireTransactionChecks(TransactionPlan $transaction): void
    {
        $errors = $transaction->errors();
        foreach ($this->findings as $finding) {
            $errors[] = ['rank' => match ($finding['code']) {
                'FORBIDDEN', 'APPROVAL_REQUIRED' => 6,
                'INVALID_TIME' => 8,
                'FILE_REQUIRED', 'FILE_PENDING' => 16,
                default => 10,
            }, 'error' => new ApiError($finding['code'], $finding['field'])];
        }
        if ($errors !== []) {
            usort($errors, static fn ($a, $b) => $a['rank'] <=> $b['rank']);
            throw $errors[0]['error'];
        }
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private function writeCatalog(IntakeCatalog $catalog, array $rows, string $now): array
    {
        $results = $retirements = [];
        foreach ($rows as $row) {
            if ($row['entity'] === 'item' && $row['operation'] === 'update' && ($row['values']->retired ?? false)) {
                $retirements[] = $row;
            } else {
                $results[$row['changeId']] = $catalog->write($row, $now);
            }
        }

        return [$results, $retirements];
    }

    /** @return array<array-key, mixed> */
    private function writeMedia(IntakeInput $input, string $now): array
    {
        $files = array_column($input->plan['evidence'], 'mediaType', 'digest');
        $media = [];
        foreach ($input->plan['media'] as $row) {
            $id = $this->evidence->associate($row, $files[$row['digest']], $now);
            $this->store->table('intake_media')->insertOrIgnore(['plan_id' => $input->plan['planId'],
                'version' => $input->plan['version'], 'attachment_id' => $id]);
            $media[] = array_intersect_key($row, array_flip(['itemId', 'placeId', 'digest', 'role'])) + ['attachmentId' => $id];
        }

        return $media;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<array-key, mixed>  $target
     */
    public static function digest(string $command, array $target, array $input): string
    {
        return Wire::digest(['contractVersion' => 1, 'command' => $command, 'target' => (object) $target, 'input' => (object) $input]);
    }

    /**
     * @param  array<array-key, mixed>  $key
     * @param  array<array-key, mixed>  $result
     * @param  array<array-key, mixed>  $scope
     */
    public function record(array $key, string $digest, array $result, int $status, array $scope): void
    {
        $this->store->table('request_receipt')->insert($key + [
            'digest' => $digest, 'targets' => Wire::canonical($scope), 'response' => Wire::canonical(['data' => $result]), 'http_status' => $status,
        ]);
    }

    public static function replay(stdClass $receipt): CommandResult
    {
        return new CommandResult(json_decode($receipt->response, false, 512, JSON_THROW_ON_ERROR)->data, $receipt->http_status, true);
    }
}
