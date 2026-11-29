<?php

return [
    'default' => env('CMS_RESET_MAILER', 'log'),
    'from' => [
        'address' => env('MAIL_FROM_ADDRESS'),
        'name' => env('MAIL_FROM_NAME', 'Annabel'),
    ],
    'mailers' => [
        'log' => ['transport' => 'log'],
        'smtp' => ['transport' => 'smtp', 'dsn' => env('MAILER_DSN', '')],
    ],
];
