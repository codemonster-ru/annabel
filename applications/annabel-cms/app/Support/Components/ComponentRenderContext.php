<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

final readonly class ComponentRenderContext
{
    public function __construct(
        public string $locale,
        public bool $isPreview,
        public string $domId,
    ) {
    }
}
