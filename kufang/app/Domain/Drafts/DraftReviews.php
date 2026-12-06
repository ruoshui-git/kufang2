<?php

namespace App\Domain\Drafts;

use App\Domain\Access\Access;
use App\Domain\Approvals\Approvals;
use App\Domain\Counts\Counts;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Stock\WriteScope;
use Illuminate\Support\Str;
use stdClass;

final class DraftReviews
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public function binding(string $type, string $id): ?stdClass
    {
        if ($type === 'count') {
            $row = $this->store->table('count_session as c')->leftJoin('draft_count_review as d', 'c.id', '=', 'd.count_id')
                ->where('c.id', $id)->first(['d.draft_id', 'd.draft_version']);
            ApiError::require($row !== null, 'NOT_FOUND');

            return $row->draft_id === null ? null : $row;
        }

        return $this->store->table('draft_'.$type.'_review')->where($type.'_id', $id)->first();
    }

    public function lockDraft(string $id): ?stdClass
    {
        $this->store->guard('draft', $id);

        return $this->store->table('draft')->where('id', $id)->lockForUpdate()->first();
    }

    public function lockCount(string $id): void
    {
        $this->store->guard('count', $id);
        $this->store->table('count_session')->where('id', $id)->lockForUpdate()->first();
    }

    public function lockCounts(?string ...$ids): void
    {
        $ids = array_unique(array_filter($ids, static fn ($id) => $id !== null));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            $this->lockCount($id);
        }
    }

    public function count(stdClass $draft): ?stdClass
    {
        return $this->store->table('draft_count_review as d')
            ->join('count_session as c', 'c.id', '=', 'd.count_id')
            ->where(['d.draft_id' => $draft->id, 'd.draft_version' => $draft->version])->first(['c.*']);
    }

    public function requireCurrent(?stdClass $binding, ?stdClass $draft): void
    {
        if ($binding !== null) {
            ApiError::require($draft !== null && ! $draft->removed && $draft->event_id === null
                && $draft->version === $binding->draft_version, 'STALE_VERSION');
        }
    }

    public function complete(?stdClass $binding, string $event): void
    {
        if ($binding !== null) {
            $this->store->table('draft')->where('id', $binding->draft_id)->update(['event_id' => $event]);
        }
    }

    /** @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    public function proposal(stdClass $draft, array $input): array
    {
        $body = Drafts::input($draft);
        [$command, $arguments] = match ($draft->kind) {
            'count' => ['count_confirm', $this->countArguments($draft)],
            'correction' => ['correction', $body],
            'issue' => match ($body['purpose']) {
                'dispose' => ['dispose', $body],
                'loss' => ['stock_loss', $body],
                default => throw new ApiError('INVALID_FIELD', '/approvalId'),
            },
            default => throw new ApiError('INVALID_FIELD', '/approvalId'),
        };
        ApiError::require($command !== 'correction' || $body['correction']['mode'] !== 'provenance', 'INVALID_FIELD', '/approvalId');

        return ['id' => $input['approvalId'], 'command' => $command, 'input' => $arguments];
    }

    /** @return array{countId:string,reviewDigest:string} */
    private function countArguments(stdClass $draft): array
    {
        $count = $this->count($draft);
        ApiError::require($count !== null, 'REVIEW_REQUIRED');

        return ['countId' => $count->id, 'reviewDigest' => $count->review_digest];
    }

    /** @return array<array-key, mixed> */
    public function status(string $id): array
    {
        $draft = (new Drafts($this->store, $this->access))->visible($id);
        $approval = $this->store->table('draft_approval_review as d')->join('approval as a', 'a.id', '=', 'd.approval_id')
            ->where(['d.draft_id' => $id, 'd.draft_version' => $draft->version])->first(['a.id', 'a.basis_digest']);
        $count = $draft->kind === 'count' ? $this->count($draft) : null;
        if ($count !== null) {
            (new WriteScope($this->store, $this->access))->wholeCount($count->id);
        }

        return ['version' => $draft->version,
            'approval' => $approval === null ? null : ['approvalId' => $approval->id, 'basisDigest' => $approval->basis_digest],
            'count' => $count === null ? null : ['countId' => $count->id, 'reviewDigest' => $count->review_digest]];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $places
     * @param  array<string, stdClass>  $locks
     * @param  array<array-key, mixed>  $baseline
     * @return array<array-key, mixed>
     */
    public function review(stdClass $draft, array $input, array $places, array $locks, string $now, array $baseline): array
    {
        ApiError::require(! $draft->removed && $draft->event_id === null && $draft->version === $input['expectedVersion'], 'STALE_VERSION');
        $owner = ['draft_id' => $draft->id, 'draft_version' => $draft->version];
        if (isset($input['approvalId'])) {
            $proposal = $this->proposal($draft, $input);
            $result = $this->propose($owner, $proposal, $places, $locks, $now,
                $draft->kind === 'correction' ? Drafts::indices($draft, $proposal['input']['correction']['adjustments']) : []);

            return ['approvalId' => $result['id'], 'basisDigest' => $result['basisDigest']];
        }
        ApiError::require($draft->kind === 'count', 'INVALID_FIELD', '/approvalId');
        $count = $this->count($draft);
        if ($count !== null) {
            Counts::requireCurrentReview($this->store, $count, $locks, $count->review_digest);

            return ['countId' => $count->id, 'reviewDigest' => $count->review_digest];
        }
        $body = Drafts::input($draft);
        $counts = new Counts($this->store, $this->access, $locks, $now);
        $id = (string) Str::uuid();
        $result = $counts->preview($body + ['id' => $id], Drafts::indices($draft, $body['observations']), $baseline);
        $this->store->table('draft_count_review')->insert($owner + ['count_id' => $id]);

        return ['countId' => $id, 'reviewDigest' => $result['reviewDigest']];
    }

    /**
     * @param  array{draft_id:string,draft_version:int}|null  $owner
     * @param  array<array-key, mixed>  $proposal
     * @param  list<string>  $places
     * @param  array<string, stdClass>  $locks
     * @param  array<string,int>  $submittedIndices
     * @return array<array-key, mixed>
     */
    public function propose(?array $owner, array $proposal, array $places, array $locks, string $now, array $submittedIndices = []): array
    {
        if ($owner !== null) {
            $existing = $this->store->table('draft_approval_review as d')->join('approval as a', 'a.id', '=', 'd.approval_id')
                ->where(['d.draft_id' => $owner['draft_id'], 'd.draft_version' => $owner['draft_version']])
                ->first(['a.*']);
            if ($existing !== null) {
                ApiError::require($existing->id === $proposal['id'] && $existing->event_id === null, 'STALE_VERSION');
                if ($existing->command === 'count_confirm') {
                    $count = $this->store->table('count_session')->where('id', $proposal['input']['countId'])->first();
                    Counts::requireCurrentReview($this->store, $count, $locks, $proposal['input']['reviewDigest']);
                }

                return ['id' => $existing->id, 'basisDigest' => $existing->basis_digest, 'status' => 'pending'];
            }
        }
        $result = (new Approvals($this->store, $this->access))->propose($proposal, $places, $locks, $now, $submittedIndices);
        if ($owner !== null) {
            $this->store->table('draft_approval_review')->insert($owner + ['approval_id' => $result['id']]);
        }

        return $result;
    }
}
