<?php

namespace App\Domain\Media;

use App\Domain\Access\Access;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Illuminate\Support\Str;
use stdClass;

final class Associations
{
    public function __construct(private readonly Store $store, private readonly Access $access) {}

    /** @return array{id:string,role:string,filename:string,mediaType:string,canDetach:bool,previewUrl:?string,originalUrl:string} */
    public static function summary(stdClass $row, bool $canDetach): array
    {
        $path = '/api/v1/attachments/'.$row->id;

        return [
            'id' => $row->id, 'role' => $row->role, 'filename' => $row->filename,
            'mediaType' => $row->media_type, 'canDetach' => $canDetach && ! $row->detached,
            'previewUrl' => $row->detached ? null : $path.'/preview',
            'originalUrl' => $path.($row->detached ? '/retained/original' : '/original'),
        ];
    }

    /** @param list<string> $types */
    public function upload(string $id, array $types, string $now): stdClass
    {
        $this->store->guard('upload', $id);
        $upload = $this->store->table('staged_upload')->where('id', $id)->first();
        ApiError::require($upload !== null, 'FILE_REQUIRED', '/uploadId');
        ApiError::require($upload->actor_id === $this->access->actor, 'NOT_FOUND');
        $this->store->guard('blob', $upload->digest);
        $type = $this->store->table('blob')->where('digest', $upload->digest)->value('media_type');
        ApiError::require(Wire::instant($upload->expires_at) > $now && in_array($type, $types, true)
            && Media::read($upload->digest) !== null, 'FILE_REQUIRED', '/uploadId');
        $upload->media_type = $type;

        return $upload;
    }

    /** @return array{eventId:string,files:list<array<array-key,mixed>>,retained:list<never>,canEdit:bool} */
    public function event(string $event): array
    {
        Media::wholeEvent($this->store, $this->access, $event);
        $editable = ! $this->compensated($event);
        $canEdit = $editable && $this->eventAuthority($event, 'attach');
        $canDetach = $canEdit && $this->eventAuthority($event, 'correct');
        $rows = $this->store->table('attachment')->join('blob', 'blob.digest', '=', 'attachment.digest')
            ->where(['event_id' => $event, 'detached' => false])->orderBy('attachment.id')
            ->get(['attachment.*', 'blob.media_type']);
        $files = [];
        foreach ($rows as $row) {
            if ($row->place_id === null || $this->access->placeVisible($row->place_id)) {
                $files[] = self::summary($row, $canDetach && $row->media_optional);
            }
        }

        return ['eventId' => $event, 'files' => $files, 'retained' => [], 'canEdit' => $canEdit];
    }

    /** @param array<array-key,mixed> $input
     * @return array{attachmentId:string}
     */
    public function addToEvent(string $event, array $input, string $now): array
    {
        ApiError::require($this->eventAuthority($event, 'attach'), 'FORBIDDEN');
        ApiError::require(! $this->compensated($event), 'DEPENDENCY');
        $upload = $this->upload($input['uploadId'], [...Media::NATIVE_IMAGE_TYPES, 'application/pdf', 'text/plain'], $now);
        ApiError::require(! $this->store->table('attachment')->where([
            'event_id' => $event, 'digest' => $upload->digest, 'detached' => false,
        ])->exists(), 'IDENTITY_CONFLICT', '/uploadId');
        $id = (string) Str::uuid();
        $this->store->table('attachment')->insert([
            'id' => $id, 'digest' => $upload->digest, 'event_id' => $event, 'role' => 'evidence',
            'required' => false, 'media_optional' => true, 'filename' => $input['filename'],
        ]);
        if (in_array($upload->media_type, Media::NATIVE_IMAGE_TYPES, true)) {
            MediaWork::queueImage($this->store, $upload->digest, $this->access->actor, $now, $event);
        }
        $this->store->audit($this->access->actor, $now, 'attachment', $id, 'media_attach', ['uploadId' => $upload->id], $event);

        return ['attachmentId' => $id];
    }

    /** @return array{id:string,detached:true} */
    public function detachFromEvent(string $event, stdClass $attachment, string $now): array
    {
        ApiError::require($this->eventAuthority($event, 'attach') && $this->eventAuthority($event, 'correct'), 'FORBIDDEN');
        ApiError::require($attachment->event_id !== null && (string) $attachment->event_id === $event
            && ! $this->compensated($event), 'DEPENDENCY');
        ApiError::require(! $attachment->detached && $attachment->media_optional, 'REFERENCE_IN_USE');
        $this->detach($attachment, $now);

        return ['id' => $attachment->id, 'detached' => true];
    }

    public function detach(stdClass $attachment, string $now): void
    {
        $this->store->guard('blob', $attachment->digest);
        $this->store->table('attachment')->where('id', $attachment->id)->update(['detached' => true]);
        $this->store->audit($this->access->actor, $now, 'attachment', $attachment->id, 'media_detach', [],
            $attachment->event_id === null ? null : (string) $attachment->event_id);
    }

    private function compensated(string $event): bool
    {
        return $this->store->table('event')->where('original_id', $event)->whereIn('kind', ['reverse', 'correction'])->exists();
    }

    private function eventAuthority(string $event, string $action): bool
    {
        $places = $this->access->eventScope($event);

        return array_all($places === [] ? [null] : $places, fn ($place) => $this->access->mode($action, $place) === 'direct');
    }
}
