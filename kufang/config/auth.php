<?php

return [
    'defaults' => ['guard' => 'web'],
    'providers' => ['accounts' => ['driver' => 'database', 'table' => 'account']],
    'guards' => [
        'web' => ['driver' => 'session', 'provider' => 'accounts'],
    ],
];
