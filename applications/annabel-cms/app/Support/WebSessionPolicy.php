<?php

namespace Codemonster\Cms\Support;

use Codemonster\Cms\Support\Installation\SetupFailure;

final class WebSessionPolicy
{
    /** @param array<string, mixed> $config */
    public static function requireSafe(array $config, string $base, bool $setup): void
    {
        $key = $config['encryption']['key'] ?? null;
        $previousKey = $config['encryption']['previous_keys'][0] ?? null;
        $path = $config['path'] ?? null;
        $cookie = $config['cookie'] ?? [];
        if (($config['driver'] ?? null) !== 'file' || !self::validKey($key)
            || ($previousKey !== null && $previousKey !== '' && !self::validKey($previousKey))
            || ($config['encryption']['allow_plaintext'] ?? null) !== false
            || ($cookie['secure'] ?? null) !== true || ($cookie['httponly'] ?? null) !== true
            || ($cookie['path'] ?? null) !== '/' || isset($cookie['domain'])
            || !in_array($cookie['samesite'] ?? null, $setup ? ['Lax', 'Strict'] : ['Lax'], true)
            || !is_int($cookie['lifetime'] ?? null) || $cookie['lifetime'] < 60 || $cookie['lifetime'] > 86400
            || !is_string($path) || !self::privateDirectory($path)
            || ($path === $base || (str_starts_with($path, $base . '/')
                && $path !== $base . '/storage/sessions' && !str_starts_with($path, $base . '/storage/sessions/')))
        ) {
            throw new SetupFailure('unsafe_session_configuration', 503);
        }
    }

    private static function validKey(mixed $key): bool
    {
        if (!is_string($key) || $key === '' || !extension_loaded('sodium')) {
            return false;
        }
        if (strlen($key) === 64 && ctype_xdigit($key)) {
            return true;
        }
        $decoded = base64_decode($key, true);

        return strlen($decoded === false ? $key : $decoded) === 32;
    }

    private static function privateDirectory(string $path): bool
    {
        if (!str_starts_with($path, '/') || realpath($path) !== $path || !is_dir($path) || !is_writable($path)
            || (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())
        ) {
            return false;
        }
        $mode = fileperms($path);
        if ($mode === false || ($mode & 0077) !== 0) {
            return false;
        }
        for ($parent = dirname($path); $parent !== '/'; $parent = dirname($parent)) {
            $mode = fileperms($parent);
            if ($mode === false || ($mode & 0022) !== 0) {
                return false;
            }
        }

        return true;
    }
}
