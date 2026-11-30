<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

final class ThemeResponseFailure extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reference, \Throwable $previous)
    {
        parent::__construct('theme_response_failed', 0, $previous);
    }
}
