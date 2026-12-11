<?php

use Codemonster\Cms\Providers\CodeMonsterUiServiceProvider;
use Codemonster\Cms\Providers\PublicErrorServiceProvider;

return [
    'providers' => [
        'extra' => [CodeMonsterUiServiceProvider::class, PublicErrorServiceProvider::class],
        'discover' => false,
        'packages' => false,
    ],
];
