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

$runtime = $postgres + [
    'username' => env('DB_USERNAME', 'kufang_runtime'),
    'password' => env('DB_PASSWORD', ''),
];

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => $runtime,
        'ops' => array_replace($runtime, [
            'options' => $runtime['options'] + [PDO::ATTR_TIMEOUT => 2],
        ]),
        'export_snapshot' => $runtime,
        'draft_worker' => $postgres + [
            'username' => env('KUFANG_DRAFT_WORKER_DB_USERNAME'),
            'password' => env('KUFANG_DRAFT_WORKER_DB_PASSWORD'),
        ],
    ],
    'migrations' => ['table' => 'public.migrations', 'update_date_on_publish' => true],
];
