<?php

$postgres = [
    'driver' => 'pgsql',
    'host' => env('KUFANG_DB_HOST', 'db'),
    'port' => 5432,
    'database' => 'kufang',
    'password' => '',
    'charset' => 'utf8',
    'search_path' => 'kufang, public',
    'timezone' => 'UTC',
    'options' => [PDO::ATTR_EMULATE_PREPARES => false],
];

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => $postgres + ['username' => 'php_runtime'],
        'worker' => $postgres + ['username' => 'php_worker'],
        'draft_worker' => $postgres + ['username' => 'php_draft_worker'],
        'operator' => array_replace($postgres, ['username' => 'php_operator', 'password' => env('KUFANG_OPERATOR_DB_PASSWORD')]),
    ],
];
