<?php

declare(strict_types=1);

namespace Codemonster\Razor;

use Closure;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\Internal\SourceSnapshots;

final class RenderScope
{
    /**
     * Use one lazy source snapshot for each canonical file rendered by this operation.
     *
     * @template T
     * @param Closure(): T $render
     * @return T
     */
    public static function run(Closure $render): mixed
    {
        return SourceSnapshots::run($render);
    }

    /**
     * Compare an independently trusted digest with the source bytes used by Razor.
     * The caller establishes the path, ownership and trust policy before this check.
     */
    public static function verifySource(string $path, string $sha256): bool
    {
        $snapshots = SourceSnapshots::current();
        if ($snapshots === null) {
            $digest = @hash_file('sha256', $path);

            return $digest !== false && hash_equals($sha256, $digest);
        }

        $file = realpath($path);
        if ($file === false || !is_file($file) || !is_readable($file)) {
            return false;
        }

        try {
            return hash_equals($sha256, $snapshots->read($file)['digest']);
        } catch (RazorException) {
            return false;
        }
    }
}
