<?php

namespace App\Domain\Intake;

use App\Domain\Access\Access;
use App\Domain\Media\ItemMedia;
use App\Domain\Media\Media;
use App\Domain\Media\MediaWork;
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
            Media::validatePdf($bytes);
        } else {
            Media::image($bytes, $type, $request, 'POST /intake/evidence');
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

    /** @param array<array-key, mixed> $row */
    public function associate(array $row, string $type, string $now): string
    {
        $query = $this->association($row['itemId'], $row['placeId'], $row['role']);
        $existing = (clone $query)->where('digest', $row['digest'])->value('id');
        if ($existing !== null) {
            return $existing;
        }
        $layout = new ItemMedia($this->store, $this->access);
        if ($row['role'] === 'cover') {
            $layout->supersede($row['itemId'], $row['placeId']);
        }
        $id = (string) Str::uuid();
        $this->store->table('attachment')->insert([
            'id' => $id, 'item_id' => $row['itemId'], 'place_id' => $row['placeId'],
            'role' => $row['role'], 'digest' => $row['digest'], 'filename' => $row['filename'], 'required' => false,
        ]);
        if ($row['role'] === 'gallery') {
            $layout->append($id, $row['itemId'], $row['placeId']);
        }
        $layout->bump($row['itemId'], $row['placeId']);
        if ($type !== 'application/pdf') {
            MediaWork::queueThumbnail($this->store, $row['digest'], $this->access->actor, $now);
            MediaWork::queueImage($this->store, $row['digest'], $this->access->actor, $now);
        }
        $this->store->audit($this->access->actor, $now, 'attachment', $id, 'intake_associate', [
            'itemId' => $row['itemId'], 'placeId' => $row['placeId'], 'role' => $row['role'], 'digest' => $row['digest'],
        ]);

        return $id;
    }
}
