<?php

use Codemonster\Cms\Providers\CodeMonsterUiServiceProvider;

return [
    'providers' => [
        'extra' => [CodeMonsterUiServiceProvider::class],
        'discover' => false,
        'packages' => false,
    ],
];
