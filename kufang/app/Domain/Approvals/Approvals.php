<?php

namespace App\Domain\Approvals;

use App\Domain\Access\Access;
use App\Domain\Counts\Counts;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\InventoryRead;
use App\Domain\Stock\Posting;
use App\Domain\Stock\WriteScope;
use Brick\Math\BigDecimal;
use stdClass;

final class Approvals
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function operation(string $command, array $input): array
    {
        return match ($command) {
            'dispose', 'stock_loss' => ['POST /issues', $input, []],
            'count_confirm' => ['POST /counts/{id}/confirm', ['reviewDigest' => $input['reviewDigest']], ['id' => $input['countId']]],
            'correction' => ['POST /events/{E}/corrections', $input['correction'], ['E' => $input['originalId']]],
            default => throw new ApiError('INVALID_FIELD', '/command'),
        };
    }

    /** @return array<array-key, mixed> */
    private static function input(stdClass $approval): array
    {
        return json_decode($approval->input, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<array-key, mixed> */
    private static function basis(stdClass $approval): array
    {
        return json_decode($approval->basis, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed> $input */
    public static function discover(WriteScope $scope, string $command, array $input, ?string $proposer = null): void
    {
        [$command, $body, $target] = self::operation($command, $input);
        $scope->discover($command, $body, $target, $proposer);
    }

    /** @return array{approval: stdClass, basis: array<array-key, mixed>} */
    public function discoverReview(string $id, WriteScope $scope): array
    {
        $approval = $this->store->table('approval')->where('id', $id)->first();
        ApiError::require($approval !== null, 'NOT_FOUND');
        $reviewScope = $approval->proposer_id !== $this->access->actor && $scope->places !== []
            ? new WriteScope($this->store, $this->access) : $scope;
        $body = self::input($approval);
        $basis = self::basis($approval);
        self::discover($reviewScope, $approval->command, $body, $approval->proposer_id);
        $reviewScope->approvalBasis($basis);
        if ($approval->proposer_id !== $this->access->actor) {
            foreach (array_keys($reviewScope->places) as $place) {
                ApiError::require($this->access->mode('approve', $place) === 'direct', 'NOT_FOUND');
            }
        }

        if ($reviewScope !== $scope) {
            self::discover($scope, $approval->command, $body, $approval->proposer_id);
            $scope->approvalBasis($basis);
        }

        return ['approval' => $approval, 'basis' => $basis];
    }

    /** @return array{approval: stdClass, basis: array<array-key, mixed>} */
    public function visibleReview(string $id): array
    {
        $scope = new WriteScope($this->store, $this->access);
        $review = $this->discoverReview($id, $scope);
        $scope->requireCurrentUnits();

        return $review;
    }

    /** @return array<array-key, mixed> */
    public function read(string $id): array
    {
        ['approval' => $row] = $this->visibleReview($id);

        return [
            'id' => $id, 'command' => $row->command, 'input' => self::input($row), 'basisDigest' => $row->basis_digest,
            'status' => $row->event_id === null ? 'pending' : 'approved',
            'eventId' => $row->event_id === null ? null : (string) $row->event_id,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, stdClass>  $locks
     * @param  list<string>  $places
     * @param  array<string, int>  $submittedIndices
     * @return array<array-key, mixed>
     */
    public function propose(array $input, array $places, array $locks, string $now, array $submittedIndices = []): array
    {
        $id = $input['id'];
        ApiError::require(! $this->store->table('approval')->where('id', $id)->exists(), 'IDENTITY_CONFLICT');
        $command = $input['command'];
        $body = $input['input'];
        $pin = null;
        if ($command === 'count_confirm') {
            $count = $this->store->table('count_session')->where('id', $body['countId'])->first();
            $pin = ['effectiveAt' => Wire::instant($count->observed_at), 'explicitBackdate' => $count->explicit_backdate];
        }
        $inputDigest = Wire::digest(['command' => $command, 'input' => $body]);
        $basis = $this->store->preview(function () use ($command, $body, $places, $locks, $now, $pin, $inputDigest, $submittedIndices): array {
            $event = $this->post($this->access, $command, $body, $places, $locks, $now, $pin, null, $submittedIndices);
            $effective = Wire::instant($this->store->table('event')->where('id', $event)->value('effective_at'));

            return $this->capture($event, $inputDigest, $places, $locks, $effective);
        });
        $supplied = $body['correction']['effectiveAt'] ?? $body['effectiveAt'] ?? null;
        $explicit = $pin['explicitBackdate'] ?? ($supplied !== null && $supplied < $now);
        $digest = Wire::digest($basis);
        $this->store->table('approval')->insert([
            'id' => $id, 'proposer_id' => $this->access->actor, 'command' => $command,
            'input' => Wire::canonical($body), 'input_digest' => $inputDigest, 'basis_digest' => $digest,
            'basis' => Wire::canonical($basis),
        ]);

        $this->store->audit($this->access->actor, $now, 'approval', $id, 'propose',
            ['explicitBackdate' => $explicit, 'basisDigest' => $digest]);

        return ['id' => $id, 'basisDigest' => $digest, 'status' => 'pending'];
    }

    /**
     * @param  array<string, stdClass>  $locks
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    public function approve(stdClass $row, string $digest, array $places, array $locks, string $now): array
    {
        ApiError::require($row->event_id === null, 'STALE_VERSION');
        ApiError::require(hash_equals($row->basis_digest, $digest), 'REVIEW_REQUIRED', '/basisDigest');
        $body = self::input($row);
        $basis = self::basis($row);
        if ($row->command === 'count_confirm') {
            $count = $this->store->table('count_session')->where('id', $body['countId'])->first();
            ApiError::require($count !== null, 'NOT_FOUND');
            Counts::requireCurrentReview($this->store, $count, $locks, $body['reviewDigest']);
        }
        $evidence = $this->store->table('audit')->where([
            'object_type' => 'approval', 'object_key' => $row->id, 'action' => 'propose',
        ])->value('evidence');
        $review = $evidence === null ? [] : json_decode($evidence, true, 512, JSON_THROW_ON_ERROR);
        $pin = ['effectiveAt' => $basis['effectiveAt'], 'explicitBackdate' => $review['explicitBackdate'] ?? false];
        $current = $this->refresh($basis, $locks);
        ApiError::require(hash_equals($digest, Wire::digest($current)), 'REVIEW_REQUIRED');

        $proposer = Access::principal($this->store, $row->proposer_id);
        try {
            // Stage 5 recomputes the signed effect in a rollback-only savepoint.
            // Current proposer authority is checked when executing at stage 6.
            $rebuilt = $this->store->preview(function () use ($proposer, $row, $body, $places, $locks, $now, $pin): array {
                $event = $this->post($proposer->forBasisPreview(), $row->command, $body, $places, $locks,
                    max($now, $pin['effectiveAt']), $pin, null);

                return $this->capture($event, $row->input_digest, $places, $locks, $pin['effectiveAt']);
            });
        } catch (ApiError $error) {
            if ($error->error === 'RETRYABLE') {
                throw $error;
            }
            throw new ApiError('REVIEW_REQUIRED');
        }
        ApiError::require(hash_equals($digest, Wire::digest($rebuilt)), 'REVIEW_REQUIRED');

        ApiError::require($row->proposer_id !== $this->access->actor
            && $this->store->table('account')->where('id', $row->proposer_id)->where('enabled', true)->exists(), 'FORBIDDEN');
        try {
            self::discover(new WriteScope($this->store, $proposer), $row->command, $body);
        } catch (ApiError $error) {
            ApiError::require($error->error !== 'NOT_FOUND', 'FORBIDDEN');
            throw $error;
        }
        $event = $this->post($proposer, $row->command, $body, $places, $locks, $now, $pin, $this->access->actor);
        $result = $this->capture($event, $row->input_digest, $places, $locks, $pin['effectiveAt']);
        ApiError::require(hash_equals($digest, Wire::digest($result)), 'REVIEW_REQUIRED');
        $this->store->table('approval')->where('id', $row->id)->update(['reviewer_id' => $this->access->actor, 'event_id' => $event]);

        return (new InventoryRead($this->store, $this->access, $now))->posted($event);
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, stdClass>  $locks
     * @param  array<array-key, mixed>|null  $pin
     * @param  list<string>  $places
     * @param  array<string, int>  $indices
     */
    private function post(Access $proposer, string $command, array $body, array $places, array $locks, string $now, ?array $pin, ?string $reviewer, array $indices = []): string
    {
        $posting = new Posting($this->store, $proposer, $locks, $now, reviewer: $reviewer, pin: $pin, proposal: true);
        if ($command === 'count_confirm') {
            return (new Counts($this->store, $proposer, $locks, $now, $reviewer, $pin))->confirm($body['countId'], $body['reviewDigest']);
        }
        if ($command === 'correction') {
            $input = $body['correction'];
            foreach ($input['adjustments'] as $index => $adjustment) {
                $indices[Wire::canonical($adjustment['key'])] ??= $index;
            }

            return $posting->correction($body['originalId'], $input, $indices);
        }

        return $posting->basic('issue', $body, $places);
    }

    /**
     * @param  array<array-key, mixed>  $basis
     * @param  array<string, stdClass>  $locks
     * @return array<array-key, mixed>
     */
    private function refresh(array $basis, array $locks, bool $after = false): array
    {
        foreach ($basis['scope'] as &$place) {
            $place['revision'] = $locks[$place['placeId']]->revision;
        }
        unset($place);
        $basis['holdingBasis'] = [];
        foreach ($basis['rows'] as $row) {
            $key = $row['key'];
            $qty = BigDecimal::of($this->store->holding($key)->value('qty') ?? '0');
            $lot = $key['lotId'] === null ? null : $this->store->lot($key['lotId']);
            $basis['holdingBasis'][] = [
                'key' => $key, 'qty' => Wire::decimal($after ? $qty->minus($row['delta']) : $qty),
                'lotRevision' => $lot?->revision,
            ];
        }
        foreach ($basis['loanBasis'] as &$loan) {
            $qty = BigDecimal::of($this->store->table('loan_allocation')->where('id', $loan['loanAllocationId'])->value('remaining'));
            $loan['remaining'] = Wire::decimal($after ? $qty->minus($loan['delta']) : $qty);
        }
        unset($loan);

        return $basis;
    }

    /**
     * @param  array<string, stdClass>  $locks
     * @param  list<string>  $places
     * @return array<array-key, mixed>
     */
    private function capture(string $event, string $inputDigest, array $places, array $locks, string $effective): array
    {
        $rows = [];
        $deltas = $this->store->table('stock_delta as d')->join('holding as h', 'h.id', '=', 'd.holding_id')
            ->where('d.event_id', $event)->get(['h.*', 'd.id as delta_id', 'd.qty as delta_qty']);
        foreach ($deltas as $delta) {
            $key = Store::key($delta);
            $identity = Wire::canonical($key);
            $rows[$identity] ??= ['key' => $key, 'delta' => BigDecimal::zero(), 'damageFrom' => []];
            $rows[$identity]['delta'] = $rows[$identity]['delta']->plus($delta->delta_qty);
            foreach ($this->store->table('damage_use')->where('effect_id', $delta->delta_id)->get() as $use) {
                $previous = $rows[$identity]['damageFrom'][$use->arrival_id] ?? BigDecimal::zero();
                $rows[$identity]['damageFrom'][$use->arrival_id] = $previous->plus($use->qty);
            }
        }
        foreach ($rows as $identity => $row) {
            $row['delta'] = Wire::decimal($row['delta']);
            ksort($row['damageFrom'], SORT_NUMERIC);
            $damage = [];
            foreach ($row['damageFrom'] as $arrival => $qty) {
                if (! $qty->isZero()) {
                    $damage[] = ['deltaId' => (string) $arrival, 'qty' => Wire::decimal($qty)];
                }
            }
            $row['damageFrom'] = $damage;
            $rows[$identity] = $row;
        }
        $rows = array_values(array_filter($rows, static fn ($row) => $row['delta'] !== '0' || $row['damageFrom'] !== []));
        usort($rows, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));
        $scope = $this->store->table('count_session')->where('event_id', $event)->exists()
            ? $places : array_values(array_unique(array_column(array_column($rows, 'key'), 'placeId')));
        sort($scope, SORT_STRING);
        $loans = $this->store->table('loan_delta')->where('event_id', $event)->groupBy('loan_allocation_id')
            ->orderBy('loan_allocation_id')->get(['loan_allocation_id', $this->store->db->raw('sum(qty) AS delta')]);
        $loanBasis = $loans->map(static fn ($loan) => ['loanAllocationId' => $loan->loan_allocation_id, 'delta' => Wire::decimal($loan->delta)])->all();

        return $this->refresh([
            'inputDigest' => $inputDigest, 'effectiveAt' => $effective, 'rows' => $rows,
            'scope' => array_map(static fn ($id) => ['placeId' => $id], $scope), 'loanBasis' => $loanBasis,
        ], $locks, after: true);
    }
}
