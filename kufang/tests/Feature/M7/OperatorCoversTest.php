<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\BASELINE;
use const Tests\Feature\M4Blackbox\ITEM;

use App\Domain\Access\Access;
use App\Domain\Media\Media;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\Store;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M4Reports\ProjectionTestCase;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\error;
use function Tests\Feature\M2Blackbox\line;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M4Blackbox\get;
use function Tests\Feature\M4Blackbox\grants;
use function Tests\Feature\M4Blackbox\post;
use function Tests\Feature\M4Blackbox\privateBytes;
use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

uses(ProjectionTestCase::class);

/** @return array{state:string,url:?string,itemId:string,attachmentId:string,placeId:?string} */
function thumbnail(string $state, int $attachment, int $item, ?int $place): array
{
    return [
        'state' => $state, 'url' => $state === 'ready' ? '/api/v1/attachments/'.uid($attachment).'/thumbnail' : null,
        'itemId' => uid($item), 'attachmentId' => uid($attachment), 'placeId' => $place === null ? null : uid($place),
    ];
}

function cover(Fixture $fixture, int $id, int $item, ?int $place, string $digest): void
{
    $fixture->sql("INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES (?,100,'image/jpeg',?) ON CONFLICT DO NOTHING",
        [$digest, Fixture::NOW]);
    $fixture->sql("INSERT INTO attachment (id,item_id,place_id,digest,role,filename,required) VALUES (?,?,?,?,'cover','synthetic.jpg',false)",
        [uid($id), uid($item), $place === null ? null : uid($place), $digest]);
}

function failThumbnail(Fixture $fixture, string $digest): void
{
    $job = $fixture->sql("INSERT INTO outbox (topic,schema_version,effect_key,actor_id,payload,state,run_after)
        VALUES ('thumbnail',1,?,?, '{}','ready',?) RETURNING id", [$digest.':thumbnail', uid(Fixture::ADMIN), Fixture::NOW])[0]['id'];
    $fixture->sql("UPDATE outbox SET state='leased', tries=1, lease_token=?, lease_until=? WHERE id=?",
        [uid(9999), Fixture::LATER, $job]);
    $fixture->sql("UPDATE outbox SET state='failed', lease_token=null, lease_until=null, error_code='FILE_REQUIRED' WHERE id=?", [$job]);
}

test('M7 covers select active item associations and reauthorize byte requests for each state', function (): void {
    $fixture = seed();
    post('/receipts', receipt(A, qty: '3'));
    post('/receipts', receipt(B, qty: '2'));
    post('/lots', \Tests\Feature\M2Blackbox\lot(751, null, null, 'unknown'));
    post('/receipts', receipt(B, Fixture::LOT, '2', [\Tests\Feature\M2Blackbox\allocation('2', 751)]));
    $fixture->grant(Fixture::GRANTEE, ['read'], A);

    $unscoped = hash('sha256', 'm7 unscoped');
    $local = hash('sha256', 'm7 local');
    $failed = hash('sha256', 'm7 failed');
    cover($fixture, 752, ITEM, null, $unscoped);
    cover($fixture, 753, ITEM, A, $local);
    cover($fixture, 754, ITEM, B, $failed);
    cover($fixture, 755, Fixture::LOT, null, $local);
    $jpeg = imagecreatetruecolor(16, 10);
    ob_start();
    imagejpeg($jpeg);
    $bytes = (string) ob_get_clean();
    $digest = hash('sha256', $bytes);
    Media::durable($bytes, $digest);
    $fixture->sql("INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES (?,?,'image/jpeg',?)", [$digest, strlen($bytes), Fixture::NOW]);
    $fixture->sql("INSERT INTO derivative (original_digest,profile,digest) VALUES (?,'thumbnail',?)", [$local, $digest]);
    failThumbnail($fixture, $failed);

    try {
        $query = ['profile' => 'operator', 'itemId' => uid(ITEM)];
        $aggregate = get('/browse/stock', $query);
        expect($aggregate['rows'][0]['operator']['thumbnail'])->toBe(thumbnail('pending', 752, ITEM, null));
        $detail = get('/browse/locations', $query);
        expect(array_column(array_column($detail['rows'], 'operator'), 'thumbnail'))->toBe([thumbnail('ready', 753, ITEM, A), thumbnail('failed', 754, ITEM, B)]);

        $scoped = get('/browse/stock', ['profile' => 'operator'], Fixture::GRANTEE);
        expect($scoped['rows'])->toHaveCount(1)->and($scoped['rows'][0]['operator']['thumbnail'])->toBe(thumbnail('ready', 753, ITEM, A));
        expect(json_encode($scoped, JSON_THROW_ON_ERROR))->not->toContain(uid(755), uid(Fixture::LOT), $local);
        expect(hash('sha256', privateBytes('/attachments/'.uid(753).'/thumbnail', Fixture::GRANTEE)))->toBe($digest);
        error(request('GET', '/attachments/'.uid(755).'/thumbnail', actor: Fixture::GRANTEE), 404, 'NOT_FOUND');
        error(request('GET', '/attachments/'.uid(752).'/thumbnail'), 409, 'FILE_PENDING');
        error(request('GET', '/attachments/'.uid(754).'/thumbnail'), 404, 'NOT_FOUND');

        Media::reclaim($digest);
        error(request('GET', '/attachments/'.uid(753).'/thumbnail', actor: Fixture::GRANTEE), 409, 'FILE_REQUIRED');
        expect(get('/browse/stock', $query + ['placeId' => uid(A)], Fixture::GRANTEE)['rows'][0]['operator']['thumbnail'])->toBe(thumbnail('ready', 753, ITEM, A));
        grants(Fixture::GRANTEE, []);
        error(request('GET', '/attachments/'.uid(753).'/thumbnail', actor: Fixture::GRANTEE), 404, 'NOT_FOUND');

        $fixture->sql('UPDATE attachment SET detached = true WHERE id = ?', [uid(753)]);
        error(request('GET', '/attachments/'.uid(753).'/thumbnail'), 404, 'NOT_FOUND');
        expect(get('/browse/stock', $query + ['placeId' => uid(A)])['rows'][0]['operator']['thumbnail'])->toBe(thumbnail('pending', 752, ITEM, null));
    } finally {
        if (Media::read($digest) !== null) {
            Media::reclaim($digest);
        }
    }
});

test('M7 stock and early movement and loan cover lookup adds three SQL statements at limits 1, 10 and 50', function (): void {
    $fixture = seed();
    $receipts = $checkouts = [];
    for ($index = 0; $index < 50; $index++) {
        $item = 800 + $index;
        $fixture->sql("INSERT INTO item (id,name,base_unit,tracking) VALUES (?,?,'m2ea','none')", [uid($item), 'Synthetic '.$index]);
        $fixture->sql('INSERT INTO item_code (code,item_id,canonical) VALUES (?,?,true)', ['M7-COVER-'.$index, uid($item)]);
        $digest = hash('sha256', 'm7 media batch '.$index);
        cover($fixture, 900 + $index, $item, A, $digest);
        if ($index % 3 === 0) {
            $fixture->sql("INSERT INTO derivative (original_digest,profile,digest) VALUES (?,'thumbnail',?)", [$digest, $digest]);
        } elseif ($index % 3 === 2) {
            failThumbnail($fixture, $digest);
        }
        $receipts[] = line($item, '2') + ['to' => uid(A)];
        $checkouts[] = line($item, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(1000 + $index)]];
    }
    $event = post('/receipts', ['lines' => $receipts])['eventId'];
    post('/loans', ['memberId' => uid(Fixture::MEMBER), 'dueOn' => null, 'lines' => $checkouts]);
    $fixture->grant(Fixture::GRANTEE, ['read'], B);
    $store = new Store;
    $store->db->transaction(function () use ($store, $event): void {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_app');
        $access = Access::principal($store, uid(Fixture::ADMIN));
        $queries = [
            'stock' => [],
            'movements' => ['layout' => 'lines', 'kind' => 'receipt', 'groupBy' => ['itemCode', 'baseUnit']],
            'loans' => ['layout' => 'lines'],
        ];
        $store->db->enableQueryLog();
        try {
            foreach ($queries as $view => $query) {
                foreach ([1, 10, 50] as $limit) {
                    $query['limit'] = $limit;
                    $query['profile'] = 'operator';
                    $store->db->flushQueryLog();
                    $plain = ReportBrowse::result($store, $access, $view, $query, Fixture::NOW, thumbnails: false);
                    $base = count($store->db->getQueryLog());
                    $store->db->flushQueryLog();
                    $covers = ReportBrowse::result($store, $access, $view, $query, Fixture::NOW);
                    expect(count($store->db->getQueryLog()) - $base)->toBe(3)
                        ->and($covers['rows'])->toHaveCount($limit)
                        ->and($covers['totals'])->toEqual($plain['totals'])
                        ->and($covers['operator']['matchedItemCount'])->toBe('50');
                    foreach ($covers['rows'] as $row) {
                        $index = (int) substr($row['cells']['itemCode'], strlen('M7-COVER-'));
                        $expected = match ($index % 3) {
                            0 => thumbnail('ready', 900 + $index, 800 + $index, A),
                            1 => thumbnail('pending', 900 + $index, 800 + $index, A),
                            default => thumbnail('failed', 900 + $index, 800 + $index, A),
                        };
                        expect($row['operator']['thumbnail'])->toBe($expected);
                    }
                    if ($view === 'movements') {
                        expect($covers['totals'])->toMatchArray(['lineCount' => '50', 'recordCount' => '1'])
                            ->and($covers['operator']['prefixGroups'][0]['totals'])->toMatchArray(['lineCount' => '1', 'recordCount' => '1']);
                    }
                }
            }
        } finally {
            $store->db->disableQueryLog();
            $store->db->flushQueryLog();
        }
        $multipleItems = ReportBrowse::result($store, $access, 'movements', ['profile' => 'operator', 'recordId' => $event], Fixture::NOW);
        expect($multipleItems['rows'][0]['operator']['thumbnail'])->toBeNull();
        $restricted = Access::principal($store, uid(Fixture::GRANTEE));
        $hidden = ReportBrowse::result($store, $restricted, 'movements', ['profile' => 'operator', 'layout' => 'lines'], Fixture::NOW);
        expect($hidden['rows'])->toBe([])->and($hidden['operator']['matchedItemCount'])->toBe('0');
    });
});

test('M7 batched document reads preserve record authority, cutoff and native allocation quantities', function (): void {
    seed();
    post('/receipts', receipt(A, qty: '12'), BASELINE);
    post('/receipts', receipt(B, qty: '2'), BASELINE);
    post('/units/tracked', ['id' => uid(1771), 'itemId' => uid(Fixture::SERIAL), 'assetTag' => 'Synthetic M7 tracked unit'], BASELINE);
    $tagged = [allocation('1', unit: 1771)];
    $serialReceipt = post('/receipts', receipt(A, Fixture::SERIAL, '1', $tagged), BASELINE)['eventId'];
    $transfer = post('/transfers', ['lines' => [
        line(Fixture::SERIAL, '1', $tagged) + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
        line(ITEM, '2') + ['from' => uid(A), 'to' => uid(B), 'condition' => 'fit'],
    ]], '2026-10-15T14:00:00.000000Z')['eventId'];
    $checkout = post('/loans', ['memberId' => uid(Fixture::MEMBER), 'dueOn' => null, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(1772)]],
        line(ITEM, '2') + ['from' => uid(B), 'loanAllocationIds' => [uid(1773)]],
    ]], '2026-10-15T15:00:00.000000Z')['eventId'];
    post('/loans', ['memberId' => uid(Fixture::MEMBER), 'dueOn' => null, 'lines' => [
        line(ITEM, '1') + ['from' => uid(A), 'loanAllocationIds' => [uid(1774)]],
    ]], '2026-10-15T15:00:00.000000Z');
    post('/settlements', ['lines' => [[
        'loanAllocationId' => uid(1774), 'memberId' => uid(Fixture::MEMBER), 'lotId' => null, 'unitId' => null,
        'qty' => '1', 'outcome' => 'returned', 'to' => uid(A),
    ]]], '2026-10-15T16:00:00.000000Z');

    foreach ([Fixture::ADMIN, Fixture::WEST] as $actor) {
        foreach (['records', 'lines'] as $layout) {
            foreach ([['/browse/movements', []], ['/browse/loans', ['state' => 'all']], ['/browse/loans', ['state' => 'outstanding']],
                ['/browse/loans', ['state' => 'settled']]] as [$path, $filters]) {
                foreach (['2026-10-15T15:00:00.000000Z', '2026-10-15T16:00:00.000000Z'] as $cutoff) {
                    $query = $filters + ['layout' => $layout, 'asOf' => $cutoff, 'sort' => 'effectiveAt', 'direction' => 'desc'];
                    $native = get($path, $query, $actor);
                    $operator = get($path, $query + ['profile' => 'operator'], $actor);
                    $nativeFields = static fn (array $row): array => array_intersect_key($row, ['id' => true, 'cells' => true]);
                    expect(array_map($nativeFields, $operator['rows']))->toEqual(array_map($nativeFields, $native['rows']));
                    foreach ($native['totals']['byUnit'] as $index => $unit) {
                        expect($operator['totals']['byUnit'][$index]['baseUnit'])->toBe($unit['baseUnit'])
                            ->and($operator['totals']['byUnit'][$index]['quantities'])->toMatchArray($unit['quantities']);
                    }
                    expect(array_diff_key($operator['totals'], ['byUnit' => true]))
                        ->toEqual(array_diff_key($native['totals'], ['byUnit' => true]));
                }
            }
        }
    }
    foreach (['/browse/movements' => [$serialReceipt, $transfer], '/browse/loans' => [$checkout]] as $path => $ids) {
        foreach ($ids as $id) {
            $query = ['profile' => 'operator', 'layout' => 'lines', 'recordId' => $id];
            expect(get($path, $query)['rows'])->not->toBeEmpty();
            error(request('GET', \Tests\Feature\M4Blackbox\path($path, $query), actor: Fixture::WEST), 404, 'NOT_FOUND');
        }
    }
});
