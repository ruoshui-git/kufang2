<?php

use Inertia\Testing\AssertableInertia;

it('boots the Inertia foundation', function (): void {
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

    $this->withoutVite()
        ->get('/')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('FoundationPage'));
});
