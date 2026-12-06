<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Closure;
use HashContext;

/** Local POSIX I/O. Package bytes never name an input or a workspace root. */
final class PackageFiles
{
    public const DIRECTORY = 0040000;
    public const REGULAR = 0100000;

    /**
     * @phpstan-impure
     * @return array<string|int, int>|null
     */
    public static function info(string $path): ?array
    {
        if (!str_starts_with($path, '/') || str_contains($path, '//') || str_contains($path, "\0")) {
            throw new PackageError('package_path_invalid');
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat === false ? null : $stat;
    }

    /** @param array<string|int, int> $stat */
    public static function type(array $stat): int
    {
        return $stat['mode'] & 0170000;
    }

    /** @return array<string|int, int> */
    public static function directory(string $path): array
    {
        $stat = self::info($path);
        if ($stat === null || self::type($stat) !== self::DIRECTORY || realpath($path) !== $path) {
            throw new PackageError('package_directory_untrusted');
        }

        return $stat;
    }

    /** @return array<string|int, int> */
    public static function file(string $path): array
    {
        $stat = self::info($path);
        if ($stat === null || self::type($stat) !== self::REGULAR || $stat['nlink'] !== 1 || realpath($path) !== $path) {
            throw new PackageError('package_file_untrusted');
        }

        return $stat;
    }

    /**
     * @param array<string|int, int>|null $expected
     * @return resource
     */
    public static function open(string $path, ?array $expected = null)
    {
        $current = self::file($path);
        if ($expected !== null && self::stamp($expected) !== self::stamp($current)) {
            throw new PackageError('package_source_changed');
        }
        $expected ??= $current;
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new PackageError('package_read_failed');
        }
        try {
            self::unchanged($handle, $path, $expected);
        } catch (PackageError $error) {
            fclose($handle);
            throw $error;
        }

        return $handle;
    }

    /**
     * @param resource $handle
     * @param array<string|int, int> $original
     */
    public static function unchanged($handle, string $path, array $original): void
    {
        $closed = self::info($path);
        $open = fstat($handle);
        if ($open === false || $closed === null || realpath($path) !== $path
            || self::stamp($original) !== self::stamp($closed) || self::stamp($original) !== self::stamp($open)
        ) {
            throw new PackageError('package_source_changed');
        }
    }

    /**
     * @param array<string|int, int> $stat
     * @return list<int>
     */
    public static function stamp(array $stat): array
    {
        return [$stat['dev'], $stat['ino'], $stat['mode'], $stat['uid'], $stat['nlink'], $stat['size'], $stat['mtime'], $stat['ctime']];
    }

    /** @return resource */
    public static function create(string $path)
    {
        self::directory(dirname($path));
        $mask = umask(0077);
        try {
            $handle = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new PackageError('package_create_failed');
        }

        return $handle;
    }

    public static function mkdir(string $path): void
    {
        self::directory(dirname($path));
        if (!@mkdir($path, 0700)) {
            throw new PackageError('package_create_failed');
        }
    }

    /** @param resource $handle */
    public static function read($handle, int $length, string $failure = 'package_body_truncated'): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $part = @fread($handle, $length - strlen($buffer));
            if ($part === false || $part === '') {
                throw new PackageError($failure);
            }
            $buffer .= $part;
        }

        return $buffer;
    }

    /** @param resource $handle */
    public static function write($handle, string $buffer): void
    {
        while ($buffer !== '') {
            $written = @fwrite($handle, $buffer);
            if ($written === false || $written === 0) {
                throw new PackageError('package_write_failed');
            }
            $buffer = substr($buffer, $written);
        }
    }

    /**
     * @param resource $handle
     * @param (Closure(string): void)|null $consume
     */
    public static function transfer($handle, int $bytes, ?Closure $consume = null, ?HashContext $archiveHash = null): string
    {
        $content = hash_init('sha256');
        while ($bytes > 0) {
            $chunk = self::read($handle, min($bytes, PackageKind::CHUNK_BYTES));
            hash_update($content, $chunk);
            if ($archiveHash !== null) {
                hash_update($archiveHash, $chunk);
            }
            if ($consume !== null) {
                $consume($chunk);
            }
            $bytes -= strlen($chunk);
        }

        return hash_final($content);
    }

    /** @param resource $handle */
    public static function eof($handle): void
    {
        if (@fread($handle, 1) !== '' || !feof($handle)) {
            throw new PackageError('package_trailing_bytes');
        }
    }

    /** @param resource $handle */
    public static function sync($handle): void
    {
        if (!@fflush($handle) || !@fsync($handle)) {
            throw new PackageError('package_write_failed');
        }
    }

    public static function syncDirectory(string $path): void
    {
        self::directory($path);
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new PackageError('package_write_failed');
        }

        try {
            if (!@fsync($handle)) {
                throw new PackageError('package_write_failed');
            }
        } finally {
            fclose($handle);
        }
    }
}
