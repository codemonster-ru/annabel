<?php

use Codemonster\Cms\Modules\Setup\Services\DatabaseTarget;

$ca = env('DB_SSL_CA');

return [
    'default' => (string) env('DB_CONNECTION', 'mysql'),

    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => (string) env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 3306),
            'database' => (string) env('DB_DATABASE', ''),
            'username' => (string) env('DB_USERNAME', 'root'),
            'password' => (string) env('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'options' => is_string($ca) && $ca !== '' ? DatabaseTarget::tls($ca) : [],
        ],
    ],

    'migrations' => [
        'paths' => [],
        'table' => 'migrations',
    ],
    'seeds' => [
        'paths' => [],
    ],
];
