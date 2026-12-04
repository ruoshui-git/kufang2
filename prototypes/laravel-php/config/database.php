<?php

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('KUFANG_DB_HOST', 'db'),
            'port' => 5432,
            'database' => 'kufang',
            'username' => 'php_runtime',
            'password' => '',
            'charset' => 'utf8',
            'search_path' => 'kufang, public',
            'timezone' => 'UTC',
            'options' => [PDO::ATTR_EMULATE_PREPARES => false],
        ],
    ],
];
