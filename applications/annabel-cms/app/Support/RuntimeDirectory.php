<?php

namespace Codemonster\Cms\Support;

use RuntimeException;

final class RuntimeDirectory
{
    public static function prepare(string $base, string $relative): string
    {
        $path = realpath($base) ?: throw new RuntimeException('Invalid release directory.');
        foreach (explode('/', $relative) as $segment) {
            $path .= '/' . $segment;
            if (is_link($path) || (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path))) {
                throw new RuntimeException('Invalid runtime directory.');
            }
            $permissions = fileperms($path);
            if ($permissions === false || realpath($path) !== $path
                || (PHP_SAPI !== 'cli' && ($permissions & 0022) !== 0)
            ) {
                throw new RuntimeException('Unsafe runtime directory.');
            }
        }

        $permissions = fileperms($path);
        if (!is_writable($path) || (PHP_SAPI !== 'cli' && ($permissions === false || ($permissions & 0077) !== 0
            || (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())))) {
            throw new RuntimeException('Runtime directory must be private and writable.');
        }

        return $path;
    }
}
