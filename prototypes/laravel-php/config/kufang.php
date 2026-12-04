<?php

return [
    'test_hooks' => env('KUFANG_P3A_TEST_HOOKS', '0') === '1',
    'cursor_key' => env('KUFANG_CURSOR_KEY_HEX') ?: (env('KUFANG_P3A_TEST_HOOKS', '0') === '1' ? str_repeat('0', 64) : null),
];
