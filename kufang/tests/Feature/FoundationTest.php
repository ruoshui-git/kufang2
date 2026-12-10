<?php

it('routes the foundation to the dashboard and legacy holdings to the stock lens', function (): void {
    [$status, , $headers] = sendRaw('GET', '/', headers: ['Cookie' => '']);
    expect($status)->toBe(302);
    expect(array_filter($headers, static fn ($header) => str_starts_with($header, 'Location: ')))
        ->toContain('Location: /dashboard');
    [$status, , $headers] = sendRaw('GET', '/holdings?q=synthetic+item&sort=itemName&direction=desc&cursor=legacy', headers: ['Cookie' => '']);
    expect($status)->toBe(302)
        ->and($headers)->toContain('Location: /browse/stock?profile=operator&sort=itemName&direction=desc&q=synthetic%20item&searchFields=item');
});
