<?php

namespace Tests\Feature\M4Blackbox;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;

require_once __DIR__.'/Support.php';

function fixtureImage(int $width): string
{
    $image = imagecreatetruecolor($width, 320);
    $color = imagecolorallocate($image, 35, 90, 115);
    imagefill($image, 0, 0, $color);
    ob_start();
    imagepng($image);

    return ob_get_clean();
}

function stage(string $bytes, string $time = NOW): string
{
    $type = ['Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $bytes)];
    $stage = send('POST', '/uploads', $bytes, ADMIN, $type + clock($time));
    $data = ok($stage);
    expect($data['digest'])->toBe(hash('sha256', $bytes));

    return $data['uploadId'];
}

/** @return array<string, mixed> */
function gallery(int $place, string $upload, int $version = 1, string $time = NOW): array
{
    return post('/items/'.uid(ITEM).'/media', ['placeId' => uid($place), 'expectedVersion' => $version,
        'uploadId' => $upload, 'role' => 'gallery', 'filename' => 'synthetic.png'], $time);
}

/** @return array<string, mixed> */
function mediaScope(int $place, string $time = NOW): array
{
    $media = get('/items/'.uid(ITEM).'/media', ['placeId' => uid($place)], time: $time);
    $scopes = array_column($media['scopes'], null, 'placeId');

    return $scopes[uid($place)];
}

/** @return array<string, mixed> */
function detach(string $id, int $version, string $time = NOW): array
{
    return ok(request('DELETE', '/items/'.uid(ITEM).'/media/'.$id,
        ['expectedVersion' => $version], headers: clock($time)), 200);
}

function derivePreview(string $attachment, string $time = NOW): void
{
    $read = static function () use ($attachment, $time): array {
        [$status] = sendRaw('GET', '/api/v1/attachments/'.$attachment.'/preview', actor: ADMIN, headers: clock($time));

        return ['status' => $status];
    };
    workUntil($read, fn (array $preview) => $preview['status'] !== 409, $time);
}

/** @return array{int, string} */
function storedOriginal(string $digest): array
{
    $process = proc_open([PHP_BINARY, 'artisan', 'kufang:test-media', 'read', $digest],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new \RuntimeException('Could not start the disposable media control.');
    }
    $bytes = stream_get_contents($pipes[1]);
    $diagnostic = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        expect(trim($diagnostic))->toBe('NOT_FOUND');
    }

    return [$status, $bytes];
}

// M4 §E and D-069 M4-01. Verify by attachment routes, including after restoring the same digest.
test('shared media survives the first detach and is regenerated after the last reference is swept', function (): void {
    $fixture = seed();
    $fixture->clearRecoveryCatalog();
    $fixture->grant(ADMIN, ['attach']);
    $image = fixtureImage(640);
    $digest = hash('sha256', $image);
    $upload = stage($image);
    $left = gallery(A, $upload);
    $leftId = $left['attachmentId'];
    $leftPath = '/attachments/'.$leftId;
    error(request('GET', $leftPath.'/preview', actor: EAST), 404, 'NOT_FOUND');
    error(request('GET', $leftPath.'/preview'), 409, 'FILE_PENDING');
    derivePreview($leftId);
    $preview = privateBytes($leftPath.'/preview');
    expect(getimagesizefromstring($preview))->toMatchArray([0 => 640, 1 => 320]);

    $right = gallery(B, stage($image));
    $rightId = $right['attachmentId'];
    $rightPath = '/attachments/'.$rightId;
    expect($rightId)->not->toBe($leftId);
    expect(privateBytes($rightPath.'/preview'))->toBe($preview);
    expect(privateBytes($rightPath.'/original'))->toBe($image);
    error(request('GET', $rightPath.'/original', actor: WEST), 404, 'NOT_FOUND');

    $detached = detach($leftId, $left['version']);
    expect($detached)->toMatchArray(['id' => $leftId, 'detached' => true]);
    error(request('GET', $leftPath.'/original'), 404, 'NOT_FOUND');
    error(request('GET', $leftPath.'/retained/original'), 404, 'NOT_FOUND');

    // Advance beyond the approved horizon while the second association still pins the bytes.
    $afterStage = '2026-10-17T16:00:00.000000Z';
    $afterFirstHorizon = '2026-11-22T16:00:00.000000Z';
    $afterLastHorizon = '2026-12-28T16:00:00.000000Z';
    $horizon = '3024000';
    fixtureControl('sweep', $afterStage, $horizon);
    fixtureControl('sweep', $afterFirstHorizon, $horizon);
    expect(privateBytes($rightPath.'/original', time: $afterFirstHorizon))->toBe($image);
    expect(privateBytes($rightPath.'/preview', time: $afterFirstHorizon))->toBe($preview);
    expect(storedOriginal($digest))->toBe([0, $image]);

    detach($rightId, $right['version'], $afterFirstHorizon);
    fixtureControl('sweep', $afterFirstHorizon, $horizon);
    expect(storedOriginal($digest))->toBe([0, $image]);
    fixtureControl('sweep', $afterLastHorizon, $horizon);
    expect(storedOriginal($digest))->toBe([0, $image]);

    $fixture->publishRecoveryCatalog();
    try {
        fixtureControl('sweep', $afterLastHorizon, $horizon);
        error(request('GET', $rightPath.'/preview', headers: clock($afterLastHorizon)), 404, 'NOT_FOUND');
        expect(storedOriginal($digest))->toBe([1, '']);
    } finally {
        $fixture->clearRecoveryCatalog();
    }

    $fresh = gallery(A, stage($image, $afterLastHorizon), $detached['version'], $afterLastHorizon);
    $freshId = $fresh['attachmentId'];
    $freshPath = '/attachments/'.$freshId;
    expect(in_array($freshId, [$leftId, $rightId], true))->toBeFalse();
    expect(privateBytes($freshPath.'/original', time: $afterLastHorizon))->toBe($image);
    error(request('GET', $freshPath.'/preview', headers: clock($afterLastHorizon)), 409, 'FILE_PENDING');
    derivePreview($freshId, $afterLastHorizon);
    expect(getimagesizefromstring(privateBytes($freshPath.'/preview', time: $afterLastHorizon)))
        ->toMatchArray([0 => 640, 1 => 320]);
    error(request('GET', $leftPath.'/original', headers: clock($afterLastHorizon)), 404, 'NOT_FOUND');
})->group(GROUP);

test('a protected cover stays in scoped retained history after it is cleared', function (): void {
    $fixture = seed();
    $fixture->grant(ADMIN, ['attach']);
    $image = fixtureImage(641);
    $gallery = gallery(A, stage($image));
    $layoutPath = '/items/'.uid(ITEM).'/media/layout';
    $body = ['placeId' => uid(A), 'expectedVersion' => $gallery['version'],
        'coverAttachmentId' => $gallery['attachmentId'], 'galleryAttachmentIds' => [$gallery['attachmentId']]];
    $selected = ok(request('PUT', $layoutPath, $body, headers: clock()), 200);
    $coverId = $selected['cover']['id'];
    expect(privateBytes('/attachments/'.$coverId.'/original'))->toBe($image);
    error(request('DELETE', '/items/'.uid(ITEM).'/media/'.$coverId,
        ['expectedVersion' => $selected['version']], headers: clock()), 409, 'REFERENCE_IN_USE');
    $cleared = ok(request('PUT', $layoutPath, array_replace($body, [
        'expectedVersion' => $selected['version'], 'coverAttachmentId' => null,
    ]), headers: clock()), 200);
    expect($cleared['cover'])->toBeNull();
    expect(array_column(mediaScope(A)['retained'], 'id'))->toContain($coverId);

    $retained = '/attachments/'.$coverId.'/retained/original';
    expect(privateBytes($retained))->toBe($image);
    error(request('GET', $retained, actor: EAST), 404, 'NOT_FOUND');
})->group(GROUP);
