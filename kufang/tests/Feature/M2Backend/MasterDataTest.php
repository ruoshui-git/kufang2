<?php

use App\Domain\Shared\Wire;
use App\Testing\TestExecutionContext;
use Symfony\Component\Process\Process;

/** @param array<string,mixed> $fields
 * @return array<string,mixed>
 */
function m2item(int $id, array $fields = []): array
{
    return $fields + [
        'id' => uid($id), 'code' => 'ITEM-'.$id, 'aliases' => [], 'name' => 'Synthetic '.$id, 'description' => '',
        'baseUnit' => 'ea', 'tracking' => 'none', 'isSet' => false, 'conversions' => [],
    ];
}

/** @return array<string,mixed> */
function m2line(int $place, int $item, ?int $lot = null, ?int $unit = null): array
{
    return ['to' => uid($place), 'itemId' => uid($item), 'entryUnit' => 'ea', 'qty' => '1',
        'allocations' => [['lotId' => $lot === null ? null : uid($lot), 'unitId' => $unit === null ? null : uid($unit), 'qty' => '1']]];
}

/** @return array<string,mixed> */
function m2place(int $id, int $parent, string $code = 'SHELF'): array
{
    return ['id' => uid($id), 'parentId' => uid($parent), 'code' => $code, 'label' => 'Synthetic shelf', 'kind' => 'shelf', 'storable' => true];
}

/** @return array<string,mixed> */
function m2opening(int $place, int $item, ?int $lot = null, ?int $unit = null): array
{
    return ['placeId' => uid($place), 'itemId' => uid($item), 'effectiveAt' => TestExecutionContext::CLOCK,
        'qty' => '1', 'condition' => 'fit', 'allocations' => m2line($place, $item, $lot, $unit)['allocations']];
}

beforeEach(function (): void {
    $db = fixtureDb();
    $db->exec('SET search_path = kufang, public');
    $db->exec(<<<'SQL'
        TRUNCATE account, place, unit_category, category, item, member, donor, auth_limit, blob, event, holding, audit, outbox,
            person, activity_type, deleted_identity, retained_reference, scan_reservation RESTART IDENTITY CASCADE;
        INSERT INTO unit_category VALUES ('legacy','Legacy');
        INSERT INTO unit VALUES ('ea','Each',0),('box','Box',0);
        SQL);
    $account = $db->prepare("INSERT INTO account (id,login,password_hash) VALUES (?,?,'synthetic')");
    $session = $db->prepare("INSERT INTO auth_session VALUES (?,?,1,?,'2027-01-01Z')");
    $grant = $db->prepare('INSERT INTO capability VALUES (?,?,?,?)');
    foreach ([80, 82, 84] as $actor) {
        $account->execute([uid($actor), 'm2-synthetic-'.$actor]);
        [$token, $csrf] = tokens($actor);
        $session->execute([hash('sha256', $token), uid($actor), hash('sha256', $csrf)]);
    }
    foreach ([...Wire::GLOBAL_GRANTS, ...Wire::SCOPED_GRANTS] as $grantName) {
        $grant->execute([uid(80), $grantName, null, 'direct']);
    }
    $place = $db->prepare('INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) VALUES (?,?,?,?,?,?,?,?,?)');
    $place->execute([uid(901), null, null, 'TEMPLE-A', 'Synthetic temple A', 'temple', 'false', null, null]);
    $place->execute([uid(902), null, null, 'TEMPLE-B', 'Synthetic temple B', 'temple', 'false', null, null]);
    $place->execute([uid(903), uid(901), uid(903), 'ROOM-A', 'Synthetic room A', 'room', 'true', 'live', '2026-09-01Z']);
    $place->execute([uid(904), uid(902), uid(904), 'ROOM-B', 'Synthetic room B', 'room', 'true', 'live', '2026-09-01Z']);
    $place->execute([uid(905), uid(901), uid(905), 'WAIT', 'Synthetic commissioning', 'room', 'true', 'commissioning', null]);
    foreach (['read', 'receipt', 'transfer', 'lend'] as $name) {
        $grant->execute([uid(82), $name, uid(903), 'direct']);
    }
    $grant->execute([uid(84), 'read', uid(902), 'direct']);
    $grant->execute([uid(84), 'catalog_read', null, 'direct']);
});

test('category hierarchy is scoped by category and protects cycles, siblings and retained associations', function (): void {
    $root = '/catalog/categories';
    data(send('POST', $root, ['id' => uid(911), 'label' => 'Root']));
    data(send('POST', $root, ['id' => uid(912), 'parentId' => uid(911), 'label' => 'Child']));
    assertError(send('POST', $root, ['id' => uid(913), 'parentId' => uid(911), 'label' => 'child']), 409, 'IDENTITY_CONFLICT', '/label');
    assertError(send('PUT', $root.'/'.uid(911), ['expectedVersion' => 1, 'parentId' => uid(912), 'label' => 'Root']),
        422, 'INVALID_FIELD', '/parentId');
    $item = m2item(914, ['category' => 'Legacy label', 'categoryId' => uid(912)]);
    expect(data(send('POST', '/items', $item))['categoryId'])->toBe(uid(912));
    expect(data(send('GET', '/items/'.uid(914)), 200))->not->toHaveKey('categoryId');
    expect(array_column(data(send('GET', '/catalog/items?categoryId='.uid(911)), 200)['rows'], 'id'))->toBe([uid(914)]);
    assertError(send('DELETE', $root.'/'.uid(912), ['expectedVersion' => 1]), 409, 'REFERENCE_IN_USE');
    assertError(send('POST', '/items', m2item(915, ['categoryId' => uid(999)])), 404, 'NOT_FOUND');
    $edit = $item + ['expectedVersion' => 1, 'retired' => false];
    unset($edit['id'], $edit['categoryId']);
    data(send('PUT', '/items/'.uid(914), $edit), 200);
    expect(data(send('GET', '/catalog/items/'.uid(914)), 200)['categoryId'])->toBe(uid(912));
});

test('unit compatibility is exact, folded labels are reserved and used unit settings stay fixed', function (): void {
    data(send('POST', '/catalog/unit-categories', ['code' => 'volume', 'label' => 'Volume']));
    data(send('POST', '/catalog/units', ['code' => 'ml', 'label' => 'Milliliter', 'categoryCode' => 'volume', 'scale' => 2]));
    assertError(send('POST', '/catalog/units', ['code' => 'other', 'label' => 'mILLILITER', 'categoryCode' => 'volume', 'scale' => 0]),
        409, 'IDENTITY_CONFLICT', '/label');
    $input = m2item(920, ['conversions' => [['entryUnit' => 'ml', 'factor' => '2'], ['entryUnit' => 'box', 'factor' => '2']]]);
    assertError(send('POST', '/items', $input), 422, 'UNREPRESENTABLE_QTY', '/conversions/0/entryUnit');
    $input['conversions'] = [['entryUnit' => 'box', 'factor' => '2']];
    data(send('POST', '/items', $input));
    assertError(send('PUT', '/catalog/units/box', ['label' => 'Box', 'categoryCode' => 'legacy', 'scale' => 2]),
        409, 'REFERENCE_IN_USE');
    data(send('PUT', '/catalog/units/box', ['label' => 'Renamed box', 'categoryCode' => 'legacy', 'scale' => 0]), 200);
    $line = m2line(903, 920);
    $line['qty'] = '0.5';
    assertError(send('POST', '/receipts', ['lines' => [$line]]), 422, 'UNREPRESENTABLE_QTY', '/lines/0/qty');
});

test('unreferenced deletion replays and reserves the item and barcode values', function (): void {
    data(send('POST', '/items', m2item(921)));
    $barcodes = '/identifiers/item/'.uid(921).'/barcodes';
    data(send('PUT', $barcodes, ['barcodes' => ['REMOVE-ME']]), 200);
    data(send('PUT', $barcodes, ['barcodes' => ['CURRENT']]), 200);
    expect(data(send('GET', '/scan/candidates?code=REMOVE-ME'), 200)['matches'][0]['id'])->toBe(uid(921));
    assertError(send('GET', '/scan?code=REMOVE-ME'), 404, 'NOT_FOUND');
    $key = ['Idempotency-Key' => uid(922)];
    $delete = '/items/'.uid(921);
    $deleted = data(send('DELETE', $delete, ['expectedVersion' => 1], headers: $key), 200);
    $replay = send('DELETE', $delete, ['expectedVersion' => 1], headers: $key);
    expect(data($replay, 200))->toBe($deleted)->and($deleted)->toBe(['id' => uid(921), 'deleted' => true])
        ->and($replay[2])->toContain('Idempotency-Replayed: true');
    assertError(send('GET', '/scan/candidates?code=REMOVE-ME'), 404, 'NOT_FOUND');
    assertError(send('POST', '/items', m2item(923, ['code' => 'ITEM-921'])), 409, 'IDENTITY_CONFLICT');
    data(send('POST', '/items', m2item(923)));
    assertError(send('PUT', '/identifiers/item/'.uid(923).'/barcodes', ['barcodes' => ['REMOVE-ME']]), 409, 'IDENTITY_CONFLICT');
});

test('M2-08 a scoped manager can rename a place without disclosing its hidden parent', function (): void {
    $db = fixtureDb();
    $grant = $db->prepare("INSERT INTO kufang.capability VALUES (?,'manage_places',?,'direct')");
    $grant->execute([uid(82), uid(903)]);
    $route = '/places/'.uid(903);
    $input = ['expectedRevision' => 0, 'code' => 'ROOM-A', 'label' => 'Renamed room', 'storable' => true];
    $headers = ['Idempotency-Key' => uid(977)];
    assertError(send('GET', '/places/'.uid(901), actor: 82), 404, 'NOT_FOUND');
    assertError(send('PUT', $route, $input + ['parentId' => uid(901)], actor: 82), 404, 'NOT_FOUND');
    $renamed = data(send('PUT', $route, $input, actor: 82, headers: $headers), 200);
    expect([$renamed['parentId'], $renamed['codePath'], $renamed['label']])->toBe([null, 'ROOM-A', 'Renamed room']);
    expect(data(send('GET', $route, actor: 82), 200)['parentId'])->toBeNull();
    expect(data(send('GET', $route), 200)['parentId'])->toBe(uid(901));
    $replay = send('PUT', $route, $input, actor: 82, headers: $headers);
    expect(data($replay, 200))->toEqual($renamed)
        ->and($replay[2])->toContain('Idempotency-Replayed: true');
    assertError(send('PUT', $route, $input + ['parentId' => null], actor: 82, headers: $headers), 404, 'NOT_FOUND');
    $input['expectedRevision'] = 1;
    assertError(send('PUT', $route, $input + ['parentId' => null], actor: 82), 404, 'NOT_FOUND');
    assertError(send('PUT', $route, $input + ['parentId' => null]), 422, 'INVALID_FIELD', '/parentId');
    $input['code'] = 'ROOM-RENAMED';
    $newCode = data(send('PUT', $route, $input, actor: 82), 200);
    expect([$newCode['parentId'], $newCode['codePath']])->toBe([null, 'ROOM-RENAMED']);
});

test('M2-08 a place edit replay rechecks the ancestry returned by the original response', function (): void {
    $db = fixtureDb();
    $db->prepare("INSERT INTO kufang.capability VALUES (?,'manage_places',?,'direct'), (?,'read',?,'direct')")
        ->execute([uid(82), uid(903), uid(82), uid(901)]);
    $route = '/places/'.uid(903);
    $input = ['expectedRevision' => 0, 'code' => 'ROOM-A', 'label' => 'Renamed room', 'storable' => true];
    $headers = ['Idempotency-Key' => uid(978)];
    $renamed = data(send('PUT', $route, $input, actor: 82, headers: $headers), 200);
    expect([$renamed['parentId'], $renamed['codePath']])->toBe([uid(901), 'TEMPLE-A/ROOM-A']);
    assertError(send('PUT', $route, $input + ['parentId' => null], actor: 82, headers: $headers), 409, 'KEY_CONFLICT');
    $db->prepare("DELETE FROM kufang.capability WHERE account_id = ? AND name = 'read' AND place_id = ?")
        ->execute([uid(82), uid(901)]);
    expect(data(send('GET', $route, actor: 82), 200)['parentId'])->toBeNull();
    assertError(send('PUT', $route, $input, actor: 82, headers: $headers), 404, 'NOT_FOUND');
});

test('place edits preserve old paths, hide unreadable ancestry and transfer historical visibility', function (): void {
    $shelf = m2place(930, 903);
    expect(data(send('POST', '/places', $shelf))['codePath'])->toBe('TEMPLE-A/ROOM-A/SHELF');
    assertError(send('POST', '/places', m2place(931, 903)), 409, 'IDENTITY_CONFLICT', '/code');
    data(send('POST', '/places', m2place(931, 904)));
    $visible = data(send('GET', '/places?q=SHELF', actor: 82), 200)['rows'];
    expect($visible)->toHaveCount(1)->and($visible[0]['codePath'])->toBe('ROOM-A/SHELF');
    expect(data(send('GET', '/places?q=TEMPLE-A', actor: 82), 200)['rows'])->toBe([]);
    $new = ['expectedRevision' => 0, 'parentId' => uid(904), 'code' => 'MOVED', 'label' => 'Moved shelf', 'storable' => true];
    expect(data(send('PUT', '/places/'.uid(930), $new), 200)['roomId'])->toBe(uid(904));
    expect(data(send('GET', '/scan/candidates?code=TEMPLE-A%2FROOM-A%2FSHELF'), 200)['matches'][0]['codePath'])
        ->toBe('TEMPLE-B/ROOM-B/MOVED');
    assertError(send('GET', '/scan?code=TEMPLE-A%2FROOM-A%2FSHELF'), 404, 'NOT_FOUND');
    data(send('POST', '/items', m2item(932)));
    $posted = data(send('POST', '/receipts', ['lines' => [m2line(904, 932)]]));
    $room = data(send('GET', '/places/'.uid(904)), 200);
    data(send('PUT', '/places/'.uid(904), ['expectedRevision' => $room['revision'], 'parentId' => uid(901), 'code' => 'NEW-ROOM',
        'label' => 'Moved room', 'storable' => true]), 200);
    assertError(send('GET', '/events/'.$posted['eventId'], actor: 84), 404, 'NOT_FOUND');
    expect(data(send('GET', '/events/'.$posted['eventId']), 200)['placeIds'])->toBe([uid(904)]);
    $path = fixtureDb()->query('SELECT path_at_post FROM kufang.event_place')->fetchColumn();
    expect(json_decode($path, true))->toBe(['TEMPLE-B', 'ROOM-B']);
});

test('M2R-01 old full-path aliases require read on the recorded ancestors after renames and moves', function (): void {
    $place = '/places/'.uid(903);
    $scan = static fn (string $code) => '/scan/candidates?code='.rawurlencode($code);
    $old = $scan('TEMPLE-A/ROOM-A');
    $renamed = $scan('TEMPLE-A/RENAMED');
    $edit = ['code' => 'RENAMED', 'label' => 'Renamed room', 'storable' => true];
    data(send('PUT', $place, $edit + ['expectedRevision' => 0]), 200);
    assertError(send('GET', $old, actor: 82), 404, 'NOT_FOUND');
    expect(data(send('GET', $scan('RENAMED'), actor: 82), 200)['matches'][0]['id'])->toBe(uid(903));
    expect(data(send('GET', $old), 200)['matches'][0]['id'])->toBe(uid(903));

    data(send('PUT', $place, $edit + ['expectedRevision' => 1, 'parentId' => uid(902)]), 200);
    expect(data(send('GET', $scan('TEMPLE-B/RENAMED'), actor: 84), 200)['matches'][0]['id'])->toBe(uid(903));
    foreach ([$old, $renamed] as $alias) {
        assertError(send('GET', $alias, actor: 84), 404, 'NOT_FOUND');
        expect(data(send('GET', $alias), 200)['matches'][0]['codePath'])->toBe('TEMPLE-B/RENAMED');
    }
});

test('M2R-03 preference replay requires the original summary parent and path to remain visible', function (): void {
    $db = fixtureDb();
    data(send('POST', '/places', m2place(934, 903)));
    $grant = $db->prepare("INSERT INTO kufang.capability VALUES (?,'read',?,'direct')");
    $grant->execute([uid(82), uid(901)]);
    $grant->execute([uid(82), uid(934)]);
    $revoke = $db->prepare("DELETE FROM kufang.capability WHERE account_id = ? AND name = 'read' AND place_id = ?");
    $route = '/preferences/destinations/receipt';
    $input = ['placeId' => uid(934)];
    $key = ['Idempotency-Key' => uid(935)];
    $saved = data(send('PUT', $route, $input, actor: 82, headers: $key), 200);
    expect($saved['place'])->toMatchArray(['id' => uid(934), 'parentId' => uid(903), 'codePath' => 'TEMPLE-A/ROOM-A/SHELF']);
    $replayed = send('PUT', $route, $input, actor: 82, headers: $key);
    expect(data($replayed, 200))->toEqual($saved)
        ->and(array_map('strtolower', $replayed[2]))->toContain('idempotency-replayed: true');

    $revoke->execute([uid(82), uid(901)]);
    assertError(send('PUT', $route, $input, actor: 82, headers: $key), 404, 'NOT_FOUND');
    $grant->execute([uid(82), uid(901)]);
    $db->prepare("UPDATE kufang.capability SET mode = 'deny' WHERE account_id = ? AND name = 'read' AND place_id = ?")
        ->execute([uid(82), uid(903)]);
    expect(data(send('GET', $route, actor: 82), 200)['place'])
        ->toMatchArray(['id' => uid(934), 'parentId' => null, 'codePath' => 'SHELF']);
    assertError(send('PUT', $route, $input, actor: 82, headers: $key), 404, 'NOT_FOUND');
});

test('M2R-07 new place codes accept a segment and reject a slash through the API and database', function (): void {
    assertError(send('POST', '/places', m2place(936, 903, 'BAD/CODE')), 422, 'INVALID_FIELD', '/code');
    expect(data(send('POST', '/places', m2place(936, 903, 'GOOD-CODE')))['code'])->toBe('GOOD-CODE');
    $edit = ['code' => 'BAD/CODE', 'label' => 'Synthetic shelf', 'storable' => true, 'expectedRevision' => 0];
    assertError(send('PUT', '/places/'.uid(936), $edit), 422, 'INVALID_FIELD', '/code');
    expect(fn () => fixtureDb()->prepare("UPDATE kufang.place SET code = 'BAD/CODE', revision = revision + 1 WHERE id = ?")
        ->execute([uid(936)]))->toThrow(PDOException::class, 'place_code_no_slash');
});

test('retained hidden draft references block place and item deletion', function (): void {
    data(send('POST', '/items', m2item(940)));
    data(send('POST', '/places', m2place(941, 903)));
    $draft = ['id' => uid(942), 'kind' => 'receipt', 'input' => ['lines' => [m2line(941, 940)]]];
    data(send('POST', '/drafts', $draft, actor: 82));
    data(send('DELETE', '/drafts/'.uid(942), ['expectedVersion' => 1], actor: 82), 200);
    assertError(send('GET', '/drafts/'.uid(942)), 404, 'NOT_FOUND');
    assertError(send('DELETE', '/places/'.uid(941), ['expectedRevision' => 0]), 409, 'REFERENCE_IN_USE');
    assertError(send('DELETE', '/items/'.uid(940), ['expectedVersion' => 1]), 409, 'REFERENCE_IN_USE');
});

test('attribution requires matching role scopes and keeps immutable event labels', function (): void {
    $type = ['id' => uid(950), 'label' => 'Synthetic type', 'position' => 1, 'active' => true];
    data(send('POST', '/activities/types', $type));
    $activity = ['id' => uid(951), 'typeId' => uid(950), 'label' => 'Synthetic activity', 'startsOn' => '2026-10-15',
        'endsOn' => '2026-10-15', 'archived' => false, 'placeIds' => [uid(903)]];
    data(send('POST', '/activities', $activity));
    assertError(send('POST', '/activities', array_replace($activity, ['id' => uid(954), 'startsOn' => '2026-10-16'])),
        422, 'INVALID_FIELD', '/endsOn');
    expect(data(send('GET', '/activities?from=2026-10-15&through=2026-10-16'), 200)['rows'])->toHaveCount(1);
    data(send('POST', '/people/attributions', ['id' => uid(952), 'displayName' => 'Synthetic recorder', 'active' => true,
        'scopes' => [['placeId' => uid(903), 'role' => 'recorder']]]));
    data(send('POST', '/items', m2item(953)));
    $input = ['lines' => [m2line(903, 953)], 'activityId' => uid(951)];
    assertError(send('POST', '/receipts', $input + ['handlerId' => uid(952)], actor: 82), 409, 'DEPENDENCY', '/handlerId');
    assertError(send('GET', '/people/attributions?role=recorder&operation=receipt&placeIds='.uid(904), actor: 82), 404, 'NOT_FOUND');
    expect(data(send('GET', '/people/attributions?role=recorder&operation=receipt&placeIds='.uid(903), actor: 82), 200)['rows'])->toHaveCount(1);
    $posted = data(send('POST', '/receipts', $input + ['recorderId' => uid(952)], actor: 82));
    data(send('PUT', '/people/attributions/'.uid(952), ['expectedVersion' => 1, 'displayName' => 'Renamed recorder', 'active' => false,
        'scopes' => [['placeId' => uid(903), 'role' => 'recorder']]]), 200);
    $attribution = data(send('GET', '/events/'.$posted['eventId'].'/attribution', actor: 82), 200);
    expect($attribution['recorder']['label'])->toBe('Synthetic recorder')->and($attribution['activity']['id'])->toBe(uid(951));
    assertError(send('GET', '/events/'.$posted['eventId'].'/attribution', actor: 84), 404, 'NOT_FOUND');
    assertError(send('DELETE', '/activities/'.uid(951), ['expectedVersion' => 1]), 409, 'REFERENCE_IN_USE');
    assertError(send('DELETE', '/activities/types/'.uid(950), ['expectedVersion' => 1]), 409, 'REFERENCE_IN_USE');
});

test('member suggestions exclude inactive records without changing old member references', function (): void {
    data(send('POST', '/people/members', ['id' => uid(960), 'displayName' => 'Synthetic member', 'active' => true]));
    $url = '/people/members?placeId='.uid(903);
    expect(data(send('GET', $url, actor: 82), 200)['rows'])->toHaveCount(1);
    data(send('PUT', '/people/members/'.uid(960), ['expectedVersion' => 1, 'displayName' => 'Synthetic member', 'active' => false]), 200);
    expect(data(send('GET', $url, actor: 82), 200)['rows'])->toBe([]);
    assertError(send('GET', $url, actor: 84), 404, 'NOT_FOUND');
});

test('generated receipt lots group by complete evidence and retain IDs for unaffected selections', function (): void {
    data(send('POST', '/items', m2item(970, ['tracking' => 'lot'])));
    $body = ['lines' => [m2line(903, 970), m2line(903, 970)]];
    $draft = data(send('POST', '/drafts', ['id' => uid(971), 'kind' => 'receipt', 'input' => $body]));
    $entry = ['allocationIndex' => 0, 'precision' => 'unknown', 'sourceNote' => 'Synthetic date evidence'];
    $generate = '/drafts/'.uid(971).'/receipt-lots';
    $saved = data(send('POST', $generate, ['expectedVersion' => 1, 'input' => $draft['input'],
        'newLots' => [$entry + ['lineIndex' => 0], $entry + ['lineIndex' => 1]]]), 200);
    $lot = $saved['input']['lines'][0]['allocations'][0]['lotId'];
    expect($saved['input']['lines'][1]['allocations'][0]['lotId'])->toBe($lot);
    $editing = $saved['input'];
    $editing['lines'][0]['allocations'][0]['lotId'] = null;
    $split = ['expectedVersion' => 2, 'input' => $editing, 'newLots' => [array_replace($entry, ['lineIndex' => 0, 'sourceNote' => 'Different'])]];
    $resolved = data(send('POST', $generate, $split), 200);
    expect($resolved['input']['lines'][0]['allocations'][0]['lotId'])->not->toBe($lot)
        ->and($resolved['input']['lines'][1]['allocations'][0]['lotId'])->toBe($lot);
    assertError(send('POST', $generate, $split), 409, 'STALE_VERSION');
    $job = data(send('POST', '/drafts/'.uid(971).'/queue', ['expectedVersion' => 3]), 202);
    $worker = new Process(workerCommand($job['jobId']), null, workerEnvironment());
    $worker->mustRun();
    expect(data(send('GET', '/drafts/'.uid(971)), 200)['status'])->toBe('posted');
    expect(data(send('GET', '/lots/'.$lot), 200)['precision'])->toBe('unknown');
});

test('opening declarations reject active history and allow fully reversed fungible history', function (): void {
    data(send('POST', '/items', m2item(980)));
    assertError(send('POST', '/openings/declare', m2opening(905, 980)), 409, 'ROOM_PHASE');
    assertError(send('POST', '/openings/declare', m2opening(903, 980), actor: 82), 403, 'FORBIDDEN');
    $body = m2opening(903, 980);
    $key = ['Idempotency-Key' => uid(981)];
    $post = data(send('POST', '/openings/declare', $body, headers: $key));
    expect($post['kind'])->toBe('opening_declaration');
    expect(send('POST', '/openings/declare', $body, headers: $key)[2])->toContain('Idempotency-Replayed: true');
    assertError(send('POST', '/openings/declare', $body), 409, 'REFERENCE_IN_USE');
    data(send('POST', '/events/'.$post['eventId'].'/corrections', ['mode' => 'reverse', 'reason' => 'Synthetic reversal']));
    expect(data(send('POST', '/openings/declare', $body))['kind'])->toBe('opening_declaration');
});

test('serial resolution preserves legacy ambiguity and excludes historical aliases from legacy scan', function (): void {
    data(send('POST', '/items', m2item(985, ['tracking' => 'serial'])));
    data(send('POST', '/items', m2item(986, ['code' => 'MANU-OLD'])));
    $registration = ['id' => uid(987), 'itemId' => uid(985), 'assetTag' => 'TAG-SYN', 'manufacturerSerial' => 'MANU-OLD'];
    data(send('POST', '/units/tracked', $registration));
    assertError(send('GET', '/scan?code=MANU-OLD'), 409, 'IDENTITY_CONFLICT');
    data(send('POST', '/openings/declare', m2opening(903, 985, unit: 987)));
    $updated = data(send('PUT', '/units/tracked/'.uid(987), ['expectedVersion' => 1, 'manufacturerSerial' => 'MANU-NEW']), 200);
    expect($updated['state'])->toBe('physical')->and($updated['placeId'])->toBe(uid(903));
    expect(data(send('GET', '/scan?code=MANU-OLD'), 200)['id'])->toBe(uid(986));
    expect(array_column(data(send('GET', '/scan/candidates?code=MANU-OLD'), 200)['matches'], 'id'))->toBe([uid(986), uid(987)]);
    expect(array_column(data(send('GET', '/units/tracked?q=MANU-OLD'), 200)['rows'], 'id'))->toBe([uid(987)]);
    expect(data(send('GET', '/units/tracked?q=manu-old'), 200)['rows'])->toBe([]);
    expect(data(send('GET', '/units/tracked?q=MANU-OLD', actor: 84), 200)['rows'])->toBe([]);
    assertError(send('GET', '/units/tracked/'.uid(987).'/history', actor: 84), 404, 'NOT_FOUND');
    expect(data(send('GET', '/units/tracked/'.uid(987).'/history', actor: 82), 200)['rows'])->toHaveCount(1);
});

test('preferences hide revoked or retired destinations and do not prevent place deletion', function (): void {
    $destination = '/preferences/destinations/receipt';
    data(send('POST', '/places', m2place(990, 903)));
    expect(data(send('PUT', $destination, ['placeId' => uid(990)], actor: 82), 200)['place']['id'])->toBe(uid(990));
    assertError(send('PUT', $destination, ['placeId' => uid(904)], actor: 82), 404, 'NOT_FOUND');
    data(send('POST', '/places/'.uid(990).'/retire', ['expectedRevision' => 0]), 200);
    expect(data(send('GET', $destination, actor: 82), 200))->toBe(['place' => null]);
    data(send('DELETE', '/places/'.uid(990), ['expectedRevision' => 1]), 200);
    expect(data(send('PUT', $destination, ['placeId' => null], actor: 82), 200))->toBe(['place' => null]);
    assertError(send('POST', '/places', m2place(991, 903)), 409, 'IDENTITY_CONFLICT', '/code');
});

test('list cursors bind the actor and normalized filters', function (): void {
    data(send('POST', '/items', m2item(996)));
    data(send('POST', '/items', m2item(997)));
    $page = data(send('GET', '/catalog/items?limit=1'), 200);
    expect($page['nextCursor'])->toBeString()->and($page['rows'][0]['id'])->toBe(uid(996));
    $cursor = '&cursor='.rawurlencode($page['nextCursor']);
    expect(data(send('GET', '/catalog/items?limit=1'.$cursor), 200)['rows'][0]['id'])->toBe(uid(997));
    assertError(send('GET', '/catalog/items?limit=1&q=changed'.$cursor), 422, 'INVALID_FIELD', '/cursor');
    assertError(send('GET', '/catalog/items?limit=1'.$cursor, actor: 84), 422, 'INVALID_FIELD', '/cursor');
});

test('opening declaration checks the live count boundary before retained stock history', function (): void {
    data(send('POST', '/items', m2item(998)));
    data(send('POST', '/receipts', ['lines' => [m2line(903, 998)]]));
    $preview = data(send('POST', '/counts', [
        'id' => uid(999), 'placeIds' => [uid(903)],
        'observations' => [['key' => [
            'placeId' => uid(903), 'itemId' => uid(998), 'lotId' => null, 'unitId' => null, 'condition' => 'fit',
        ], 'qty' => '1']],
    ]));
    data(send('POST', '/counts/'.uid(999).'/confirm', ['reviewDigest' => $preview['reviewDigest']]));
    $opening = m2opening(903, 998);
    assertError(send('POST', '/openings/declare', array_replace($opening, ['effectiveAt' => '2026-10-14T16:00:00Z'])),
        409, 'COUNT_BOUNDARY');
    assertError(send('POST', '/openings/declare', $opening), 409, 'REFERENCE_IN_USE');
});

test('runtime PostgreSQL privileges and constraints protect identifiers, unit settings and immutable attribution', function (): void {
    data(send('POST', '/items', m2item(998, ['tracking' => 'serial'])));
    data(send('POST', '/units/tracked', ['id' => uid(999), 'itemId' => uid(998), 'assetTag' => 'SYNTHETIC-PG-TAG']));
    $db = new PDO(testDsn(), 'kufang_runtime', (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('SET ROLE kufang_app');
    expect(fn () => $db->exec("UPDATE kufang.tracked_unit SET asset_tag = 'SYNTHETIC-REPLACEMENT'"))
        ->toThrow(PDOException::class, 'SQLSTATE[42501]');
    expect(fn () => $db->exec("UPDATE kufang.event_attribution SET label = 'Synthetic alteration'"))
        ->toThrow(PDOException::class, 'SQLSTATE[42501]');
    expect(fn () => $db->exec("UPDATE kufang.unit SET quantity_scale = 2 WHERE code = 'ea'"))
        ->toThrow(PDOException::class, 'SQLSTATE[23514]');
    expect(fn () => $db->exec("INSERT INTO kufang.unit (code,label,quantity_scale) VALUES ('duplicate','eACH',0)"))
        ->toThrow(PDOException::class, 'SQLSTATE[23505]');
    expect(fn () => $db->exec("UPDATE kufang.scan_identifier SET current = false WHERE kind = 'printable'"))
        ->toThrow(PDOException::class, 'SQLSTATE[23514]');
    expect(fn () => $db->exec("DELETE FROM kufang.scan_identifier WHERE kind = 'printable'"))
        ->toThrow(PDOException::class, 'SQLSTATE[23514]');
    $orphan = $db->prepare("INSERT INTO kufang.scan_identifier (code,target_kind,target_id,kind,current)
        VALUES ('SYNTHETIC-ORPHAN','item',?,'barcode',true)");
    expect(fn () => $orphan->execute([uid(1000)]))->toThrow(PDOException::class, 'SQLSTATE[23503]');
});

test('cross-temple move checks temple management while keeping unreadable temple codes out of the reply', function (): void {
    foreach ([911 => 901, 912 => 902] as $area => $temple) {
        data(send('POST', '/places', ['id' => uid($area), 'parentId' => uid($temple), 'code' => 'AREA-'.$area,
            'label' => 'Synthetic area', 'kind' => 'area', 'storable' => false]));
    }
    data(send('POST', '/places', ['id' => uid(913), 'parentId' => uid(911), 'code' => 'NEW',
        'label' => 'Synthetic room', 'kind' => 'room', 'storable' => true]));
    $grant = fixtureDb()->prepare("INSERT INTO kufang.capability VALUES (?,?,?,'direct')");
    foreach ([911, 912] as $area) {
        $grant->execute([uid(82), 'read', uid($area)]);
        $grant->execute([uid(82), 'manage_places', uid($area)]);
    }
    $grant->execute([uid(82), 'manage_places', uid(901)]);
    $path = '/places/'.uid(913);
    $move = ['expectedRevision' => 0, 'parentId' => uid(912), 'code' => 'NEW', 'label' => 'Synthetic room', 'storable' => true];
    assertError(send('PUT', $path, $move, actor: 82), 403, 'FORBIDDEN');
    $grant->execute([uid(82), 'manage_places', uid(902)]);
    expect(data(send('PUT', $path, $move, actor: 82), 200)['codePath'])->toBe('AREA-912/NEW');
});
