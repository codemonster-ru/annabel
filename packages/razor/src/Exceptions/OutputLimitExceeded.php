<?php

declare(strict_types=1);

namespace Codemonster\Razor\Exceptions;

/** The cause of a failed bounded Razor render. */
final class OutputLimitExceeded extends RazorException
{
    /** @param 'final'|'buffer'|'aggregate' $limit */
    public function __construct(public readonly string $limit, public readonly int $maxBytes)
    {
        parent::__construct("Razor {$limit} output exceeds {$maxBytes} bytes.");
    }
}
