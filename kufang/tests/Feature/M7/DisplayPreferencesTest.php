<?php

namespace Tests\Feature\M7;

use Tests\Feature\M2Blackbox\Fixture;
use Tests\Feature\M5Blackbox\Barrier;
use Tests\Feature\M5Blackbox\Http;
use Tests\Feature\M5Blackbox\Intake;

use function Tests\Feature\M2Blackbox\key;
use function Tests\Feature\M2Blackbox\ok;
use function Tests\Feature\M2Blackbox\request;
use function Tests\Feature\M3Blackbox\deny;
use function Tests\Feature\M3Blackbox\nativeReplay;
use function Tests\Feature\M3Blackbox\onlyRead;
use function Tests\Feature\M5Blackbox\accept;

require_once __DIR__.'/../M3Blackbox/Support.php';
require_once __DIR__.'/../M5Blackbox/Http.php';

test('operator density maps existing choices and shares text size without changing the legacy density', function (): void {
    $fixture = new Intake;
    $legacy = '/preferences/display';
    $operator = '/operator/preferences/display';
    // D-099.2 changes only the operator wire values to integer percentages.
    $defaults = ['displayDensity' => 'balanced', 'textSize' => 100];
    expect(onlyRead($operator))->toEqual($defaults);

    $compact = ['density' => 'compact', 'textSize' => 'normal'];
    expect(ok(request('PUT', $legacy, $compact, headers: key(7140)), 200))->toEqual($compact);
    expect(onlyRead($operator))->toEqual(['displayDensity' => 'compact', 'textSize' => 100]);

    foreach (['balanced', 'compact', 'xcompact', 'spacious', 'spacious'] as $index => $density) {
        $scale = 100 + 25 * $index;
        $choice = ['displayDensity' => $density, 'textSize' => $scale];
        expect(ok(request('PUT', $operator, $choice, headers: key(7141 + $index)), 200))->toEqual($choice);
        expect(onlyRead($operator))->toEqual($choice);
        expect(onlyRead($legacy))->toEqual(['density' => 'compact', 'textSize' => $scale === 100 ? 'normal' : 'large']);
    }

    nativeReplay(request('PUT', $legacy, $compact, headers: key(7140)), $compact, 200);
    expect(onlyRead($operator))->toEqual(['displayDensity' => 'spacious', 'textSize' => 200]);
    expect(onlyRead($operator, Fixture::OTHER_ADMIN))->toEqual($defaults);

    expect(ok(request('PUT', $legacy, ['density' => 'comfortable', 'textSize' => 'normal']), 200))
        ->toEqual(['density' => 'comfortable', 'textSize' => 'normal']);
    $original = ['displayDensity' => 'spacious', 'textSize' => 200];
    nativeReplay(request('PUT', $operator, $original, headers: key(7145)), $original, 200);
    expect(onlyRead($operator))->toEqual(['displayDensity' => 'spacious', 'textSize' => 100]);
    deny($fixture, 'PUT', $operator, ['displayDensity' => 'spacious', 'textSize' => 'large'], 422, 'INVALID_FIELD', '/textSize',
        headers: key(7145));
    expect($fixture->sql('SELECT display_density FROM display_preference WHERE account_id = ?', [uid(Fixture::ADMIN)])[0]['display_density'])
        ->toBe('spacious');
});

test('operator density rejects malformed and unauthorized requests before updating preferences', function (): void {
    $fixture = new Intake;
    $operator = '/operator/preferences/display';

    deny($fixture, 'GET', $operator.'?accountId='.uid(Fixture::OTHER_ADMIN), null, 422, 'INVALID_FIELD', '/accountId');
    deny($fixture, 'PUT', $operator, ['displayDensity' => 'comfortable', 'textSize' => 'normal'], 422, 'INVALID_FIELD', '/displayDensity');
    deny($fixture, 'PUT', $operator, ['displayDensity' => 'spacious', 'textSize' => 'tiny'], 422, 'INVALID_FIELD', '/textSize');
    deny($fixture, 'GET', $operator, null, 401, 'UNAUTHENTICATED', headers: ['Cookie' => '']);
    deny($fixture, 'PUT', $operator, ['displayDensity' => 'spacious', 'textSize' => 100], 403, 'CSRF', headers: ['X-CSRF-Token' => '']);
    foreach (['100', 200.5, 175.0, 101, 'large', 'normal', null, false] as $invalid) {
        [$status, $body] = \sendRaw('PUT', '/api/v1'.$operator,
            json_encode(['displayDensity' => 'spacious', 'textSize' => $invalid], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), Fixture::ADMIN);
        expect($status)->toBe(422)
            ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR))->toBe(['error' => ['code' => 'INVALID_FIELD', 'field' => '/textSize']]);
    }
    expect($fixture->count('display_preference'))->toBe(0);
});

test('concurrent legacy and operator preference writes publish complete pairs', function (bool $operatorFirst): void {
    new Intake;
    $legacy = '/preferences/display';
    $operator = '/operator/preferences/display';
    $legacyChoice = ['density' => 'compact', 'textSize' => 'normal'];
    $operatorChoice = ['displayDensity' => 'spacious', 'textSize' => 200];
    $inputs = [$legacy => $legacyChoice, $operator => $operatorChoice];
    [$first, $second] = $operatorFirst ? [$operator, $legacy] : [$legacy, $operator];

    $barrier = new Barrier(random_int(1, 2_147_483_647));
    [$firstResponse, $secondResponse] = $barrier->compete(
        Http::native('PUT', $first, $inputs[$first]),
        Http::native('PUT', $second, $inputs[$second]),
        static function () use ($operator): void {
            expect(onlyRead($operator))->toEqual(['displayDensity' => 'balanced', 'textSize' => 100]);
        },
    );
    expect(accept($firstResponse, 200))->toEqual($inputs[$first]);
    expect(accept($secondResponse, 200))->toEqual($inputs[$second]);

    $text = $operatorFirst ? 100 : 200;
    expect(onlyRead($operator))->toEqual(['displayDensity' => 'spacious', 'textSize' => $text]);
    expect(onlyRead($legacy))->toEqual(['density' => 'compact', 'textSize' => $operatorFirst ? 'normal' : 'large']);
})->with([true, false]);
