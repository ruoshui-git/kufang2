<?php

namespace Tests\Feature\M7;

use const Tests\Feature\M4Blackbox\A;
use const Tests\Feature\M4Blackbox\B;
use const Tests\Feature\M4Blackbox\ITEM;

use Tests\Feature\M2Blackbox\Fixture;

use function Tests\Feature\M4Blackbox\seed;

require_once __DIR__.'/../M4Blackbox/Support.php';

test('legacy browser lists map only valid equivalent filters to marked lenses', function (): void {
    seed();
    $place = uid(A);
    $item = uid(ITEM);
    $redirect = static function (string $uri): string {
        [$status, , $headers] = \sendRaw('GET', $uri, actor: Fixture::WEST);
        expect($status)->toBe(302);
        $location = array_values(array_filter($headers, static fn (string $header): bool => str_starts_with(strtolower($header), 'location: ')));
        expect(count($location))->toBe(1);

        return substr($location[0], strlen('Location: '));
    };
    $stock = $redirect("/holdings?placeId={$place}&itemId={$item}&q=synthetic+item&sort=itemName&direction=desc&cursor=old&limit=1&expiry=expired");
    expect($stock)->toBe("/browse/stock?profile=operator&placeId={$place}&itemId={$item}&sort=itemName&direction=desc&q=synthetic%20item&searchFields=item&locationDetail=true");
    expect($redirect('/holdings?sort=qty&direction=desc&itemId=missing&q=one&q=two'))->toBe('/browse/stock?profile=operator');
    expect($redirect('/holdings?q=invalid%00search'))->toBe('/browse/stock?profile=operator');
    expect($redirect("/events?placeId={$place}&kind=count&cursor=old"))->toBe("/browse/movements?profile=operator&placeId={$place}&layout=records");
    expect($redirect('/events?kind=receipt&unknown=drop'))->toBe('/browse/movements?profile=operator&kind=receipt&layout=records');
    expect($redirect("/loans?placeId={$place}&status=all&from=2026-10-15"))->toBe("/browse/loans?profile=operator&placeId={$place}&state=all&layout=records");
    expect($redirect('/loans?status=bad&status=settled'))->toBe('/browse/loans?profile=operator&layout=records');
    expect($redirect("/damage?placeId={$place}&itemId={$item}&cursor=old"))->toBe("/browse/damage?profile=operator&placeId={$place}&itemId={$item}&locationDetail=true&lotDetail=true");

    $hidden = $redirect('/holdings?placeId='.uid(B));
    [$status, $body] = \sendRaw('GET', $hidden, actor: Fixture::WEST, headers: ['X-Inertia' => 'true']);
    expect($status)->toBe(404)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['props']['error'])->toBe('NOT_FOUND');
});
