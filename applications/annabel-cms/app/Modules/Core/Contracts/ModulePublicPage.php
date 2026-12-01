<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Contracts;

use Codemonster\Http\Response;

interface ModulePublicPage
{
    /**
     * @param array<string, mixed> $data
     * @param list<string> $assetIds
     */
    public function render(string $view, string $title, array $data, array $assetIds = []): Response;
}
