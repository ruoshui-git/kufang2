<?php

namespace Tests\Feature\M8;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;

use App\Domain\Media\Media;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\path;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\privateBytes;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

uses(ProjectionTestCase::class);

function addImageAssociation(Fixture $fixture, int $id, ?int $place, string $role, string $digest, string $type = 'image/jpeg', ?int $position = null, bool $detached = false, int $item = ITEM): void
{
    $fixture->sql('INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES (?,100,?,?) ON CONFLICT DO NOTHING',
        [$digest, $type, Fixture::NOW]);
    $fixture->sql('INSERT INTO attachment (id,item_id,place_id,digest,role,filename,required,detached) VALUES (?,?,?,?,?,?,false,?)',
        [uid($id), uid($item), $place === null ? null : uid($place), $digest, $role, 'synthetic', $detached ? 'true' : 'false']);
    if ($position !== null || ($detached && $role === 'cover')) {
        $fixture->sql('INSERT INTO m4_media_item_attachment (attachment_id,position,superseded) VALUES (?,?,?)',
            [uid($id), $position, $detached && $role === 'cover' ? 'true' : 'false']);
    }
}

function itemImagesPath(int $item = ITEM): string
{
    return '/operator/items/'.uid($item).'/images';
}

test('M8-05 lists active image associations in requested scope order under media authority', function (): void {
    $fixture = seed();
    $event = post('/receipts', receipt(A, qty: '3'), BASELINE)['eventId'];
    $fixture->grant(Fixture::GRANTEE, ['read', 'count'], A);
    $shared = hash('sha256', 'shared viewer bytes');
    addImageAssociation($fixture, 901, null, 'cover', $shared);
    addImageAssociation($fixture, 902, null, 'gallery', $shared, position: 1);
    addImageAssociation($fixture, 903, A, 'cover', $shared);
    addImageAssociation($fixture, 904, A, 'gallery', $shared, position: 3);
    addImageAssociation($fixture, 905, A, 'gallery', hash('sha256', 'webp'), 'image/webp', 1);
    addImageAssociation($fixture, 906, A, 'gallery', hash('sha256', 'png'), 'image/png', 1);
    addImageAssociation($fixture, 907, B, 'cover', $shared);
    addImageAssociation($fixture, 908, Fixture::SHELF, 'gallery', $shared, position: 1);
    addImageAssociation($fixture, 909, null, 'cover', $shared, detached: true);
    addImageAssociation($fixture, 910, A, 'gallery', $shared, position: 2, detached: true);
    addImageAssociation($fixture, 911, null, 'manual', hash('sha256', 'manual'), 'application/pdf');
    addImageAssociation($fixture, 912, null, 'document', hash('sha256', 'text'), 'text/plain');
    addImageAssociation($fixture, 913, null, 'cover', $shared, item: Fixture::LOT);
    $fixture->sql("INSERT INTO attachment (id,event_id,digest,role,filename,required) VALUES (?,?,?,'evidence','synthetic',false)",
        [uid(914), $event, $shared]);

    $listed = get(itemImagesPath(), ['placeId' => uid(A)], Fixture::GRANTEE);
    expect($listed['itemId'])->toBe(uid(ITEM))
        ->and(array_column($listed['images'], 'attachmentId'))->toBe(array_map(uid(...), [903, 905, 906, 904, 901, 902, 908]))
        ->and($listed['images'][0])->toBe([
            'attachmentId' => uid(903), 'placeId' => uid(A), 'role' => 'cover',
            'previewUrl' => '/api/v1/attachments/'.uid(903).'/preview', 'thumbnailUrl' => '/api/v1/attachments/'.uid(903).'/thumbnail',
        ])
        ->and(json_encode($listed, JSON_THROW_ON_ERROR))->not->toContain($shared, uid(B), uid(907), uid(909), uid(910), uid(911), uid(912), uid(913), uid(914));
    expect(array_column(get(itemImagesPath())['images'], 'attachmentId'))->toBe(array_map(uid(...), [901, 902, 903, 905, 906, 904, 908, 907]));
    expect(array_column(get(itemImagesPath(), ['placeId' => uid(B)])['images'], 'attachmentId'))
        ->toBe(array_map(uid(...), [907, 901, 902, 903, 905, 906, 904, 908]));
    expect(get(itemImagesPath(Fixture::SERIAL)))->toBe(['itemId' => uid(Fixture::SERIAL), 'images' => []]);
    $count = ['mode' => 'count', 'placeIds' => uid(A), 'itemId' => uid(ITEM)];
    $countRows = get('/operator/picker', $count, Fixture::GRANTEE)['rows'];
    expect($countRows)->toHaveCount(1)
        ->and($countRows[0]['remaining'])->toBe('3')
        ->and($countRows[0]['thumbnail'])->toBe([
            'state' => 'pending', 'url' => null, 'itemId' => uid(ITEM), 'attachmentId' => uid(903), 'placeId' => uid(A),
        ]);
    error(request('GET', path('/operator/picker', array_replace($count, ['placeIds' => uid(B)])), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', itemImagesPath().'?placeId='.uid(B), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', itemImagesPath().'?placeId='.uid(9999)), 404, 'NOT_FOUND');
    error(request('GET', itemImagesPath().'?placeId=bad'), 422, 'INVALID_FIELD', '/placeId');
    error(request('GET', itemImagesPath().'?placeId='.uid(A).'&placeId='.uid(A)), 422, 'INVALID_FIELD', '/placeId');
    error(request('GET', itemImagesPath(Fixture::LOT), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', '/attachments/'.uid(907).'/preview', actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    error(request('GET', '/attachments/'.uid(913).'/preview', actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
});

test('M8-05 byte requests recheck current association, derivative state and grants after listing', function (): void {
    $fixture = seed();
    post('/receipts', receipt(A, qty: '3'));
    $fixture->grant(Fixture::GRANTEE, ['read'], A);
    $original = hash('sha256', 'viewer original');
    addImageAssociation($fixture, 921, A, 'cover', $original);
    addImageAssociation($fixture, 922, A, 'gallery', $original, position: 1);
    $listed = get(itemImagesPath(), ['placeId' => uid(A)], Fixture::GRANTEE);
    expect(array_column($listed['images'], 'attachmentId'))->toBe([uid(921), uid(922)]);
    $preview = '/attachments/'.uid(921).'/preview';
    $thumbnail = '/attachments/'.uid(921).'/thumbnail';
    error(request('GET', $preview, actor: Fixture::GRANTEE), 409, 'FILE_PENDING');

    $image = imagecreatetruecolor(18, 12);
    ob_start();
    imagejpeg($image, quality: 84);
    $bytes = (string) ob_get_clean();
    $digest = hash('sha256', $bytes);
    Media::durable($bytes, $digest);
    try {
        $fixture->sql("INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES (?,?,'image/jpeg',?)",
            [$digest, strlen($bytes), Fixture::NOW]);
        $fixture->sql('INSERT INTO derivative (original_digest,profile,digest) VALUES (?,?,?),(?,?,?)',
            [$original, Media::PREVIEW, $digest, $original, Media::PROFILE, $digest]);
        expect(privateBytes($preview, Fixture::GRANTEE))->toBe($bytes);
        expect(privateBytes($thumbnail, Fixture::GRANTEE))->toBe($bytes);
        Media::reclaim($digest);
        error(request('GET', $preview, actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
        error(request('GET', $thumbnail, actor: Fixture::GRANTEE), 409, 'FILE_REQUIRED');
        Media::durable($bytes, $digest);

        $fixture->sql('UPDATE attachment SET detached = true WHERE id = ?', [uid(921)]);
        error(request('GET', $preview, actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
        expect(array_column(get(itemImagesPath(), actor: Fixture::GRANTEE)['images'], 'attachmentId'))->toBe([uid(922)]);
        expect(privateBytes('/attachments/'.uid(922).'/preview', Fixture::GRANTEE))->toBe($bytes);
        grants(Fixture::GRANTEE, []);
        error(request('GET', '/attachments/'.uid(922).'/preview', actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
        error(request('GET', itemImagesPath(), actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
    } finally {
        if (Media::read($digest) !== null) {
            Media::reclaim($digest);
        }
    }
});
