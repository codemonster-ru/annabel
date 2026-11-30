<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

enum AssetScope: string
{
    case Public = 'public';
    case Admin = 'admin';
    case Setup = 'setup';
}
