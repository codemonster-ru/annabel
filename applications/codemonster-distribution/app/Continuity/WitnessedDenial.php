<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use RuntimeException;

/** The opaque reference is internal. HTTP returns the ordinary refusal code. */
final class WitnessedDenial extends RuntimeException
{
    public function __construct(public readonly string $decisionRef)
    {
        Wire::digest($decisionRef);
        parent::__construct('not_allowed');
    }
}
