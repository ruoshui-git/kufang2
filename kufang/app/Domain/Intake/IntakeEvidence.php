<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Media\Media;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class IntakeEvidence
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{type:string,bytes:string} */
    public static function upload(Request $request): array
    {
        $types = $request->headers->all('Content-Type');
        $type = strtolower($types[0] ?? '');
        ApiError::require(count($types) === 1 && in_array($type, explode('|', IntakeInput::MEDIA_TYPE), true), 'UNSUPPORTED_MEDIA');
        $bytes = self::body($request);
        if ($type === 'application/pdf') {
            ApiError::require(preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)(?:\r\n|\r|\n)/', $bytes) === 1
                && preg_match('/(?:\r\n|\r|\n)%%EOF[\x09\x0a\x0c\x0d\x20]*\z/', $bytes) === 1, 'UNSUPPORTED_MEDIA');
        } else {
            Media::image($bytes, $type);
        }

        return ['type' => $type, 'bytes' => $bytes];
    }

    public static function body(Request $request): string
    {
        ApiError::require((int) $request->server('CONTENT_LENGTH') <= Admission::BODY_LIMIT, 'LIMIT');
        $bytes = stream_get_contents($request->getContent(true), Admission::BODY_LIMIT + 1);
        ApiError::require($bytes !== false && strlen($bytes) <= Admission::BODY_LIMIT, 'LIMIT');

        return $bytes;
    }

    public function cover(string $item, ?string $place): ?string
    {
        return $this->association($item, $place, 'cover')->value('digest');
    }

    private function association(string $item, ?string $place, string $role): Builder
    {
        return $this->store->table('attachment')->where([
            'item_id' => $item, 'place_id' => $place, 'role' => $role, 'detached' => false,
        ]);
    }

    /** @param array<array-key, mixed> $file */
    public function available(array $file, string $now): bool
    {
        $digest = $file['digest'];
        $blob = $this->store->table('blob')->where('digest', $digest)->first();
        if ($blob === null || $blob->media_type !== $file['mediaType'] || $blob->byte_length !== $file['bytes']) {
            return false;
        }
        $staged = $this->store->table('staged_upload')->where(['actor_id' => $this->access->actor, 'digest' => $digest])
            ->where('expires_at', '>', $now)->exists();

        return ($staged || $this->retained($digest)) && Media::read($digest) !== null;
    }

    private function retained(string $digest): bool
    {
        $references = $this->store->table('intake_evidence_link')->where('digest', $digest)
            ->select('plan_id', 'version')->union($this->store->table('intake_media as m')
            ->join('attachment as a', 'a.id', '=', 'm.attachment_id')->where('a.digest', $digest)->select('m.plan_id', 'm.version'));
        $scopes = $this->store->db->query()->fromSub($references, 'r')
            ->join('kufang.intake_plan as p', 'p.id', '=', 'r.plan_id')
            ->join('kufang.intake_plan_version as v', static fn ($join) => $join
                ->on('v.plan_id', '=', 'r.plan_id')->on('v.version', '=', 'r.version'))
            ->where('p.account_id', $this->access->actor)->pluck('v.scope');
        foreach ($scopes as $scope) {
            try {
                IntakeScope::visibleStored($this->access, $this->store, json_decode($scope, true, 512, JSON_THROW_ON_ERROR));

                return true;
            } catch (ApiError $error) {
                if ($error->error !== 'NOT_FOUND') {
                    throw $error;
                }
            }
        }

        return false;
    }

    /** @return array<array-key, mixed> */
    public function priorDigests(\stdClass $opening): array
    {
        $identity = ['plan_id' => $opening->plan_id, 'version' => $opening->version, 'room_id' => $opening->room_id];
        $files = $this->store->table('intake_evidence_link')->where($identity)->pluck('digest')->all();
        $sources = $this->store->table('intake_opening_observation as o')
            ->join('intake_observation_revision as r', static fn ($join) => $join->on('r.observation_id', '=', 'o.observation_id')
                ->on('r.revision', '=', 'o.observation_revision'))
            ->join('intake_collection_revision as c', static fn ($join) => $join->on('c.collection_id', '=', 'r.collection_id')
                ->on('c.revision', '=', 'r.collection_revision'))
            ->where(['o.plan_id' => $opening->plan_id, 'o.version' => $opening->version, 'o.room_id' => $opening->room_id])
            ->get(['r.snapshot as observation', 'c.snapshot as collection']);
        foreach ($sources as $source) {
            foreach ([$source->observation, $source->collection] as $snapshot) {
                $accepted = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
                $files = [...$files, ...array_column($accepted['files'], 'digest')];
            }
        }
        $media = $this->store->table('intake_media as m')->join('attachment as a', 'a.id', '=', 'm.attachment_id')
            ->where(['m.plan_id' => $opening->plan_id, 'm.version' => $opening->version])
            ->where(fn ($query) => $query->whereNull('a.place_id')->orWhereIn('a.place_id', [
                $opening->room_id, ...$this->access->descendants($opening->room_id),
            ]))->pluck('a.digest')->all();

        return array_values(array_unique([...$files, ...$media]));
    }

    /** @param array<array-key, mixed> $row */
    public function associate(array $row, string $type, string $now): string
    {
        $query = $this->association($row['itemId'], $row['placeId'], $row['role']);
        $existing = (clone $query)->where('digest', $row['digest'])->value('id');
        if ($existing !== null) {
            return $existing;
        }
        if ($row['role'] === 'cover') {
            $query->update(['detached' => true]);
        }
        $id = (string) Str::uuid();
        $this->store->table('attachment')->insert([
            'id' => $id, 'item_id' => $row['itemId'], 'place_id' => $row['placeId'],
            'role' => $row['role'], 'digest' => $row['digest'], 'filename' => $row['filename'], 'required' => false,
        ]);
        if ($type !== 'application/pdf') {
            $this->store->enqueue('thumbnail', $row['digest'].':'.Media::PROFILE, $this->access->actor, $now,
                ['originalDigest' => $row['digest'], 'profile' => Media::PROFILE]);
        }
        $this->store->audit($this->access->actor, $now, 'attachment', $id, 'intake_associate', [
            'itemId' => $row['itemId'], 'placeId' => $row['placeId'], 'role' => $row['role'], 'digest' => $row['digest'],
        ]);

        return $id;
    }
}
