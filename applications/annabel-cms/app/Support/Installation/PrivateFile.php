<?php

namespace Codemonster\Cms\Support\Installation;

final class PrivateFile
{
    /** @return array<string, mixed>|null */
    public static function read(string $path, bool $legacy = false): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path) || (!is_file($path) && file_exists($path))) {
            throw new SetupFailure('state_unreadable');
        }
        if (!is_file($path)) {
            return null;
        }
        $mode = fileperms($path);
        if ($mode === false || ($mode & ($legacy ? 0022 : 0077)) !== 0) {
            throw new SetupFailure('state_unreadable');
        }
        $contents = @file_get_contents($path, false, null, 0, 16385);
        $data = is_string($contents) && strlen($contents) <= 16384 ? json_decode($contents, true) : null;
        if (!is_array($data)) {
            throw new SetupFailure('state_unreadable');
        }

        return $data;
    }

    public static function directory(string $path): void
    {
        if (is_link($path) || (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path))) {
            throw new SetupFailure('state_unwritable', 503);
        }
        $mode = fileperms($path);
        if ($mode === false || ($mode & 0077) !== 0 || !is_writable($path)) {
            throw new SetupFailure('state_unwritable', 503);
        }
    }

    /** @param array<string, mixed> $data */
    public static function write(string $path, array $data): void
    {
        self::replace($path, json_encode($data, JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    public static function replace(string $path, #[\SensitiveParameter] string $contents): void
    {
        $directory = dirname($path);
        $mode = fileperms($directory);
        if (is_link($path) || is_link($directory) || $mode === false || ($mode & 0022) !== 0) {
            throw new SetupFailure('state_unwritable', 503);
        }
        $temporary = $directory . '/.setup-' . bin2hex(random_bytes(16));
        $previousUmask = umask(0077);
        try {
            $file = @fopen($temporary, 'xb');
        } finally {
            umask($previousUmask);
        }
        if ($file === false) {
            throw new SetupFailure('state_unwritable', 503);
        }

        try {
            if (@fwrite($file, $contents) !== strlen($contents) || !@fflush($file)
                || !@fsync($file) || !@rename($temporary, $path)
            ) {
                throw new SetupFailure('state_unwritable', 503);
            }
        } finally {
            fclose($file);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
