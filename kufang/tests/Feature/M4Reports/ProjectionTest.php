<?php

namespace Tests\Feature\M4Reports;

use App\Domain\Access\Access;
use App\Domain\Reports\ReportBrowse;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Store;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Intake;
use Tests\TestCase;

use function Tests\Feature\M2Blackbox\allocation;
use function Tests\Feature\M2Blackbox\lot;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\receipt;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M3Blackbox\transfer;

require_once __DIR__.'/../M3Blackbox/Support.php';

abstract class ProjectionTestCase extends TestCase
{
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        // The disposable test service supplies its configuration through environment variables.
        $app->useEnvironmentPath('/dev')->loadEnvironmentFrom('null');
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}

uses(ProjectionTestCase::class);

test('worker report projection bounds rows and keeps selected leaf scope separate from document endpoints', function (): void {
    $fixture = new Intake;
    $fixture->native->grant(Fixture::ADMIN, ['manage_people']);
    $activityType = (string) Str::uuid();
    $activityId = (string) Str::uuid();
    $fixture->sql("INSERT INTO activity_type (id,label,position,active) VALUES (?, '合成活动类型', 1, true)", [$activityType]);
    $fixture->sql("INSERT INTO activity (id,type_id,label,starts_on,ends_on,archived)
        VALUES (?, ?, '合成报告活动', '2026-10-12', '2026-10-15', false)", [$activityId, $activityType]);
    $fixture->sql('INSERT INTO activity_place (activity_id,place_id) VALUES (?,?),(?,?)', [
        $activityId, uid(Fixture::ROOM), $activityId, uid(Fixture::OTHER_ROOM),
    ]);
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, qty: '8')));
    ok(request('POST', '/lots', lot(653, '2026-10-14', '2026-10-14')));
    ok(request('POST', '/receipts', receipt(Fixture::ROOM, Fixture::LOT, '2', [allocation('2', 653)])));
    $id = ok(request('POST', '/transfers', transfer(Fixture::ROOM, Fixture::OTHER_ROOM, '4') + ['activityId' => $activityId]))['eventId'];

    $connection = config('database.connections.pgsql');
    config(['database.connections.m4_projection' => array_replace($connection, [
        'username' => 'kufang_worker_runtime', 'password' => getenv('KUFANG_TEST_WORKER_DB_PASSWORD'),
    ])]);
    $store = new Store('m4_projection');
    $store->db->transaction(function () use ($store, $id, $activityId, $activityType): void {
        $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $store->db->statement('SET LOCAL ROLE kufang_worker');
        $access = Access::principal($store, uid(Fixture::ADMIN));
        $selected = ['places' => [uid(Fixture::ROOM)], 'documentPlaces' => [uid(Fixture::ROOM), uid(Fixture::OTHER_ROOM)], 'maxRows' => 1];
        $query = ReportBrowse::normalize('movements', ['kind' => 'transfer', 'placeId' => uid(Fixture::ROOM)]);
        $result = ReportBrowse::result($store, $access, 'movements', $query, Fixture::NOW, $selected, true);
        expect($result['sources'])->toMatchArray([
            'eventIds' => [$id], 'itemIds' => [uid(Fixture::PLAIN)], 'activityIds' => [$activityId],
            'placeIds' => [uid(Fixture::ROOM), uid(Fixture::OTHER_ROOM)],
        ])->and($result['rows'][0]['cells']['touched'])->toBe('4');
        $preview = ReportBrowse::result($store, $access, 'movements', $query, Fixture::NOW, $selected);
        expect($preview['rows'][0]['quantityUnits'])->toBe(['m2ea'])
            ->and($preview['rows'][0]['byUnit'])->toBe($result['rows'][0]['byUnit'])
            ->and($preview)->not->toHaveKey('sources');
        $screen = ReportBrowse::result($store, $access, 'movements', $query, Fixture::NOW);
        expect($screen['rows'][0])->not->toHaveKeys(['byUnit', 'quantityUnits', 'source']);
        $narrow = array_replace($selected, ['documentPlaces' => [uid(Fixture::ROOM)]]);
        expect(ReportBrowse::result($store, $access, 'movements', $query, Fixture::NOW, $narrow, true)['rows'])->toBe([]);
        // A captured leaf can sit outside the original subtree when the worker runs.
        $moved = array_replace($selected, ['places' => [uid(Fixture::OTHER_ROOM)]]);
        $afterMove = ReportBrowse::result($store, $access, 'stock', ['placeId' => uid(Fixture::ROOM)], Fixture::NOW, $moved, true);
        expect($afterMove['sources']['placeIds'])->toBe([uid(Fixture::OTHER_ROOM)])
            ->and($afterMove['totals']['byUnit'][0]['quantities']['available'])->toBe('4');
        $activities = ReportBrowse::result($store, $access, 'activities', ['typeId' => $activityType], Fixture::NOW, $selected, true);
        expect($activities['rows'][0]['cells']['movementCount'])->toBe('1')
            ->and($activities['rows'][0]['source']['eventIds'])->toBe([$id])
            ->and($activities['rows'][0]['source']['placeIds'])->toBe([uid(Fixture::ROOM), uid(Fixture::OTHER_ROOM)]);
        expect(fn () => ReportBrowse::result($store, $access, 'stock', [], Fixture::NOW, $selected, true))
            ->toThrow(ApiError::class, 'LIMIT');
        $digest = ReportBrowse::expiryDigest($store, $access, Fixture::NOW);
        expect($digest['places'])->toBe([uid(Fixture::ROOM)])->and($digest['expired']['rowCount'])->toBe('1')
            ->and($digest['soon']['rowCount'])->toBe('0');
    });
})->group('m4-s1');
