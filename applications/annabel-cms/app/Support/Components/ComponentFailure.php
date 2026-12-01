<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use RuntimeException;
use Throwable;

final class ComponentFailure extends RuntimeException
{
    /** @param array<string,mixed> $diagnostics */
    public function __construct(
        string $reason,
        public readonly string $field = 'content_document',
        public readonly int $status = 422,
        ?Throwable $previous = null,
        public readonly array $diagnostics = [],
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
