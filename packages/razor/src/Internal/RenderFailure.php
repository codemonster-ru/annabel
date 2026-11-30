<?php

declare(strict_types=1);

namespace Codemonster\Razor\Internal;

use Codemonster\Razor\Exceptions\RazorException;
use Throwable;

/** @internal Adds render boundaries while preserving the original cause. */
final class RenderFailure extends RazorException
{
    public static function at(Throwable $cause, string $boundary): self
    {
        if ($cause instanceof self) {
            $cause->message .= ' ' . $boundary;

            return $cause;
        }

        $message = $cause instanceof RazorException ? $cause->getMessage() . ' ' : '';

        return new self($message . $boundary, 0, $cause);
    }
}
