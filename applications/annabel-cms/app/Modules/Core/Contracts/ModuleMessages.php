<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Contracts;

interface ModuleMessages
{
    public function get(string $owner, string $key): string;
}
