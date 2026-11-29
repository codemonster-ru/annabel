<?php

use Codemonster\Cms\Modules\Setup\Services\DatabaseTarget;
use Codemonster\Cms\Modules\Setup\Services\EnvironmentFile;

$ca = env('DB_SSL_CA');
$installation = (new EnvironmentFile(dirname(__DIR__) . '/' . EnvironmentFile::PATH))->read();

return [
    'default' => (string) ($installation['DB_CONNECTION'] ?? env('DB_CONNECTION', 'mysql')),
    'installation_id' => $installation['CMS_INSTALLATION_ID'] ?? env('CMS_INSTALLATION_ID'),

    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => (string) ($installation['DB_HOST'] ?? env('DB_HOST', '127.0.0.1')),
            'port' => (int) ($installation['DB_PORT'] ?? env('DB_PORT', 3306)),
            'database' => (string) ($installation['DB_DATABASE'] ?? env('DB_DATABASE', '')),
            'username' => (string) ($installation['DB_USERNAME'] ?? env('DB_USERNAME', 'root')),
            'password' => (string) ($installation['DB_PASSWORD'] ?? env('DB_PASSWORD', '')),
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
