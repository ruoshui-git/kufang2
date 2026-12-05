<?php

namespace App\Domain\Media;

use App\Domain\Access\Access;
use App\Domain\Reports\Reports;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Domain\Stock\WriteScope;
use DateTimeImmutable;
use GdImage;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class Media
{
    public const ROOT = '/var/lib/kufang/private';

    public const PROFILE = 'thumbnail';

    private const NATIVE_IMAGE_TYPES = ['image/jpeg', 'image/png'];

    public function __construct(private readonly Store $store) {}

    /** @return array{bytes: string, type: string} */
    public static function upload(Request $request): array
    {
        $type = strtolower((string) $request->header('Content-Type'));
        ApiError::require(in_array($type, self::NATIVE_IMAGE_TYPES, true), 'UNSUPPORTED_MEDIA');
        $limit = 16 * 1024 * 1024;
        ApiError::require((int) $request->server('CONTENT_LENGTH') <= $limit, 'LIMIT');
        $stream = $request->getContent(true);
        $bytes = stream_get_contents($stream, $limit + 1);
        ApiError::require($bytes !== false && strlen($bytes) <= $limit, 'LIMIT');
        self::image($bytes, $type);

        return ['bytes' => $bytes, 'type' => $type];
    }

    public static function image(string $bytes, string $type): GdImage
    {
        $info = @getimagesizefromstring($bytes);
        ApiError::require($info !== false && $info['mime'] === $type, 'UNSUPPORTED_MEDIA');
        ApiError::require($info[0] > 0 && $info[1] > 0, 'UNSUPPORTED_MEDIA');
        ApiError::require($info[0] <= intdiv(50_000_000, $info[1]), 'LIMIT');
        if ($type === 'image/webp') {
            self::stillWebp($bytes);
        } else {
            $end = $type === 'image/jpeg' ? "\xff\xd9" : "\0\0\0\0IEND\xae\x42\x60\x82";
            ApiError::require(str_ends_with($bytes, $end), 'UNSUPPORTED_MEDIA');
        }
        // One GD decoder across HTTP requests and thumbnail workers. The OS
        // releases the permit even if the process exits during decoding.
        $permit = fopen(self::ROOT.'/.decode-lock', 'c');
        if ($permit === false) {
            throw new RuntimeException('Unable to open image decoder permit');
        }
        try {
            ApiError::require(flock($permit, LOCK_EX | LOCK_NB), 'RETRYABLE');

            return self::decode($bytes);
        } finally {
            fclose($permit);
        }
    }

    private static function stillWebp(string $bytes): void
    {
        $length = strlen($bytes);
        ApiError::require($length >= 20 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP'
            && unpack('V', $bytes, 4)[1] === $length - 8, 'UNSUPPORTED_MEDIA');
        $offset = 12;
        $images = 0;
        while ($offset < $length) {
            ApiError::require($length - $offset >= 8, 'UNSUPPORTED_MEDIA');
            $chunk = substr($bytes, $offset, 4);
            $size = unpack('V', $bytes, $offset + 4)[1];
            ApiError::require(! in_array($chunk, ['ANIM', 'ANMF'], true)
                && $size <= $length - $offset - 8, 'UNSUPPORTED_MEDIA');
            if ($chunk === 'VP8X') {
                ApiError::require($offset === 12 && $size === 10 && (ord($bytes[$offset + 8]) & 2) === 0, 'UNSUPPORTED_MEDIA');
            }
            if ($chunk === 'VP8 ' || $chunk === 'VP8L') {
                $images++;
            }
            $offset += 8 + $size + ($size % 2);
        }
        ApiError::require($offset === $length && $images === 1, 'UNSUPPORTED_MEDIA');
    }

    private static function decode(string $bytes): GdImage
    {
        $valid = true;
        set_error_handler(static function () use (&$valid): bool {
            $valid = false;

            return true;
        });
        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        ApiError::require($valid && $image instanceof GdImage, 'UNSUPPORTED_MEDIA');

        return $image;
    }

    public static function thumbnail(string $bytes, string $type): string
    {
        $source = self::image($bytes, $type);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 256 / max($width, $height));
        $w = max(1, (int) round($scale * $width));
        $h = max(1, (int) round($scale * $height));
        $result = imagecreatetruecolor($w, $h);
        if ($result === false) {
            throw new RuntimeException('Unable to allocate thumbnail');
        }
        imagealphablending($result, false);
        imagesavealpha($result, true);
        imagecopyresampled($result, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        try {
            $written = match ($type) {
                'image/png' => imagepng($result),
                'image/webp' => imagewebp($result),
                default => imagejpeg($result),
            };
            if (! $written) {
                throw new RuntimeException('Unable to encode thumbnail');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private static function path(string $digest): string
    {
        return self::ROOT.'/'.$digest;
    }

    public static function read(string $digest): ?string
    {
        $path = self::path($digest);
        $bytes = is_file($path) ? @file_get_contents($path) : false;

        return $bytes !== false && hash_equals($digest, hash('sha256', $bytes)) ? $bytes : null;
    }

    public static function durable(string $bytes, string $digest): void
    {
        $path = self::path($digest);
        $temporary = tempnam(self::ROOT, '.stage-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to stage private bytes');
        }
        try {
            $file = fopen($temporary, 'wb');
            if ($file === false) {
                throw new RuntimeException('Unable to open private staging file');
            }
            try {
                if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                    throw new RuntimeException('Unable to sync private bytes');
                }
            } finally {
                fclose($file);
            }
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Unable to publish private path');
            }
            $directory = fopen(self::ROOT, 'rb');
            if ($directory === false) {
                throw new RuntimeException('Unable to open private directory');
            }
            try {
                if (! fsync($directory)) {
                    throw new RuntimeException('Unable to sync private directory');
                }
            } finally {
                fclose($directory);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function record(string $digest, string $bytes, string $type, string $now): void
    {
        $this->store->table('blob')->insertOrIgnore([
            'digest' => $digest, 'byte_length' => strlen($bytes), 'media_type' => $type, 'created_at' => $now,
        ]);
    }

    /** @return array{uploadId: string, digest: string, bytes: int} */
    public function stage(string $digest, string $type, string $bytes, Access $access, string $now): array
    {
        $this->store->guard('blob', $digest);
        self::durable($bytes, $digest);
        $this->record($digest, $bytes, $type, $now);
        $expiry = (new DateTimeImmutable($now))->modify('+24 hours')->format(Wire::INSTANT);
        $id = (string) Str::uuid();
        $this->store->table('staged_upload')->insert([
            'id' => $id, 'actor_id' => $access->actor, 'digest' => $digest, 'expires_at' => $expiry,
        ]);

        return ['uploadId' => $id, 'digest' => $digest, 'bytes' => strlen($bytes)];
    }

    /**
     * @param  array<array-key, mixed>  $evidence
     * @param  array<array-key, mixed>  $indices
     */
    public function attach(array $evidence, string $event, Access $access, string $now, array $indices): void
    {
        if ($evidence === []) {
            return;
        }
        $uploads = [];
        foreach ($evidence as $entry) {
            $id = $entry['uploadId'];
            $this->store->guard('upload', $id);
            $uploads[$id] = $this->store->table('staged_upload')->where('id', $id)->first();
        }
        $digests = array_unique(array_map(static fn ($upload) => $upload->digest, $uploads));
        sort($digests, SORT_STRING);
        foreach ($digests as $digest) {
            $this->store->guard('blob', $digest);
        }
        usort($evidence, static fn ($a, $b) => $indices[$a['uploadId']] <=> $indices[$b['uploadId']]);
        $seen = [];
        foreach ($evidence as $entry) {
            $upload = $uploads[$entry['uploadId']];
            ApiError::require(! isset($seen[$upload->digest]), 'IDENTITY_CONFLICT', '/evidence/'.$indices[$upload->id].'/uploadId');
            $seen[$upload->digest] = true;
        }
        foreach ($evidence as $entry) {
            $upload = $uploads[$entry['uploadId']];
            $pointer = '/evidence/'.$indices[$upload->id].'/uploadId';
            $type = $this->store->table('blob')->where('digest', $upload->digest)->value('media_type');
            ApiError::require($upload->actor_id === $access->actor && Wire::instant($upload->expires_at) > $now
                && in_array($type, self::NATIVE_IMAGE_TYPES, true)
                && self::read($upload->digest) !== null, 'FILE_REQUIRED', $pointer);
            $this->store->table('attachment')->insert([
                'id' => (string) Str::uuid(), 'digest' => $upload->digest, 'event_id' => $event,
                'role' => 'evidence', 'filename' => $entry['filename'], 'required' => $entry['required'],
            ]);
            $this->store->enqueue('thumbnail', $upload->digest.':'.self::PROFILE, $access->actor, $now,
                ['originalDigest' => $upload->digest, 'profile' => self::PROFILE], event: $event);
        }
    }

    /** @param array{uploadId:string,filename:string} $input
     * @return array{attachmentId:string}
     */
    public function signedReceipt(string $event, array $input, Access $access, string $now): array
    {
        $kind = $this->store->table('event')->where('id', $event)->value('kind');
        ApiError::require($kind === 'receipt' && ! $this->store->table('event')->where('original_id', $event)
            ->whereIn('kind', ['reverse', 'correction'])->exists(), 'DEPENDENCY');
        ApiError::require(array_all($access->eventScope($event), fn ($place) => $access->mode('attach', $place) === 'direct'), 'FORBIDDEN');
        $this->store->guard('upload', $input['uploadId']);
        $upload = $this->store->table('staged_upload')->where('id', $input['uploadId'])->first();
        ApiError::require($upload !== null, 'FILE_REQUIRED', '/uploadId');
        ApiError::require($upload->actor_id === $access->actor, 'NOT_FOUND');
        $this->store->guard('blob', $upload->digest);
        ApiError::require(! $this->store->table('attachment')->where([
            'event_id' => $event, 'digest' => $upload->digest, 'detached' => false,
        ])->exists(), 'IDENTITY_CONFLICT', '/uploadId');
        $type = $this->store->table('blob')->where('digest', $upload->digest)->value('media_type');
        ApiError::require(Wire::instant($upload->expires_at) > $now && in_array($type, self::NATIVE_IMAGE_TYPES, true)
            && self::read($upload->digest) !== null, 'FILE_REQUIRED', '/uploadId');

        $id = (string) Str::uuid();
        $this->store->table('attachment')->insert([
            'id' => $id, 'digest' => $upload->digest, 'event_id' => $event,
            'role' => 'evidence', 'filename' => $input['filename'], 'required' => true,
        ]);
        $this->store->table('signed_receipt_evidence')->insert([
            'attachment_id' => $id, 'upload_id' => $upload->id, 'actor_id' => $access->actor, 'attached_at' => $now,
        ]);
        $this->store->audit($access->actor, $now, 'attachment', $id, 'signed_receipt',
            ['digest' => $upload->digest, 'uploadId' => $upload->id], $event);
        $this->store->enqueue('thumbnail', $upload->digest.':'.self::PROFILE, $access->actor, $now,
            ['originalDigest' => $upload->digest, 'profile' => self::PROFILE], event: $event);

        return ['attachmentId' => $id];
    }

    public function delivery(string $id, bool $thumbnail, Access $access): Response
    {
        $attachment = $this->store->table('attachment')->where('id', $id)->where('detached', false)->first();
        ApiError::require($attachment !== null, 'NOT_FOUND');
        $this->authorize($attachment, $access);
        $digest = $attachment->digest;
        $blob = $this->store->table('blob')->where('digest', $digest)->first();
        $pdf = $blob?->media_type === 'application/pdf';
        if ($thumbnail) {
            ApiError::require($attachment->report_id === null && $attachment->role !== 'manual' && ! $pdf, 'NOT_FOUND');
            $derivative = $this->store->table('derivative')->where('original_digest', $digest)->where('profile', self::PROFILE)->value('digest');
            if ($derivative === null) {
                $state = $this->store->table('outbox')->where('topic', 'thumbnail')
                    ->where('effect_key', $digest.':'.self::PROFILE)->value('state');
                throw new ApiError($state === 'failed' ? 'NOT_FOUND' : 'FILE_PENDING');
            }
            $digest = $derivative;
            $blob = $this->store->table('blob')->where('digest', $digest)->first();
        }
        $bytes = self::read($digest);
        ApiError::require($blob !== null && $bytes !== null, 'FILE_REQUIRED');

        return new Response($bytes, 200, [
            'Cache-Control' => 'private, no-store', 'Content-Type' => $blob->media_type,
            'Content-Length' => (string) strlen($bytes), 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => match (true) {
                $blob->media_type === 'application/pdf' || $attachment->role === 'manual' => 'attachment; filename="manual.pdf"; filename*=UTF-8\'\''.rawurlencode($attachment->filename),
                $attachment->report_id !== null => 'attachment; filename="holdings.csv"',
                default => 'inline',
            },
        ]);
    }

    public function authorize(\stdClass $attachment, Access $access): void
    {
        if ($attachment->report_id !== null) {
            (new Reports($this->store, $access))->visible($attachment->report_id);
        } elseif ($attachment->event_id !== null) {
            if ($this->store->table('signed_receipt_evidence')->where('attachment_id', $attachment->id)->exists()) {
                (new WriteScope($this->store, $access))->wholeEvent((string) $attachment->event_id);
            } else {
                $access->visibleEvent((string) $attachment->event_id);
            }
        } else {
            $access->visibleCatalogReference($attachment->item_id);
        }
        if ($attachment->place_id !== null) {
            $access->visiblePlace($attachment->place_id);
        }
    }
}
