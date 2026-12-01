<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Razor\RenderLimits;

final class ComponentOutput
{
    public static function limits(int $finalBytes): RenderLimits
    {
        return new RenderLimits(
            finalBytes: $finalBytes,
            bufferBytes: ComponentDocument::HTML_BYTES,
            aggregateBytes: 8 * ComponentDocument::HTML_BYTES,
        );
    }
}
