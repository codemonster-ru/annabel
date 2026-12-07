<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Media;

use RuntimeException;

final class MediaFailure extends RuntimeException
{
    public function __construct(string $reason, public readonly int $status = 422)
    {
        parent::__construct($reason);
    }
}
