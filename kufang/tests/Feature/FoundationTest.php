<?php

it('routes the foundation to holdings', function (): void {
    [$status, , $headers] = sendRaw('GET', '/', headers: ['Cookie' => '']);
    expect($status)->toBe(302);
    expect(array_filter($headers, static fn ($header) => str_starts_with($header, 'Location: ')))
        ->toContain('Location: /holdings');
});
