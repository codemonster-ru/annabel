<?php

declare(strict_types=1);

namespace Codemonster\Razor;

use InvalidArgumentException;

/** Byte limits for one bounded render and its nested Razor evaluations. */
final class RenderLimits
{
    public function __construct(
        public readonly int $finalBytes,
        public readonly int $bufferBytes,
        public readonly int $aggregateBytes,
    ) {
        if ($finalBytes < 0 || min($bufferBytes, $aggregateBytes) < 1) {
            throw new InvalidArgumentException('Razor final bytes must be nonnegative, and capture limits must be positive.');
        }
    }
}
