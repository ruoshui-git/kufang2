<?php

return [
    'profile' => env('P3B_PROFILE', 'dev'),
    'ui_environment' => env('KUFANG_UI_ENVIRONMENT'),
    'disposable' => (string) env('KUFANG_DISPOSABLE', '') === '1',
    'hook_flag_present' => env('KUFANG_P3A_TEST_HOOKS') !== null,
    'test_hooks' => (string) env('KUFANG_P3A_TEST_HOOKS', '') === '1',
    'public_origin' => env('KUFANG_PUBLIC_ORIGIN', env('APP_URL', 'http://localhost')),
    'cursor_key' => env('KUFANG_CURSOR_KEY_HEX'),
    'operator_command_prefix' => env('KUFANG_OPERATOR_COMMAND_PREFIX', './kufang/run'),
];
