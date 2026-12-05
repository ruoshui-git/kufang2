<?php

namespace Tests\Feature\M2Blackbox;

require_once __DIR__.'/Requests.php';

/** @return array<string,mixed> */
function itemInput(string $base, string $tracking = 'none'): array
{
    return ['id' => uid(340), 'code' => 'M2-CONVERSION', 'aliases' => [], 'name' => 'M2 conversion item',
        'description' => '', 'category' => null, 'variant' => null, 'baseUnit' => $base, 'tracking' => $tracking,
        'isSet' => false, 'compositionNote' => null, 'conversions' => []];
}

/** @param array<string,mixed> $item
 * @return array<string,mixed>
 */
function itemEdit(array $item): array
{
    $version = $item['version'];
    unset($item['id'], $item['version']);

    return $item + ['expectedVersion' => $version];
}

test('CAT-04 unit categories apply to conversions and referenced units keep scale and category', function (): void {
    $f = new Fixture;
    $f->reset();
    // Unit categories outlive unit rows in the synthetic reset, including the legacy default.
    $suffix = bin2hex(random_bytes(3));
    $mass = 'mass'.$suffix;
    $volume = 'volume'.$suffix;
    $base = 'm2g';
    $entry = 'm2scoop';
    foreach ([$mass, $volume] as $code) {
        $category = ok(request('POST', '/catalog/unit-categories', ['code' => $code, 'label' => 'M2 '.$code]));
        expect($category['code'])->toBe($code);
    }
    foreach ([$base => $mass, $entry => $volume] as $code => $category) {
        $unit = ok(request('POST', '/catalog/units', ['code' => $code, 'label' => 'M2 '.$code, 'scale' => 2, 'categoryCode' => $category]));
        expect([$unit['code'], $unit['categoryCode'], $unit['scale']])->toBe([$code, $category, 2]);
    }
    denied($f, 'POST', '/catalog/units', ['code' => $base, 'label' => 'Another M2 unit', 'scale' => 2, 'categoryCode' => $mass],
        409, 'IDENTITY_CONFLICT', '/code');
    denied($f, 'POST', '/catalog/units', ['code' => 'm2other', 'label' => 'M2 '.$base, 'scale' => 2, 'categoryCode' => $mass],
        409, 'IDENTITY_CONFLICT', '/label');

    $item = array_replace(itemInput($base), ['conversions' => [['entryUnit' => $entry, 'factor' => '0.25']]]);
    $headers = key(341);
    denied($f, 'POST', '/items', $item, 422, 'UNREPRESENTABLE_QTY', '/conversions/0/entryUnit', headers: $headers);

    $unitPath = '/catalog/units/'.$entry;
    $edit = ['code' => $entry, 'label' => 'M2 scoop revised', 'scale' => 2, 'categoryCode' => $mass];
    $unit = ok(request('PUT', $unitPath, $edit), 200);
    expect([$unit['code'], $unit['categoryCode']])->toBe([$entry, $mass]);
    $saved = ok(request('POST', '/items', $item, headers: $headers));
    expect($saved['conversions'])->toBe([['entryUnit' => $entry, 'factor' => '0.25']]);

    denied($f, 'PUT', $unitPath, array_replace($edit, ['scale' => 3]), 409, 'REFERENCE_IN_USE');
    denied($f, 'PUT', $unitPath, array_replace($edit, ['categoryCode' => $volume]), 409, 'REFERENCE_IN_USE');
    $renamed = ok(request('PUT', $unitPath, array_replace($edit, ['label' => 'M2 scoop final'])), 200);
    expect([$renamed['code'], $renamed['label']])->toBe([$entry, 'M2 scoop final']);
});

test('CAT-04 rejects entry and product scale at the submitted pointer and reverses a split using the original factor', function (): void {
    $f = new Fixture;
    $f->reset();
    $f->sql("INSERT INTO unit (code,label,quantity_scale) VALUES ('m2kg','M2 Kilogram',2), ('m2bag','M2 Bag',3)");
    $id = uid(340);
    $item = ok(request('POST', '/items', array_replace(itemInput('m2kg', 'lot'), [
        'conversions' => [['entryUnit' => 'm2bag', 'factor' => '1.25']],
    ])));
    foreach ([342, 343] as $lotId) {
        ok(request('POST', '/lots', array_replace(lot($lotId, null, null, 'unknown'), ['itemId' => $id])));
    }
    $to = ['to' => uid(Fixture::ROOM)];
    $first = line(340, '4', [allocation('2', 342), allocation('3', 343)], 'm2bag') + $to;
    $unknown = line(340, '1', [allocation('1', 342)], 'm2missing') + $to;
    $tooPrecise = line(340, '0.001', [allocation('0.00125', 342)], 'm2bag') + $to;
    $wholeFraction = line(Fixture::PLAIN, '1.5') + $to;
    denied($f, 'POST', '/receipts', ['lines' => [$first, $unknown]], 422, 'UNREPRESENTABLE_QTY', '/lines/1/entryUnit');
    denied($f, 'POST', '/receipts', ['lines' => [$first, $wholeFraction]], 422, 'UNREPRESENTABLE_QTY', '/lines/1/qty');
    denied($f, 'POST', '/receipts', ['lines' => [$first, $tooPrecise]], 422, 'UNREPRESENTABLE_QTY', '/lines/1/qty');
    denied($f, 'POST', '/receipts', ['lines' => [$first, array_replace($unknown, ['itemId' => uid(999)])]], 404, 'NOT_FOUND');

    ok(request('POST', '/receipts', ['lines' => [$first]]));
    $transfer = ok(request('POST', '/transfers', ['lines' => [
        line(340, '2.00', [allocation('1', 342), allocation('1.5', 343)], 'm2bag')
            + ['from' => uid(Fixture::ROOM), 'to' => uid(Fixture::OTHER_ROOM), 'condition' => 'fit'],
    ]]));
    $expectedLegs = [
        [uid(Fixture::ROOM), uid(342), '-1'], [uid(Fixture::OTHER_ROOM), uid(342), '1'],
        [uid(Fixture::ROOM), uid(343), '-1.5'], [uid(Fixture::OTHER_ROOM), uid(343), '1.5'],
    ];
    $legs = static fn (string $event) => array_map(
        static fn (array $row): array => [$row['place'], $row['lot'], $row['qty']], $f->legs($event));
    expect($legs($transfer['eventId']))->toBe($expectedLegs);

    $edit = array_replace(itemEdit($item), ['conversions' => [['entryUnit' => 'm2bag', 'factor' => '2']]]);
    $edited = ok(request('PUT', '/items/'.$id, $edit), 200);
    expect($edited['conversions'])->toBe([['entryUnit' => 'm2bag', 'factor' => '2']]);
    denied($f, 'PUT', '/items/'.$id, array_replace(itemEdit($edited), ['tracking' => 'serial']), 409, 'REFERENCE_IN_USE');
    denied($f, 'PUT', '/items/'.$id, array_replace(itemEdit($edited), ['baseUnit' => 'm2bag', 'conversions' => []]), 409, 'REFERENCE_IN_USE');

    $later = ok(request('POST', '/receipts', ['lines' => [line(340, '1', [allocation('2', 342)], 'm2bag') + $to]]));
    $reverse = reverse($transfer['eventId']);
    $lineSql = 'SELECT entry_unit, trim_scale(entered_qty)::text AS entered, trim_scale(factor)::text AS factor,
        trim_scale(base_qty)::text AS base FROM event_line WHERE event_id = ? ORDER BY line_no';
    $original = [['entry_unit' => 'm2bag', 'entered' => '2', 'factor' => '1.25', 'base' => '2.5']];
    expect($f->sql($lineSql, [$transfer['eventId']]))->toBe($original);
    expect($f->sql($lineSql, [$reverse['eventId']]))->toBe($original);
    expect($f->sql($lineSql, [$later['eventId']]))->toBe([['entry_unit' => 'm2bag', 'entered' => '1', 'factor' => '2', 'base' => '2']]);
    expect($legs($reverse['eventId']))->toBe([
        [uid(Fixture::ROOM), uid(342), '1'], [uid(Fixture::OTHER_ROOM), uid(342), '-1'],
        [uid(Fixture::ROOM), uid(343), '1.5'], [uid(Fixture::OTHER_ROOM), uid(343), '-1.5'],
    ]);
    expect(array_column(holdings(['itemId' => $id]), 'qty'))->toBe(['4', '3']);
});
