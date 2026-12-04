<?php

namespace App;

use Brick\Math\BigDecimal;
use stdClass;

final class Approvals
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public static function operation(string $command, array $input): array
    {
        return match ($command) {
            'dispose', 'stock_loss' => ['POST /issues', $input, []],
            'count_confirm' => ['POST /counts/{id}/confirm', ['reviewDigest' => $input['reviewDigest']], ['id' => $input['countId']]],
            'correction' => ['POST /events/{E}/corrections', $input['correction'], ['E' => $input['originalId']]],
            default => throw new ApiError('INVALID_FIELD', '/command'),
        };
    }

    private static function input(stdClass $approval): array
    {
        return json_decode($approval->input, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function basis(stdClass $approval): array
    {
        return json_decode($approval->basis, true, 512, JSON_THROW_ON_ERROR);
    }

    public function visible(string $id, WriteScope $scope): stdClass
    {
        $row = $this->store->table('approval')->where('id', $id)->first();
        ApiError::require($row !== null, 'NOT_FOUND');
        [$command, $input, $target] = self::operation($row->command, self::input($row));
        $scope->discover($command, $input, $target, $row->proposer_id);
        if ($row->proposer_id !== $this->access->actor) {
            foreach (array_keys($scope->places) as $place) {
                ApiError::require($this->access->mode('approve', $place) === 'direct', 'NOT_FOUND');
            }
        }

        return $row;
    }

    public function read(string $id): array
    {
        $row = $this->visible($id, new WriteScope($this->store, $this->access));

        return [
            'id' => $id, 'command' => $row->command, 'input' => self::input($row), 'basisDigest' => $row->basis_digest,
            'status' => $row->event_id === null ? 'pending' : 'approved',
            'eventId' => $row->event_id === null ? null : (string) $row->event_id,
        ];
    }

    public function propose(array $input, array $places, array $locks, string $now): array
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
        $basis = $this->store->preview(function () use ($command, $body, $places, $locks, $now, $pin, $inputDigest): array {
            $event = $this->post($this->access, $command, $body, $places, $locks, $now, $pin, null);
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

    public function approve(stdClass $row, string $digest, array $places, array $locks, string $now): array
    {
        ApiError::require($row->event_id === null, 'STALE_VERSION');
        ApiError::require(hash_equals($row->basis_digest, $digest), 'REVIEW_REQUIRED', '/basisDigest');
        $body = self::input($row);
        $basis = self::basis($row);
        if ($row->command === 'count_confirm') {
            $count = $this->store->table('count_session')->where('id', $body['countId'])->first();
            ApiError::require($count !== null && $count->event_id === null && ! $this->countSuperseded($count), 'STALE_VERSION');
            ApiError::require(hash_equals($count->review_digest, $body['reviewDigest']), 'REVIEW_REQUIRED');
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
                    max($now, $pin['effectiveAt']), $pin, $this->access->actor);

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
        [$command, $input, $target] = self::operation($row->command, $body);
        try {
            (new WriteScope($this->store, $proposer))->discover($command, $input, $target);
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

    private function countSuperseded(stdClass $count): bool
    {
        return $this->store->table('count_scope as pending')
            ->join('count_scope as newer', 'newer.place_id', '=', 'pending.place_id')
            ->join('count_session as confirmed', 'confirmed.id', '=', 'newer.count_id')
            ->where('pending.count_id', $count->id)->whereNotNull('confirmed.event_id')
            ->whereColumn('newer.place_revision', '>=', 'pending.place_revision')
            ->where('confirmed.observed_at', '>=', $count->observed_at)->exists();
    }

    private function post(Access $proposer, string $command, array $body, array $places, array $locks, string $now, ?array $pin, ?string $reviewer): string
    {
        $posting = new Posting($this->store, $proposer, $locks, $now, reviewer: $reviewer, pin: $pin, proposal: true);
        if ($command === 'count_confirm') {
            return (new Workflows($this->store, $proposer, $locks, $now, $reviewer, $pin))->confirm($body['countId'], $body['reviewDigest']);
        }
        if ($command === 'correction') {
            $input = $body['correction'];
            $indices = [];
            foreach ($input['adjustments'] as $index => $adjustment) {
                $indices[Wire::canonical($adjustment['key'])] = $index;
            }

            return $posting->correction($body['originalId'], $input, $indices);
        }

        return $posting->basic('issue', $body, $places);
    }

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
