<?php

return [
    'subject' => env('KUFANG_PUSH_VAPID_SUBJECT'),
    'public_key' => env('KUFANG_PUSH_VAPID_PUBLIC_KEY'),
    'private_key_file' => env('KUFANG_PUSH_VAPID_PRIVATE_KEY_FILE'),
    'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('KUFANG_PUSH_ALLOWED_HOSTS'))))),
    'mock' => (string) env('KUFANG_PUSH_TEST_MOCK') === '1',
];
