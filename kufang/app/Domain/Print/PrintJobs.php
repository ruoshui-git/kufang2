<?php

namespace App\Domain\Print;

use App\Domain\Access\Access;
use App\Domain\Counts\Counts;
use App\Domain\Drafts\Drafts;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class PrintJobs
{
    public function __construct(private readonly Store $store, private readonly Access $access, private readonly string $now) {}

    public function lockSource(string $kind, string $id): void
    {
        self::lock($this->store, $kind, $id);
    }

    public static function lock(Store $store, string $kind, string $id): void
    {
        if ($kind === 'count') {
            $draftId = $store->table('draft_count_review')->where('count_id', $id)->value('draft_id');
            if ($draftId !== null) {
                $store->guard('draft', $draftId);
            }
        }
        if ($kind !== 'event') {
            $store->guard($kind, $id);
        }
    }

    public function discover(WriteScope $scope, string $kind, string $id): void
    {
        if ($kind === 'event') {
            $scope->wholeEvent($id);

            return;
        }
        if ($kind === 'count') {
            $scope->wholeCount($id);

            return;
        }
        $draft = (new Drafts($this->store, $this->access))->visible($id);
        Drafts::discover($scope, $draft->kind, Drafts::input($draft));
        if ($draft->event_id !== null) {
            $scope->wholeEvent((string) $draft->event_id);
        }
        $scope->resources[] = ['type' => 'draft', 'id' => $id, 'ownerId' => $draft->owner_id];
    }

    /** @param array<array-key, mixed> $input
     * @return array{id:string,status:string}
     */
    public function request(array $input, WriteScope $scope, ?string $session): array
    {
        ApiError::require($session !== null, 'UNAUTHENTICATED');
        ['kind' => $kind, 'id' => $source] = $input;
        $basis = self::basis($this->store, $kind, $source);
        if ($kind === 'draft') {
            ApiError::require($basis['version'] === $input['expectedVersion'], 'STALE_VERSION');
        }
        if ($kind === 'count') {
            ApiError::require(hash_equals($basis['digest'], $input['reviewDigest']), 'REVIEW_REQUIRED', '/reviewDigest');
        }
        $document = (new PrintRecords($this->store, $this->access, $this->now))->read($kind, $source);
        $id = (string) Str::uuid();
        $outbox = $this->store->enqueue('record_pdf', $id, $this->access->actor, $this->now,
            ['printJobId' => $id, 'sessionDigest' => $session]);
        $this->store->table('record_pdf')->insert([
            'id' => $id, 'owner_id' => $this->access->actor, $kind.'_id' => $source, 'outbox_id' => $outbox,
            'source_basis' => Wire::canonical($basis), 'source_revision' => Wire::digest($document),
            'scope' => Wire::canonical($scope->targets()),
        ]);
        $this->store->audit($this->access->actor, $this->now, 'record_pdf', $id, 'queue', ['kind' => $kind, 'id' => $source]);

        return ['id' => $id, 'status' => 'queued'];
    }

    /** @return array{string,string} */
    public static function source(stdClass $row): array
    {
        return match (true) {
            $row->event_id !== null => ['event', (string) $row->event_id],
            $row->draft_id !== null => ['draft', $row->draft_id],
            default => ['count', $row->count_id],
        };
    }

    /** @return array<array-key, mixed> */
    public static function basis(Store $store, string $kind, string $id): array
    {
        if ($kind === 'event') {
            ApiError::require($store->table('event')->where('id', $id)->exists(), 'STALE_VERSION');

            return ['compensation' => $store->table('event')->where('original_id', $id)
                ->whereIn('kind', ['reverse', 'correction'])->value('kind')];
        }
        if ($kind === 'draft') {
            $row = $store->table('draft')->where('id', $id)->first();
            ApiError::require($row !== null && ! $row->removed, 'STALE_VERSION');

            return ['version' => $row->version, 'eventId' => $row->event_id === null ? null : (string) $row->event_id];
        }
        $row = $store->table('count_session')->where('id', $id)->first();
        ApiError::require($row !== null, 'STALE_VERSION');
        $linked = $store->table('draft_count_review as r')->join('draft as d', 'd.id', '=', 'r.draft_id')
            ->where('r.count_id', $id)->first(['r.draft_version', 'd.version', 'd.removed']);

        return ['digest' => $row->review_digest, 'eventId' => $row->event_id === null ? null : (string) $row->event_id,
            'pending' => Counts::countIsPending($store, $row),
            'linkedCurrent' => $linked === null || (! $linked->removed && $linked->draft_version === $linked->version)];
    }

    public static function requireBasis(Store $store, stdClass $row): void
    {
        [$kind, $source] = self::source($row);
        $expected = Wire::canonical(json_decode($row->source_basis, true, 512, JSON_THROW_ON_ERROR));
        ApiError::require($expected === Wire::canonical(self::basis($store, $kind, $source)), 'STALE_VERSION');
    }

    /** @return array<array-key, mixed> */
    public function current(stdClass $row, bool $guard = false): array
    {
        [$kind, $id] = self::source($row);
        $scope = new WriteScope($this->store, $this->access);
        $this->discover($scope, $kind, $id);
        if ($guard) {
            $this->access->lockPlaces(array_keys($scope->places));
            $scope->guardMasters();
            $scope->recheckMasters();
            $this->access->clearItemVisibility();
            self::requireBasis($this->store, $row);
        }
        WriteScope::visibleStored($this->store, $this->access, json_decode($row->scope, true, 512, JSON_THROW_ON_ERROR));
        $document = (new PrintRecords($this->store, $this->access, $this->now))->read($kind, $id);
        ApiError::require(hash_equals($row->source_revision, Wire::digest($document)), 'STALE_VERSION');

        return $document;
    }

    private function visible(string $id): stdClass
    {
        $row = $this->store->table('record_pdf as p')->join('outbox as o', 'o.id', '=', 'p.outbox_id')
            ->where(['p.id' => $id, 'p.owner_id' => $this->access->actor, 'o.topic' => 'record_pdf'])
            ->whereColumn('o.actor_id', 'p.owner_id')
            ->whereRaw('o.effect_key = p.id::text')
            ->whereRaw("o.payload->>'printJobId' = p.id::text")
            ->first(['p.*', 'o.state', 'o.error_code']);
        ApiError::require($row !== null, 'NOT_FOUND');

        try {
            $this->current($row);
            self::requireBasis($this->store, $row);
        } catch (ApiError $error) {
            if ($error->error !== 'STALE_VERSION') {
                throw $error;
            }
            $row->state = 'failed';
            $row->error_code = 'STALE_VERSION';
        }

        return $row;
    }

    /** @return array{id:string,status:string,errorCode:?string} */
    public function status(string $id): array
    {
        $row = $this->visible($id);

        return ['id' => $id, 'status' => match ($row->state) {
            'done' => 'ready',
            'failed' => 'failed',
            default => 'queued',
        }, 'errorCode' => $row->error_code];
    }

    public function download(string $id): Response
    {
        $row = $this->visible($id);
        ApiError::require(! in_array($row->state, ['ready', 'leased'], true), 'FILE_PENDING');
        $bytes = $row->state === 'done' && $row->artifact_digest !== null ? Media::read($row->artifact_digest) : null;
        ApiError::require($bytes !== null, 'NOT_FOUND');

        return new Response($bytes, 200, [
            'Cache-Control' => 'private, no-store', 'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($bytes), 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="kufang-'.$id.'.pdf"',
        ]);
    }
}
