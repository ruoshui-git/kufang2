<?php

namespace App\Http\M4;

use App\Domain\Access\Access;
use App\Domain\Media\Associations;
use App\Domain\Media\ItemMedia;
use App\Domain\Media\Media;
use App\Domain\Media\MediaTargets;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\CommandResult;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MediaEndpoints
{
    public const READS = [
        'GET /items/{id}/media', 'GET /events/{E}/media',
        'GET /attachments/{id}/preview', 'GET /attachments/{id}/retained/original',
    ];

    public const WRITES = [
        'POST /media/uploads', 'POST /items/{id}/media', 'PUT /items/{id}/media/layout',
        'DELETE /items/{id}/media/{attachmentId}', 'POST /events/{E}/media', 'DELETE /events/{E}/media/{attachmentId}',
    ];

    public const PAGES = ['/items/{id}/media' => ['items.media', 'ItemMedia', 'GET /items/{id}/media']];

    /** @return array{bytes:string,type:string} */
    public static function upload(Request $request): array
    {
        $contentType = $request->headers->all('Content-Type');
        $encoding = $request->headers->all('Content-Encoding');
        ApiError::require($encoding === [] || (count($encoding) === 1 && strtolower($encoding[0]) === 'identity'), 'UNSUPPORTED_MEDIA');
        $type = strtolower($contentType[0] ?? '');
        if (preg_match('/\Atext\/plain(?:[ \t]*;[ \t]*charset=(?:"utf-8"|utf-8))?\z/', $type) === 1) {
            $type = 'text/plain';
        }
        $limit = ($type === 'text/plain' ? 1 : 16) * 1024 * 1024;
        ApiError::require((int) $request->server('CONTENT_LENGTH') <= $limit, 'LIMIT');
        $bytes = stream_get_contents($request->getContent(true), $limit + 1);
        ApiError::require($bytes !== false && strlen($bytes) <= $limit, 'LIMIT');
        ApiError::require(count($contentType) === 1 && in_array($type, ['text/plain', 'application/pdf'], true), 'UNSUPPORTED_MEDIA');
        if ($type === 'application/pdf') {
            Media::validatePdf($bytes);
        } else {
            ApiError::require($bytes !== '' && preg_match('//u', $bytes) === 1 && ! str_contains($bytes, "\0"), 'UNSUPPORTED_MEDIA');
        }

        return ['bytes' => $bytes, 'type' => $type];
    }

    /** @param array<string,string> $target
     * @return array<array-key,mixed>|Response
     */
    public static function read(Store $store, Access $access, string $command, array $target, Request $request, string $now): array|Response
    {
        $query = Wire::normalize((object) $request->query->all(), $command === 'GET /items/{id}/media'
            ? ['placeId' => '?uuid'] : []);

        return match ($command) {
            'GET /items/{id}/media' => (new ItemMedia($store, $access))->read($target['id'], $query['placeId']),
            'GET /events/{E}/media' => (new Associations($store, $access))->event($target['E']),
            'GET /attachments/{id}/preview' => (new Media($store))->variant($target['id'], $access, false),
            'GET /attachments/{id}/retained/original' => (new Media($store))->variant($target['id'], $access, true),
            default => throw new \LogicException('Unknown media read'),
        };
    }

    /** @return array<array-key,mixed>|null */
    public static function eventPage(Store $store, Access $access, string $id): ?array
    {
        try {
            return (new Associations($store, $access))->event($id);
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return null;
        }
    }

    /** @return array<array-key,mixed> */
    public static function normalize(string $command, mixed $body): array
    {
        $file = ['uploadId' => 'uuid', 'filename' => 'text'];
        $input = Wire::normalize($body, match ($command) {
            'POST /media/uploads' => ['digest' => 'digest', 'mediaType' => 'application/pdf|text/plain'],
            'POST /items/{id}/media' => ['placeId' => '?uuid', 'expectedVersion' => 'version', 'role' => 'gallery|manual|document'] + $file,
            'PUT /items/{id}/media/layout' => ['placeId' => '?uuid', 'expectedVersion' => 'version',
                'coverAttachmentId' => '?uuid', 'galleryAttachmentIds' => ['list', 'uuid', null]],
            'DELETE /items/{id}/media/{attachmentId}' => ['expectedVersion' => 'version'],
            'POST /events/{E}/media' => $file,
            'DELETE /events/{E}/media/{attachmentId}' => [],
            default => throw new \LogicException('Unknown media write'),
        });
        if (isset($input['filename'])) {
            $filename = $input['filename'];
            ApiError::require(strlen($filename) <= 255 && ! in_array($filename, ['.', '..'], true)
                && preg_match('/\S/u', $filename) === 1 && ! str_contains($filename, '\\')
                && preg_match('~[\p{Cc}/]~u', $filename) === 0, 'INVALID_FIELD', '/filename');
        }
        $seen = [];
        foreach ($input['galleryAttachmentIds'] ?? [] as $index => $id) {
            ApiError::require(! isset($seen[$id]), 'INVALID_FIELD', '/galleryAttachmentIds/'.$index);
            $seen[$id] = true;
        }

        return $input;
    }

    /** @param array<string,string> $target
     * @param  array<array-key,mixed>  $input
     * @param  array<array-key,mixed>|null  $retained
     * @return array<array-key,mixed>
     */
    public static function targets(Store $store, Access $access, string $command, array $target, array $input, string $now, ?array $retained): array
    {
        return (new MediaTargets($store, $access))->lock($target, $input, $retained);
    }

    /** @param array<string,string> $target
     * @param  array<array-key,mixed>  $input
     */
    public static function write(Store $store, Access $access, string $command, array $target, array $input, string $now, ?string $session, ?string $upload): CommandResult
    {
        $item = new ItemMedia($store, $access);
        $events = new Associations($store, $access);
        $attachment = isset($target['attachmentId'])
            ? (new Media($store))->association($target['attachmentId'], $access, receipt: true) : null;

        return match ($command) {
            'POST /media/uploads' => new CommandResult((new Media($store))->stage($input['digest'], $input['mediaType'], $upload ?? throw new \LogicException('Missing stage bytes'), $access, $now), 201),
            'POST /items/{id}/media' => new CommandResult($item->add($target['id'], $input, $now), 201),
            'PUT /items/{id}/media/layout' => new CommandResult($item->layout($target['id'], $input, $now), 200),
            'DELETE /items/{id}/media/{attachmentId}' => new CommandResult($item->detach($target['id'], $attachment ?? throw new \LogicException('Missing attachment target'), $input['expectedVersion'], $now), 200),
            'POST /events/{E}/media' => new CommandResult($events->addToEvent($target['E'], $input, $now), 201),
            'DELETE /events/{E}/media/{attachmentId}' => new CommandResult($events->detachFromEvent($target['E'], $attachment ?? throw new \LogicException('Missing attachment target'), $now), 200),
            default => throw new \LogicException('Unknown media write'),
        };
    }
}
