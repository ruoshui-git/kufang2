<?php

$hooks = env('P3B_PROFILE', 'dev') !== 'production' && env('KUFANG_P3A_TEST_HOOKS', '0') === '1';

return [
    'public_origin' => env('KUFANG_PUBLIC_ORIGIN', 'http://127.0.0.1:8310'),
    'test_hooks' => $hooks,
    'cursor_key' => env('KUFANG_CURSOR_KEY_HEX') ?: ($hooks ? str_repeat('0', 64) : null),
];
