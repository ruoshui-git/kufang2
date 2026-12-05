<?php

$postgres = [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', 'db'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'kufang'),
    'charset' => 'utf8',
    'search_path' => 'kufang, public',
    'timezone' => 'UTC',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
    'mask_bindings_in_exception_messages' => true,
    'options' => [PDO::ATTR_EMULATE_PREPARES => false],
];

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => $postgres + [
            'username' => env('DB_USERNAME', 'kufang_runtime'),
            'password' => env('DB_PASSWORD', ''),
        ],
        'draft_worker' => $postgres + [
            'username' => env('KUFANG_DRAFT_WORKER_DB_USERNAME'),
            'password' => env('KUFANG_DRAFT_WORKER_DB_PASSWORD'),
        ],
    ],
    'migrations' => ['table' => 'public.migrations', 'update_date_on_publish' => true],
];
