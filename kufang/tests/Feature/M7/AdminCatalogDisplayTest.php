<?php

namespace Tests\Feature\M7;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('admin catalog cover metadata uses current page items and unscoped attachments', function (): void {
    $fixture = seed();
    $fixture->sql("INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES (?,100,'image/jpeg',?)",
        [str_repeat('b', 64), Fixture::NOW]);
    $fixture->sql("INSERT INTO attachment (id,item_id,place_id,digest,role,filename,required) VALUES
        (?,?,null,?,'cover','synthetic.jpg',false),(?,?,?,?,'cover','synthetic-scoped.jpg',false)",
        [uid(916), uid(Fixture::PLAIN), str_repeat('b', 64), uid(917), uid(Fixture::LOT), uid(Fixture::OTHER_ROOM), str_repeat('b', 64)]);
    $headers = ['X-Inertia' => 'true'];
    [$status, $body] = \sendRaw('GET', '/admin/catalog', actor: Fixture::ADMIN, headers: $headers);
    $props = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['props'];
    expect($status)->toBe(200)
        ->and(array_keys($props['thumbnails']))->toBe(array_column($props['data']['rows'], 'id'))
        ->and($props['thumbnails'][uid(Fixture::PLAIN)])->toBe([
            'state' => 'pending', 'url' => null, 'itemId' => uid(Fixture::PLAIN), 'attachmentId' => uid(916), 'placeId' => null,
        ])
        ->and($props['thumbnails'][uid(Fixture::LOT)])->toBeNull()
        ->and(get('/catalog/items', ['limit' => 1])['rows'][0])->not->toHaveKey('thumbnail');

    $fixture->sql("DELETE FROM capability WHERE account_id = ? AND name = 'catalog_read'", [uid(Fixture::WEST)]);
    [$denied, $response] = \sendRaw('GET', '/admin/catalog', actor: Fixture::WEST, headers: $headers);
    expect($denied)->toBe(403)->and($response)->not->toContain('thumbnails', uid(916), uid(917));
});
