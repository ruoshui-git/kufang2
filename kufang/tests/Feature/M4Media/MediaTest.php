<?php

namespace Tests\Feature\M4Media;

use App\Domain\Media\Media;
use App\Domain\Media\MediaWork;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Backend\Fixture as IntakeFixture;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M2Blackbox\reverse;

require_once __DIR__.'/../M2Blackbox/Requests.php';

const ORPHAN = '2026-10-17T16:00:00.000000Z';
const SWEEP = '2026-11-21T16:01:01.000000Z';
const HORIZON = 3024000;

function mediaFixture(): Fixture
{
    $fixture = new Fixture;
    $fixture->reset();
    $fixture->grant(Fixture::ADMIN, ['attach']);
    $fixture->sql('UPDATE m4_media_scan SET after_digest = NULL, horizon_seconds = NULL');
    $fixture->clearRecoveryCatalog();

    return $fixture;
}

function imageAsset(int $color, string $type = 'image/png', int $width = 15, int $height = 8): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, $color);
    ob_start();
    try {
        $type === 'image/png' ? imagepng($image) : imagejpeg($image);

        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

/** @param array<string,string> $headers
 * @return array{int,array<string,mixed>,list<string>}
 */
function upload(string $bytes, string $type = 'image/png', array $headers = [], int $actor = Fixture::ADMIN, ?string $route = null): array
{
    return \send('POST', $route ?? (str_starts_with($type, 'image/') ? '/uploads' : '/media/uploads'), $bytes, $actor, $headers + [
        'Content-Type' => $type, 'X-Content-Sha256' => hash('sha256', $bytes),
    ]);
}

/** @param array<string,mixed> $extra
 * @return array<string,mixed>
 */
function addItem(string $upload, int $version, ?int $place = null, array $extra = []): array
{
    return $extra + ['placeId' => $place === null ? null : \uid($place), 'expectedVersion' => $version,
        'uploadId' => $upload, 'filename' => '合成图片.png', 'role' => 'gallery'];
}

function eventPath(string $id): string
{
    return '/events/'.$id.'/media';
}

/** @return list<string> */
function jobs(Fixture $fixture, string $topic, ?string $profile = null): array
{
    $rows = $fixture->sql("SELECT id::text FROM outbox WHERE topic = ? AND state = 'ready' AND (?::text IS NULL OR payload->>'profile' = ?) ORDER BY id",
        [$topic, $profile, $profile]);

    return array_column($rows, 'id');
}

/** @param array<string,string> $extra */
function mediaWorker(string $job, string $now = Fixture::NOW, array $extra = []): Process
{
    return new Process(\workerCommand($job), env: \workerEnvironment($extra + ['P3B_WORKER_CLOCK' => $now]));
}

function runWork(Fixture $fixture, string $topic, string $now, ?string $profile = null): void
{
    foreach (jobs($fixture, $topic, $profile) as $job) {
        $process = mediaWorker($job, $now, ['KUFANG_MEDIA_RETENTION_SECONDS' => (string) HORIZON]);
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
    }
}

function schedule(Fixture $fixture, string $now, ?int $horizon): int
{
    // Restart a bounded cursor cycle for these small, isolated fixture datasets.
    $fixture->sql('UPDATE m4_media_scan SET after_digest = NULL');
    $source = <<<'CODE'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $worker = new App\Domain\Jobs\Worker();
        echo $worker->transaction(fn () => App\Domain\Media\MediaWork::scheduleCleanup(
            $worker->store(), $argv[1], $argv[2] === '' ? null : (int) $argv[2]
        ));
        CODE;
    $process = new Process([PHP_BINARY, '-r', $source, $now, $horizon === null ? '' : (string) $horizon], env: \workerEnvironment());
    $process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());

    return (int) $process->getOutput();
}

test('item gallery has scoped ordered associations, protected cover history and guarded replay', function (): void {
    $fixture = mediaFixture();
    $path = '/items/'.\uid(Fixture::PLAIN).'/media';
    $upload = ok(upload(imageAsset(0x010203)))['uploadId'];
    $firstInput = addItem($upload, 1);
    $key = ['Idempotency-Key' => \uid(4701)];
    $first = ok(request('POST', $path, $firstInput, headers: $key));
    expect($first['version'])->toBe(2);
    error(request('POST', $path, $firstInput), 409, 'STALE_VERSION');
    error(request('POST', $path, addItem($upload, 2)), 409, 'IDENTITY_CONFLICT', '/uploadId');
    $secondUpload = ok(upload(imageAsset(0x040506)))['uploadId'];
    $second = ok(request('POST', $path, addItem($secondUpload, 2, extra: ['filename' => '第二张.png'])));
    $local = ok(request('POST', $path, addItem($upload, 1, Fixture::ROOM)));
    $layout = ['placeId' => null, 'expectedVersion' => 3, 'coverAttachmentId' => $first['attachmentId'],
        'galleryAttachmentIds' => [$second['attachmentId'], $first['attachmentId']]];
    error(request('PUT', $path.'/layout', array_replace($layout, ['galleryAttachmentIds' => [$first['attachmentId']]])),
        422, 'INVALID_FIELD', '/galleryAttachmentIds');
    error(request('PUT', $path.'/layout', array_replace($layout, ['coverAttachmentId' => $local['attachmentId']])),
        409, 'DEPENDENCY');
    $scope = ok(request('PUT', $path.'/layout', $layout), 200);
    expect($scope['version'])->toBe(4)->and(array_column($scope['gallery'], 'id'))->toBe($layout['galleryAttachmentIds']);
    $cover = $scope['cover']['id'];
    expect($cover)->not->toBe($first['attachmentId']);
    $selected = ok(request('GET', $path.'?placeId='.\uid(Fixture::ROOM)), 200);
    expect($selected['scopes'][0]['cover']['id'])->toBe($cover)
        ->and($selected['scopes'][0]['gallery'][0]['id'])->toBe($local['attachmentId']);
    error(request('GET', $path.'?placeId='.\uid(Fixture::ROOM), actor: Fixture::EAST), 404, 'NOT_FOUND');
    expect(array_column(ok(request('GET', $path, actor: Fixture::EAST), 200)['scopes'], 'placeId'))->toBe([null]);
    error(request('DELETE', $path.'/'.$cover, ['expectedVersion' => 4]), 409, 'REFERENCE_IN_USE');
    $cleared = ok(request('PUT', $path.'/layout', array_replace($layout, ['expectedVersion' => 4, 'coverAttachmentId' => null])), 200);
    expect($cleared['cover'])->toBeNull()->and($cleared['retained'][0]['id'])->toBe($cover);
    error(request('GET', '/attachments/'.$cover.'/original'), 404, 'NOT_FOUND');
    [$status, $original, $headers] = \sendRaw('GET', '/api/v1/attachments/'.$cover.'/retained/original', actor: Fixture::ADMIN);
    expect($status)->toBe(200)->and($original)->toBe(imageAsset(0x010203))
        ->and(strtolower(implode("\n", $headers)))->toContain('private')->toContain('no-store')->toContain('nosniff')->toContain('attachment;');
    $fixture->sql('UPDATE staged_upload SET expires_at = ? WHERE id = ?', [Fixture::NOW, $upload]);
    $replay = request('POST', $path, $firstInput, headers: $key);
    expect(ok($replay))->toEqual($first)->and(array_map('strtolower', $replay[2]))->toContain('idempotency-replayed: true');
    error(request('POST', $path, addItem($upload, 5, extra: ['filename' => '新文件.png'])), 409, 'FILE_REQUIRED', '/uploadId');
    error(request('PUT', $path.'/layout', array_replace($layout, ['coverAttachmentId' => $local['attachmentId']]), Fixture::EAST), 404, 'NOT_FOUND');
    expect($fixture->sql('SELECT count(*) AS total FROM stock_delta')[0]['total'])->toBe(0);
});

test('interactive PDF and text validate type, size and digest before private optional delivery', function (): void {
    $fixture = mediaFixture();
    $pdf = "%PDF-1.7\n%synthetic fixture\n%%EOF\n";
    $literal = '<script>合成字面文本</script>';
    error(upload($pdf, 'application/pdf', ['X-Content-Sha256' => str_repeat('0', 64)]), 422, 'INVALID_FIELD', '/digest');
    error(upload("%PDF-1.7\n%%EOF<script>", 'application/pdf'), 415, 'UNSUPPORTED_MEDIA');
    error(upload("bytes\0text", 'text/plain'), 415, 'UNSUPPORTED_MEDIA');
    error(upload("\xff", 'text/plain'), 415, 'UNSUPPORTED_MEDIA');
    error(upload(str_repeat('A', 1_048_577), 'text/plain'), 413, 'LIMIT');
    error(upload(imageAsset(0x102030), 'image/png', route: '/media/uploads'), 415, 'UNSUPPORTED_MEDIA');
    error(upload('synthetic', 'application/zip'), 415, 'UNSUPPORTED_MEDIA');
    error(upload($pdf, 'application/pdf', route: '/uploads'), 415, 'UNSUPPORTED_MEDIA');
    $item = '/items/'.\uid(Fixture::PLAIN).'/media';
    $stage = ok(upload($pdf, 'application/pdf'))['uploadId'];
    error(request('POST', $item, addItem($stage, 1, extra: ['filename' => '../a.pdf', 'role' => 'manual'])),
        422, 'INVALID_FIELD', '/filename');
    error(request('POST', $item, addItem($stage, 1)), 409, 'FILE_REQUIRED', '/uploadId');
    $manual = ok(request('POST', $item, addItem($stage, 1, extra: ['filename' => '合成.pdf', 'role' => 'manual'])));
    $text = ok(upload($literal, 'text/plain; charset=UTF-8'))['uploadId'];
    $document = ok(request('POST', $item, addItem($text, 2, extra: ['filename' => '合成.txt', 'role' => 'document'])));
    $scope = ok(request('GET', $item), 200)['scopes'][0];
    expect(array_column($scope['files'], 'id'))->toEqualCanonicalizing([$manual['attachmentId'], $document['attachmentId']])
        ->and($fixture->sql('SELECT count(*) AS total FROM derivative')[0]['total'])->toBe(0);
    foreach ([[$manual, $pdf, 'application/pdf'], [$document, $literal, 'text/plain']] as [$attachment, $bytes, $type]) {
        foreach (['original', 'preview'] as $profile) {
            [$status, $raw, $headers] = \sendRaw('GET', '/api/v1/attachments/'.$attachment['attachmentId'].'/'.$profile, actor: Fixture::ADMIN);
            expect($status)->toBe(200)->and($raw)->toBe($bytes)
                ->and(strtolower(implode("\n", $headers)))->toContain('content-type: '.$type)->toContain('attachment;');
        }
    }
});

test('event supplemental evidence needs whole current scope and compensation and protected evidence stay read only', function (): void {
    $fixture = mediaFixture();
    $initial = ok(upload(imageAsset(0x111111)))['uploadId'];
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM) + ['evidence' => [[
        'uploadId' => $initial, 'filename' => '合成入账.png', 'required' => false,
    ]]]));
    $path = eventPath($event['eventId']);
    $protected = $event['attachmentIds'][0];
    $signed = ok(request('POST', '/events/'.$event['eventId'].'/signed-evidence', [
        'uploadId' => ok(upload(imageAsset(0x222222)))['uploadId'], 'filename' => '合成签署.png',
    ]))['attachmentId'];
    $fixture->grant(Fixture::WEST, ['attach'], Fixture::ROOM);
    $foreign = ok(upload('operator-owned synthetic stage', 'text/plain', actor: Fixture::WEST))['uploadId'];
    error(request('POST', $path, ['uploadId' => $foreign, 'filename' => '合成.txt']), 404, 'NOT_FOUND');
    error(request('DELETE', $path.'/'.$protected, [], Fixture::WEST), 403, 'FORBIDDEN');
    foreach ([$protected, $signed] as $id) {
        error(request('DELETE', $path.'/'.$id, []), 409, 'REFERENCE_IN_USE');
        expect(\sendRaw('GET', '/api/v1/attachments/'.$id.'/original', actor: Fixture::ADMIN)[0])->toBe(200);
    }
    $input = ['uploadId' => ok(upload('synthetic supplemental', 'text/plain'))['uploadId'], 'filename' => '补充.txt'];
    $id = ok(request('POST', $path, $input))['attachmentId'];
    error(request('POST', $path, $input), 409, 'IDENTITY_CONFLICT', '/uploadId');
    error(request('GET', '/attachments/'.$id.'/preview', actor: Fixture::EAST), 404, 'NOT_FOUND');
    error(request('GET', $path, actor: Fixture::EAST), 404, 'NOT_FOUND');
    error(request('DELETE', $path.'/'.$id, [], Fixture::WEST), 403, 'FORBIDDEN');
    $key = ['Idempotency-Key' => \uid(4801)];
    $removed = ok(request('DELETE', $path.'/'.$id, [], headers: $key), 200);
    expect($removed)->toEqual(['detached' => true, 'id' => $id]);
    expect(ok(request('DELETE', $path.'/'.$id, [], headers: $key), 200))->toEqual($removed);
    error(request('DELETE', $path.'/'.$id, []), 404, 'NOT_FOUND');
    error(request('GET', '/attachments/'.$id.'/retained/original'), 404, 'NOT_FOUND');
    expect($fixture->sql("SELECT count(*) AS total FROM audit WHERE action = 'media_detach' AND object_key = ?", [$id])[0]['total'])->toBe(1);
    $replacement = ok(request('POST', $path, $input))['attachmentId'];
    expect($replacement)->not->toBe($id);
    expect($fixture->sql('SELECT count(*) AS total FROM stock_delta')[0]['total'])->toBe(1);
    reverse($event['eventId']);
    expect(ok(request('GET', $path), 200)['canEdit'])->toBeFalse();
    error(request('POST', $path, $input), 409, 'DEPENDENCY');
    error(request('DELETE', $path.'/'.$replacement, []), 409, 'DEPENDENCY');
    error(request('DELETE', $path.'/'.$replacement, [], Fixture::WEST), 403, 'FORBIDDEN');
});

test('direct M4 byte paths require more than shallow event scope when serial custody leaves the reader', function (): void {
    $fixture = mediaFixture();
    $unit = 4977;
    ok(request('POST', '/units/tracked', [
        'id' => \uid($unit), 'itemId' => \uid(Fixture::SERIAL), 'assetTag' => 'M4-MEDIA-SYNTHETIC', 'manufacturerSerial' => null,
    ]));
    $trace = [allocation('1', unit: $unit)];
    $event = ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::SERIAL, allocations: $trace)))['eventId'];
    $bytes = imageAsset(0x939271);
    $upload = ok(upload($bytes))['uploadId'];
    $attachment = ok(request('POST', eventPath($event), ['uploadId' => $upload, 'filename' => '合成凭证.png']))['attachmentId'];
    $path = '/attachments/'.$attachment;
    expect(\sendRaw('GET', '/api/v1'.$path.'/original', actor: Fixture::WEST)[1])->toBe($bytes);
    runWork($fixture, MediaWork::DERIVATIVE, Fixture::NOW);
    expect(\sendRaw('GET', '/api/v1'.$path.'/preview', actor: Fixture::WEST)[0])->toBe(200);
    ok(request('POST', '/transfers', ['lines' => [line(Fixture::SERIAL, '1', $trace) + [
        'from' => \uid(Fixture::ROOM), 'to' => \uid(Fixture::OTHER_ROOM), 'condition' => 'fit',
    ]]]));
    expect(ok(request('GET', '/events/'.$event, actor: Fixture::WEST), 200)['eventId'])->toBe($event);
    error(request('GET', eventPath($event), actor: Fixture::WEST), 404, 'NOT_FOUND');
    foreach (['original', 'thumbnail', 'preview', 'retained/original'] as $variant) {
        error(request('GET', $path.'/'.$variant, actor: Fixture::WEST), 404, 'NOT_FOUND');
    }
    expect(\sendRaw('GET', '/api/v1'.$path.'/original', actor: Fixture::ADMIN)[1])->toBe($bytes);
});

test('shared image jobs publish fenced derivative profiles and preserve oriented original bytes', function (): void {
    $fixture = mediaFixture();
    $jpeg = imageAsset(0x224466, 'image/jpeg', 2400, 800);
    // One TIFF SHORT value, orientation 6 (90 degrees clockwise).
    $exif = "Exif\0\0MM".pack('nNnnnNnnN', 42, 8, 1, 274, 3, 1, 6, 0, 0);
    $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', 2 + strlen($exif)).$exif.substr($jpeg, 2);
    $stage = ok(upload($jpeg, 'image/jpeg'))['uploadId'];
    $item = '/items/'.\uid(Fixture::PLAIN).'/media';
    $visible = ok(request('POST', $item, addItem($stage, 1, Fixture::ROOM)))['attachmentId'];
    $hidden = ok(request('POST', $item, addItem($stage, 1, Fixture::OTHER_ROOM)))['attachmentId'];
    error(request('GET', '/attachments/'.$visible.'/preview', actor: Fixture::WEST), 409, 'FILE_PENDING');
    error(request('GET', '/attachments/'.$hidden.'/preview', actor: Fixture::WEST), 404, 'NOT_FOUND');
    expect(jobs($fixture, MediaWork::DERIVATIVE, Media::PREVIEW))->toHaveCount(1);
    runWork($fixture, MediaWork::DERIVATIVE, Fixture::NOW);
    foreach (['preview' => [683, 2048], 'thumbnail' => [256, 85]] as $profile => $dimensions) {
        [$status, $bytes] = \sendRaw('GET', '/api/v1/attachments/'.$visible.'/'.$profile, actor: Fixture::WEST);
        expect($status)->toBe(200);
        $dimensionsInfo = getimagesizefromstring($bytes);
        expect($dimensionsInfo === false ? null : [$dimensionsInfo[0], $dimensionsInfo[1]])->toBe($dimensions);
        expect(\sendRaw('GET', '/api/v1/attachments/'.$hidden.'/'.$profile, actor: Fixture::EAST)[1])->toBe($bytes);
    }
    expect(\sendRaw('GET', '/api/v1/attachments/'.$visible.'/original', actor: Fixture::WEST)[1])->toBe($jpeg);
    $preview = $fixture->sql("SELECT outbox_id::text AS id FROM m4_media_derivation WHERE profile = 'preview'")[0]['id'];
    error(request('GET', '/jobs/'.$preview), 404, 'NOT_FOUND');
    $lost = imageAsset(0x97AB43);
    $stage = ok(upload($lost))['uploadId'];
    $attachment = ok(request('POST', $item, addItem($stage, 1)))['attachmentId'];
    unlink(Media::archivePath(hash('sha256', $lost)));
    foreach ([0, 1, 3, 7, 15] as $seconds) {
        runWork($fixture, MediaWork::DERIVATIVE, sprintf('2026-10-15T16:00:%02d.000000Z', $seconds), Media::PREVIEW);
    }
    error(request('GET', '/attachments/'.$attachment.'/original'), 409, 'FILE_REQUIRED');
    error(request('GET', '/attachments/'.$attachment.'/preview'), 404, 'NOT_FOUND');
});

test('cleanup preserves shared derivatives, stages and archive pins, then restores a reclaimed digest', function (): void {
    $fixture = mediaFixture();
    $fixture->publishRecoveryCatalog();
    $bytes = imageAsset(0x131623, width: 400, height: 80);
    $digest = hash('sha256', $bytes);
    $upload = ok(upload($bytes))['uploadId'];
    $item = '/items/'.\uid(Fixture::PLAIN).'/media';
    $first = ok(request('POST', $item, addItem($upload, 1)))['attachmentId'];
    $second = ok(request('POST', $item, addItem($upload, 1, Fixture::ROOM)))['attachmentId'];
    runWork($fixture, MediaWork::DERIVATIVE, Fixture::NOW);
    $generation = $fixture->sql("SELECT outbox_id AS id FROM m4_media_derivation WHERE original_digest = ? AND profile = 'preview'", [$digest])[0]['id'];
    $variants = array_column($fixture->sql('SELECT DISTINCT digest FROM derivative WHERE original_digest = ?', [$digest]), 'digest');
    expect($variants)->not->toBe([]);
    ok(request('DELETE', $item.'/'.$first, ['expectedVersion' => 2]), 200);
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(0);
    expect(\sendRaw('GET', '/api/v1/attachments/'.$second.'/preview', actor: Fixture::WEST)[0])->toBe(200);
    ok(request('DELETE', $item.'/'.$second, ['expectedVersion' => 2]), 200);
    expect(schedule($fixture, Fixture::NOW, HORIZON))->toBe(0);
    $pin = \uid(5011);
    $fixture->sql('INSERT INTO m4_media_archive_pin VALUES (?,?)', [$pin, $digest]);
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(0);
    $fixture->sql('DELETE FROM m4_media_archive_pin WHERE export_id = ?', [$pin]);
    expect(schedule($fixture, ORPHAN, null))->toBe(0)->and(Media::read($digest))->toBe($bytes);
    expect(schedule($fixture, ORPHAN, HORIZON))->toBeGreaterThanOrEqual(1);
    runWork($fixture, MediaWork::CLEANUP, ORPHAN);
    expect(Media::read($digest))->toBe($bytes);

    // The derivative's first marker is older than the restaged original's new
    // marker. An unobserved renewed pin must still delay derivative reclamation.
    ok(upload($bytes, headers: ['X-P3A-Clock' => SWEEP]));
    $newMarker = '2026-11-23T16:00:00.000000Z';
    expect(schedule($fixture, $newMarker, HORIZON))->toBeGreaterThanOrEqual(1);
    runWork($fixture, MediaWork::CLEANUP, $newMarker);
    foreach ($variants as $variant) {
        expect(Media::read($variant))->not->toBeNull();
    }
    $finalSweep = '2026-12-28T16:01:01.000000Z';
    expect(schedule($fixture, $finalSweep, HORIZON))->toBeGreaterThanOrEqual(1);
    runWork($fixture, MediaWork::CLEANUP, $finalSweep);
    expect(Media::read($digest))->toBeNull();
    foreach ($variants as $variant) {
        expect(Media::read($variant))->toBeNull();
    }
    expect($fixture->sql('SELECT detached FROM attachment WHERE digest = ? ORDER BY id', [$digest]))
        ->toBe([['detached' => true], ['detached' => true]]);
    $new = ok(upload($bytes, headers: ['X-P3A-Clock' => $finalSweep]))['uploadId'];
    $attached = ok(request('POST', $item, addItem($new, 3), headers: ['X-P3A-Clock' => $finalSweep]))['attachmentId'];
    expect($fixture->sql("SELECT outbox_id AS id FROM m4_media_derivation WHERE original_digest = ? AND profile = 'preview'", [$digest])[0]['id'])
        ->not->toBe($generation);
    runWork($fixture, MediaWork::DERIVATIVE, $finalSweep);
    expect(\sendRaw('GET', '/api/v1/attachments/'.$attached.'/original', actor: Fixture::ADMIN)[1])->toBe($bytes);
    expect(\sendRaw('GET', '/api/v1/attachments/'.$attached.'/preview', actor: Fixture::ADMIN)[0])->toBe(200);
});

test('a queued cleanup cannot unlink bytes after worker retention config is dropped', function (): void {
    $fixture = mediaFixture();
    $fixture->publishRecoveryCatalog();
    $bytes = 'synthetic prior retention setting';
    $digest = hash('sha256', $bytes);
    ok(upload($bytes, 'text/plain'));
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, ORPHAN);
    foreach (['', 'true', '120'] as $setting) {
        expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
        $job = jobs($fixture, MediaWork::CLEANUP)[0];
        mediaWorker($job, SWEEP, ['KUFANG_MEDIA_RETENTION_SECONDS' => $setting])->mustRun();
        expect($fixture->sql('SELECT horizon_seconds FROM m4_media_scan')[0]['horizon_seconds'])->toBe(HORIZON)
            ->and($fixture->sql('SELECT state FROM outbox WHERE id = ?', [$job])[0]['state'])->toBe('done')
            ->and(Media::read($digest))->toBe($bytes)
            ->and($fixture->sql('SELECT reclaimed FROM m4_media_orphan WHERE digest = ?', [$digest])[0]['reclaimed'])->toBeFalse();
    }

    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBeNull();
});

test('a newly published stage wins against a leased cleanup candidate', function (): void {
    $fixture = mediaFixture();
    $fixture->publishRecoveryCatalog();
    $bytes = 'synthetic cleanup race';
    $digest = hash('sha256', $bytes);
    ok(upload($bytes, 'text/plain'));
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, ORPHAN);
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    $job = jobs($fixture, MediaWork::CLEANUP)[0];
    $gate = 94701;
    $fixture->db->query("SELECT pg_advisory_lock(1345536257, $gate)");
    $worker = mediaWorker($job, SWEEP, ['KUFANG_MEDIA_RETENTION_SECONDS' => (string) HORIZON, 'P3B_WORKER_GATE_BEFORE_PUBLISH' => (string) $gate]);
    $worker->start();
    try {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $waiting = $fixture->sql('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE classid = 1345536257 AND objid = ? AND NOT granted) AS waiting', [$gate])[0]['waiting'];
            if ($waiting) {
                break;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);
        expect($waiting)->toBeTrue();
        ok(upload($bytes, 'text/plain', ['X-P3A-Clock' => SWEEP]));
    } finally {
        $fixture->db->query("SELECT pg_advisory_unlock(1345536257, $gate)");
        $worker->wait();
    }
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput())
        ->and(Media::read($digest))->toBe($bytes)
        ->and($fixture->sql('SELECT state FROM outbox WHERE id = ?', [$job])[0]['state'])->toBe('done');
});

test('archive capture and queued cleanup serialize original bytes by digest', function (bool $archiveFirst): void {
    $fixture = mediaFixture();
    $fixture->publishRecoveryCatalog();
    $bytes = 'synthetic archive cleanup race';
    $digest = hash('sha256', $bytes);
    $export = \uid(5012);
    ok(upload($bytes, 'text/plain'));
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, ORPHAN);
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    $job = jobs($fixture, MediaWork::CLEANUP)[0];
    $cleanup = mediaWorker($job, SWEEP, ['KUFANG_MEDIA_RETENTION_SECONDS' => (string) HORIZON]);
    $capture = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $worker = new App\Domain\Jobs\Worker();
        $attachments = [['id' => $argv[1], 'digest' => $argv[2], 'entry' => 'synthetic.txt', 'bytes' => (int) $argv[3]]];
        try {
            $worker->transaction(function () use ($worker, $attachments, $argv): void {
                $store = $worker->store();
                App\Domain\Exports\ExportDependencies::guard($store, [['activities' => [], 'attachments' => $attachments]]);
                App\Domain\Exports\ExportDependencies::originals($attachments);
                App\Domain\Exports\ExportDependencies::pin($store, $argv[1], $attachments);
            });
            echo 'pinned';
        } catch (App\Domain\Shared\ApiError $error) {
            echo $error->error;
        }
        PHP;
    $archive = new Process([PHP_BINARY, '-r', $capture, $export, $digest, (string) strlen($bytes)], env: \workerEnvironment(), timeout: 20);

    // Queue both exclusive locks behind the same holder in the chosen order.
    $fixture->db->beginTransaction();
    $fixture->sql('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['blob:'.$digest]);
    $pid = $fixture->sql('SELECT pg_backend_pid() AS pid')[0]['pid'];
    $processes = $archiveFirst ? [$archive, $cleanup] : [$cleanup, $archive];
    try {
        foreach ($processes as $index => $process) {
            $process->start();
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $waiting = $fixture->sql(<<<'SQL'
                    SELECT count(*) AS total FROM pg_locks waiter JOIN pg_locks holder
                        USING (locktype, database, classid, objid, objsubid)
                    WHERE holder.pid = ? AND holder.granted AND NOT waiter.granted AND holder.locktype = 'advisory'
                    SQL, [$pid])[0]['total'];
                if ($waiting === $index + 1) {
                    break;
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);
            expect($waiting)->toBe($index + 1);
        }
    } finally {
        $fixture->db->commit();
        foreach ($processes as $process) {
            if ($process->isStarted()) {
                expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());
            }
        }
    }

    expect($archive->getOutput())->toBe($archiveFirst ? 'pinned' : 'FILE_REQUIRED')
        ->and(Media::read($digest))->toBe($archiveFirst ? $bytes : null)
        ->and($fixture->sql('SELECT digest FROM m4_media_archive_pin WHERE export_id = ?', [$export]))->toBe($archiveFirst ? [['digest' => $digest]] : [])
        ->and($fixture->sql('SELECT state FROM outbox WHERE id = ?', [$job])[0]['state'])->toBe('done');
})->with(['archive first' => [true], 'cleanup first' => [false]]);

test('RN-STG-04 reports a bounded native wait, does not claim the key, and retries after release', function (): void {
    $fixture = mediaFixture();
    $bytes = imageAsset(0x334455);
    $key = ['Idempotency-Key' => \uid(5201)];
    $permit = fopen(Media::ROOT.'/.decode-lock', 'c');
    if ($permit === false) {
        throw new RuntimeException('Missing decoder permit');
    }
    expect(flock($permit, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        $start = hrtime(true);
        $response = upload($bytes, headers: $key);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        error($response, 503, 'RETRYABLE');
        expect($seconds)->toBeGreaterThan(0.9)->toBeLessThan(2.5)
            ->and(strtolower(implode("\n", $response[2])))->toContain('retry-after: 1')
            ->toMatch('/x-request-id: [0-9a-f-]{36}/')
            ->and($fixture->sql('SELECT count(*) AS total FROM staged_upload')[0]['total'])->toBe(0)
            ->and($fixture->sql('SELECT count(*) AS total FROM request_receipt')[0]['total'])->toBe(0);
    } finally {
        fclose($permit);
    }
    $stage = ok(upload($bytes, headers: $key));
    expect(ok(upload($bytes, headers: $key)))->toEqual($stage);
});

test('RN-STG-04 succeeds when the decoder permit releases before its deadline', function (): void {
    mediaFixture();
    $locker = new Process([PHP_BINARY, '-r', '
        $permit = fopen($argv[1], "c");
        flock($permit, LOCK_EX);
        echo "locked\n";
        usleep(450000);
    ', Media::ROOT.'/.decode-lock']);
    $locker->start();
    try {
        expect($locker->waitUntil(static fn (string $stream, string $output): bool => str_contains($output, 'locked')))->toBeTrue();
        $start = hrtime(true);
        expect(ok(upload(imageAsset(0x555555)))['bytes'])->toBeGreaterThan(0);
        expect((hrtime(true) - $start) / 1_000_000_000)->toBeGreaterThan(0.10);
    } finally {
        $locker->wait();
    }
});

test('RN-STG-04 applies the same correlated timeout to intake without claiming its key', function (): void {
    $fixture = new IntakeFixture;
    $bytes = imageAsset(0x554433);
    $headers = ['Content-Type' => 'image/png', 'X-Content-Sha256' => hash('sha256', $bytes)];
    $permit = fopen(Media::ROOT.'/.decode-lock', 'c');
    if ($permit === false) {
        throw new RuntimeException('Missing decoder permit');
    }
    expect(flock($permit, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        $response = $fixture->send('/evidence', $bytes, $headers, 5202);
        error($response, 503, 'RETRYABLE');
        expect(strtolower(implode("\n", $response[2])))->toContain('retry-after: 1')->toMatch('/x-request-id: [0-9a-f-]{36}/')
            ->and($fixture->run('SELECT count(*) FROM staged_upload')->fetchColumn())->toBe(0)
            ->and($fixture->run('SELECT count(*) FROM request_receipt')->fetchColumn())->toBe(0);
    } finally {
        fclose($permit);
    }
    $staged = ok($fixture->send('/evidence', $bytes, $headers, 5202));
    expect(ok($fixture->send('/evidence', $bytes, $headers, 5202)))->toEqual($staged);
});

test('physical cleanup requires a fresh complete recovery catalog without historical roots or holds', function (): void {
    $fixture = mediaFixture();
    $bytes = 'synthetic recovery catalog pin';
    $digest = hash('sha256', $bytes);
    ok(upload($bytes, 'text/plain'));
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, ORPHAN);
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBe($bytes);

    $fixture->publishRecoveryCatalog();
    $fixture->sql('INSERT INTO m6_recovery_root_span (digest, from_cutoff) SELECT ?, cutoff_at FROM m6_recovery_point', [$digest]);
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBe($bytes);

    $fixture->sql('DELETE FROM m6_recovery_root_span');
    $fixture->sql(<<<'SQL'
        INSERT INTO m6_recovery_hold (id, kind, point_id)
        SELECT '00000000-0000-4000-8000-000000000005', 'restore', id FROM m6_recovery_point;
        SQL);
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBe($bytes);

    $fixture->sql('DELETE FROM m6_recovery_hold');
    $fixture->sql("UPDATE m6_recovery_catalog SET verified_at = TIMESTAMPTZ '2026-11-24Z'");
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBe($bytes);

    $fixture->sql('UPDATE m6_recovery_catalog SET verified_at = clock_timestamp()');
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBeNull();
});

test('RN-STG-09 keeps a blob protected by a closed recovery span', function (): void {
    $fixture = mediaFixture();
    $bytes = 'synthetic closed recovery span';
    $digest = hash('sha256', $bytes);
    ok(upload($bytes, 'text/plain'));
    expect(schedule($fixture, ORPHAN, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, ORPHAN);

    $fixture->publishRecoveryCatalog();
    $fixture->sql(<<<'SQL'
        INSERT INTO m6_recovery_point (id, cutoff_at, before_snapshot, repository_id, base_label, manifest_digest, manifest_bytes)
        SELECT ?, cutoff_at + interval '1 day', before_snapshot, repository_id, base_label, manifest_digest, manifest_bytes
        FROM m6_recovery_point;
        SQL, [\uid(7)]);
    $fixture->sql(<<<'SQL'
        INSERT INTO m6_recovery_root_span (digest, from_cutoff, until_cutoff)
        SELECT ?, oldest_at, oldest_at FROM m6_recovery_catalog;
        SQL, [$digest]);
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBe($bytes);

    $fixture->sql('DELETE FROM m6_recovery_root_span');
    expect(schedule($fixture, SWEEP, HORIZON))->toBe(1);
    runWork($fixture, MediaWork::CLEANUP, SWEEP);
    expect(Media::read($digest))->toBeNull();
});
