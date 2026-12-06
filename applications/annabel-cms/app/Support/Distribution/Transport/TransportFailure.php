<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Transport;

use RuntimeException;

final class TransportFailure extends RuntimeException
{
    public function __construct(string $reason, public readonly bool $transient = false)
    {
        parent::__construct($reason);
    }
}
