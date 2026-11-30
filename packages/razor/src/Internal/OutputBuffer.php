<?php

declare(strict_types=1);

namespace Codemonster\Razor\Internal;

use Codemonster\Razor\Exceptions\RazorException;

/** @internal Capture for a template, section, or lazy slot. */
final class OutputBuffer
{
    private string $content = '';

    private readonly int $level;

    private function __construct(private readonly RenderBudget $budget)
    {
        $budget->check();
        ob_start($this->write(...), 1);
        $this->level = ob_get_level();
    }

    public static function open(?RenderBudget $budget): ?self
    {
        if ($budget !== null) {
            return new self($budget);
        }

        ob_start();

        return null;
    }

    public static function close(?self $buffer): string|false
    {
        if ($buffer === null) {
            return ob_get_clean();
        }

        if (ob_get_level() !== $buffer->level || !ob_end_clean()) {
            throw new RazorException('The bounded Razor output buffer was changed during rendering.');
        }

        $buffer->budget->check();

        return $buffer->content;
    }

    public static function discardAbove(int $level): void
    {
        while (ob_get_level() > $level && @ob_end_clean()) {
        }
    }

    private function write(string $chunk, int $phase): string
    {
        if (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0 && $this->budget->accept(strlen($this->content), strlen($chunk))) {
            $this->content .= $chunk;
        }

        // Throwing from a PHP output handler forwards its original bytes to the caller.
        return '';
    }
}
