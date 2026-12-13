<?php

namespace App\Domain\Media;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

final class ItemMedia
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    public function attachments(string $item, ?string $place): Builder
    {
        return $this->store->table('attachment')->where(['item_id' => $item, 'place_id' => $place]);
    }

    private function scopeRow(string $item, ?string $place): Builder
    {
        return $this->store->table('m4_media_scope')->where(['item_id' => $item, 'place_id' => $place]);
    }

    public function version(string $item, ?string $place): int
    {
        return (int) ($this->scopeRow($item, $place)->value('version') ?? 1);
    }

    public function bump(string $item, ?string $place): int
    {
        $version = $this->version($item, $place);
        ApiError::require($version < 2147483647, 'LIMIT');
        $this->store->table('m4_media_scope')->insertOrIgnore(['item_id' => $item, 'place_id' => $place, 'version' => $version]);
        $this->scopeRow($item, $place)->update(['version' => $version + 1]);

        return $version + 1;
    }

    public function canEdit(?string $place): bool
    {
        return $this->access->mode('catalog_write') === 'direct' && $this->access->mode('attach', $place) === 'direct';
    }

    public function append(string $id, string $item, ?string $place): void
    {
        $gallery = $this->gallery($item, $place);
        $this->setPosition($id, 1 + (int) $gallery->max('layout.position'));
    }

    private function gallery(string $item, ?string $place): Builder
    {
        return $this->attachments($item, $place)
            ->join('m4_media_item_attachment as layout', 'layout.attachment_id', '=', 'attachment.id')
            ->where(['role' => 'gallery', 'detached' => false]);
    }

    private function setPosition(string $attachment, int $position): void
    {
        $this->store->table('m4_media_item_attachment')->updateOrInsert(['attachment_id' => $attachment], ['position' => $position]);
    }

    public function supersede(string $item, ?string $place, ?string $replacementDigest = null): void
    {
        $active = $this->attachments($item, $place)->where(['role' => 'cover', 'detached' => false]);
        $cover = $active->first(['id', 'digest']);
        // ZIP publication and intake acquire the same digest guards in sorted order.
        $digests = array_unique(array_filter([$cover?->digest, $replacementDigest]));
        sort($digests, SORT_STRING);
        foreach ($digests as $digest) {
            $this->store->guard('blob', $digest);
        }
        if ($cover !== null) {
            $active->where('id', $cover->id)->update(['detached' => true]);
            $this->store->table('m4_media_item_attachment')->insert(['attachment_id' => $cover->id, 'superseded' => true]);
        }
    }

    /** @return array{itemId:string,images:list<array{attachmentId:string,placeId:?string,role:string,previewUrl:string,thumbnailUrl:string}>} */
    public function images(string $item, ?string $selected): array
    {
        if ($selected !== null) {
            $this->access->visiblePlace($selected);
        }
        $this->access->visibleCatalogReference($item);
        $places = array_keys(array_filter($this->access->places, fn ($place) => $this->access->placeVisible($place->id)));
        $rows = $this->store->table('attachment')
            ->join('blob', 'blob.digest', '=', 'attachment.digest')
            ->leftJoin('m4_media_item_attachment as layout', 'layout.attachment_id', '=', 'attachment.id')
            ->where('attachment.item_id', $item)->where('attachment.detached', false)
            ->whereRaw('layout.superseded IS DISTINCT FROM TRUE')
            ->whereIn('attachment.role', ['cover', 'gallery'])
            ->whereIn('blob.media_type', [...Media::NATIVE_IMAGE_TYPES, 'image/webp'])
            ->where(fn (Builder $query) => $query->whereNull('attachment.place_id')->orWhereIn('attachment.place_id', $places))
            ->orderByRaw('CASE WHEN attachment.place_id = CAST(? AS uuid) THEN 0 WHEN attachment.place_id IS NULL THEN 1 ELSE 2 END', [$selected])
            ->orderBy('attachment.place_id')->orderBy('attachment.role')->orderBy('layout.position')->orderBy('attachment.id')
            ->get(['attachment.id', 'attachment.place_id', 'attachment.role']);

        return ['itemId' => $item, 'images' => $rows->map(static function (stdClass $row): array {
            $url = '/api/v1/attachments/'.$row->id;

            return ['attachmentId' => $row->id, 'placeId' => $row->place_id, 'role' => $row->role,
                'previewUrl' => $url.'/preview', 'thumbnailUrl' => $url.'/thumbnail'];
        })->all()];
    }

    /** @return array{itemId:string,scopes:list<array<array-key,mixed>>} */
    public function read(string $item, ?string $selected): array
    {
        $this->access->visibleCatalogReference($item);
        if ($selected !== null) {
            $this->access->visiblePlace($selected);
            $scope = $this->scope($item, $selected);
            $scope['cover'] ??= $this->scope($item, null)['cover'];

            return ['itemId' => $item, 'scopes' => [$scope]];
        }
        $places = $this->store->table('m4_media_scope')->where('item_id', $item)->whereNotNull('place_id')
            ->orderBy('place_id')->pluck('place_id')->filter(fn ($id) => $this->access->placeVisible($id))->all();
        $scopes = [];
        foreach ([null, ...$places] as $place) {
            $scopes[] = $this->scope($item, $place);
        }

        return ['itemId' => $item, 'scopes' => $scopes];
    }

    /** @return array<array-key,mixed> */
    public function scope(string $item, ?string $place): array
    {
        $canEdit = $this->canEdit($place);
        $correct = $canEdit && $this->access->mode('correct', $place) === 'direct';
        $rows = $this->attachments($item, $place)->join('blob', 'blob.digest', '=', 'attachment.digest')
            ->leftJoin('m4_media_item_attachment as layout', 'layout.attachment_id', '=', 'attachment.id')
            ->where(static fn ($query) => $query->where('detached', false)->orWhere('layout.superseded', true))
            ->orderBy('layout.position')->orderBy('attachment.id')
            ->select(['attachment.*', 'blob.media_type'])
            ->selectRaw('EXISTS (SELECT 1 FROM kufang.intake_media im WHERE im.attachment_id = attachment.id) AS intake_retained')->get();
        $cover = null;
        $gallery = $files = $retained = [];
        foreach ($rows as $row) {
            $summary = Associations::summary($row, $correct && self::detachable($row) && ! $row->intake_retained);
            if ($row->detached) {
                $retained[] = $summary;
            } elseif ($row->role === 'cover') {
                $cover = $summary;
            } elseif ($row->role === 'gallery') {
                $gallery[] = $summary;
            } else {
                $files[] = $summary;
            }
        }

        return ['placeId' => $place, 'version' => $this->version($item, $place), 'cover' => $cover,
            'gallery' => $gallery, 'files' => $files, 'retained' => $retained, 'canEdit' => $canEdit];
    }

    /** @param array<array-key,mixed> $input
     * @return array{attachmentId:string,version:int}
     */
    public function add(string $item, array $input, string $now): array
    {
        $place = $input['placeId'];
        $this->checkWrite($item, $place, $input['expectedVersion']);
        $role = $input['role'];
        $types = match ($role) {
            'gallery' => Media::NATIVE_IMAGE_TYPES,
            'manual' => ['application/pdf'],
            'document' => ['text/plain'],
            default => throw new \LogicException('Unknown item media role'),
        };
        $upload = (new Associations($this->store, $this->access))->upload($input['uploadId'], $types, $now);
        ApiError::require(! $this->attachments($item, $place)->where([
            'role' => $role, 'digest' => $upload->digest, 'detached' => false,
        ])->exists(), 'IDENTITY_CONFLICT', '/uploadId');
        $id = (string) Str::uuid();
        $this->store->table('attachment')->insert([
            'id' => $id, 'digest' => $upload->digest, 'item_id' => $item, 'place_id' => $place, 'role' => $role,
            'required' => false, 'media_optional' => true, 'filename' => $input['filename'],
        ]);
        if ($role === 'gallery') {
            $this->append($id, $item, $place);
            MediaWork::queueImage($this->store, $upload->digest, $this->access->actor, $now);
        }
        $this->store->audit($this->access->actor, $now, 'attachment', $id, 'media_attach', ['uploadId' => $upload->id]);

        return ['attachmentId' => $id, 'version' => $this->bump($item, $place)];
    }

    /** @param array<array-key,mixed> $input
     * @return array<array-key,mixed>
     */
    public function layout(string $item, array $input, string $now): array
    {
        $place = $input['placeId'];
        $this->checkWrite($item, $place, $input['expectedVersion']);
        $active = $this->attachments($item, $place)->where('detached', false);
        $gallery = $this->gallery($item, $place)->orderBy('layout.position')->orderBy('attachment.id')->pluck('attachment.id')->all();
        $order = $input['galleryAttachmentIds'];
        $cover = (clone $active)->where('role', 'cover')->first();
        $selected = $input['coverAttachmentId'] === null ? null : $this->store->table('attachment')->where('id', $input['coverAttachmentId'])->first();

        if ($input['coverAttachmentId'] !== null) {
            ApiError::require($selected !== null && ! $selected->detached && $selected->item_id === $item
                && $selected->place_id === $place && in_array($selected->role, ['gallery', 'cover'], true), 'DEPENDENCY');
            $type = $this->store->table('blob')->where('digest', $selected->digest)->value('media_type');
            ApiError::require(in_array($type, [...Media::NATIVE_IMAGE_TYPES, 'image/webp'], true), 'DEPENDENCY');
        }
        foreach (array_chunk($order, 1000) as $ids) {
            ApiError::require($this->attachments($item, $place)->whereIn('id', $ids)->count() === count($ids), 'DEPENDENCY');
        }
        ApiError::require(count($order) === count($gallery) && array_diff($order, $gallery) === [], 'INVALID_FIELD', '/galleryAttachmentIds');

        $coverChanged = $cover?->digest !== $selected?->digest;
        if ($coverChanged) {
            $this->changeCover($item, $place, $selected, $now);
        }
        if ($gallery !== $order) {
            foreach (array_chunk($order, 1000, true) as $ids) {
                $positions = [];
                foreach ($ids as $index => $id) {
                    $positions[] = ['attachment_id' => $id, 'position' => $index + 1];
                }
                $this->store->table('m4_media_item_attachment')->upsert($positions, ['attachment_id'], ['position']);
            }
        }
        if ($coverChanged || $gallery !== $order) {
            $this->bump($item, $place);
            $this->store->audit($this->access->actor, $now, 'item', $item, 'media_layout', [
                'placeId' => $place, 'coverAttachmentId' => $input['coverAttachmentId'], 'galleryAttachmentIds' => $order,
            ]);
        }

        return $this->scope($item, $place);
    }

    private function changeCover(string $item, ?string $place, ?stdClass $selected, string $now): void
    {
        $this->supersede($item, $place, $selected?->digest);
        if ($selected === null) {
            return;
        }
        ApiError::require(Media::read($selected->digest) !== null, 'FILE_REQUIRED');
        $this->store->table('attachment')->insert([
            'id' => (string) Str::uuid(), 'digest' => $selected->digest, 'item_id' => $item, 'place_id' => $place,
            'role' => 'cover', 'required' => false, 'filename' => $selected->filename,
        ]);
        MediaWork::queueImage($this->store, $selected->digest, $this->access->actor, $now);
    }

    /** @return array{id:string,detached:true,version:int} */
    public function detach(string $item, stdClass $attachment, int $version, string $now): array
    {
        ApiError::require($attachment->item_id === $item, 'DEPENDENCY');
        $place = $attachment->place_id;
        $this->checkWrite($item, $place, $version);
        ApiError::require($this->access->mode('correct', $place) === 'direct', 'FORBIDDEN');
        ApiError::require(self::detachable($attachment)
            && ! $this->store->table('intake_media')->where('attachment_id', $attachment->id)->exists(), 'REFERENCE_IN_USE');
        (new Associations($this->store, $this->access))->detach($attachment, $now);

        return ['id' => $attachment->id, 'detached' => true, 'version' => $this->bump($item, $place)];
    }

    private static function detachable(stdClass $attachment): bool
    {
        return ! $attachment->detached && ! $attachment->required
            && in_array($attachment->role, ['gallery', 'manual', 'document'], true);
    }

    private function checkWrite(string $item, ?string $place, int $version): void
    {
        ApiError::require($this->version($item, $place) === $version, 'STALE_VERSION');
        ApiError::require($this->canEdit($place), 'FORBIDDEN');
    }
}
