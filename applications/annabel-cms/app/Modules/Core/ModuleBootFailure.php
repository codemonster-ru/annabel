<?php

namespace Codemonster\Cms\Modules\Core;

final class ModuleBootFailure extends \RuntimeException
{
    public function getStatusCode(): int
    {
        return 503;
    }
}
