<?php

namespace Codemonster\Cms\Modules\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class ArtifactIntegrity
{
    private const MAX_BUFFERED_DIGEST_BYTES = 65_536;

    public static function path(string $root, string $relative, bool $directory = false): string
    {
        return self::checkedPath($root, $relative, $directory);
    }

    /** @param array<string|int, int>|null $leafStat */
    private static function checkedPath(string $root, string $relative, bool $directory, ?array $leafStat = null): string
    {
        if (!preg_match('#\A[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*\z#D', $relative)
            || !is_dir($root) || is_link($root)
        ) {
            throw new RuntimeException('invalid_artifact_path');
        }
        $root = realpath($root) ?: throw new RuntimeException('invalid_artifact_root');
        $path = $root;
        $segments = explode('/', $relative);
        $last = count($segments) - 1;
        foreach ($segments as $offset => $segment) {
            $path .= '/' . $segment;
            if ($segment === '.' || $segment === '..' || ($offset !== $last && is_link($path))) {
                throw new RuntimeException('invalid_artifact_path');
            }
        }

        // Reuse a non-following stat collected by the inventory for this exact leaf.
        $stat = $leafStat ?? @lstat($path);
        $type = $stat === false ? 0 : ($stat['mode'] & 0170000);
        if ($type === 0120000) {
            throw new RuntimeException('invalid_artifact_path');
        }
        if ($stat === false || $type !== ($directory ? 0040000 : 0100000) || realpath($path) !== $path
            || (!$directory && $stat['nlink'] !== 1)
        ) {
            throw new RuntimeException('missing_or_invalid_artifact_entry');
        }

        return $path;
    }

    public static function digest(string $root): string
    {
        return hash('sha256', json_encode(self::inventory($root), JSON_THROW_ON_ERROR));
    }

    public static function moduleDigest(string $root, int $schemaVersion): string
    {
        return hash('sha256', json_encode(self::moduleInventory($root, $schemaVersion), JSON_THROW_ON_ERROR));
    }

    /** @return array<string,string> */
    public static function moduleInventory(string $root, int $schemaVersion): array
    {
        if ($schemaVersion !== 2) {
            return self::inventory($root);
        }

        return self::inventory($root, 512, 12, 16 * 1024 * 1024, moduleProfile: true);
    }

    /** @return array<string, string> */
    public static function inventory(
        string $root,
        int $maxEntries = 4096,
        int $maxDepth = PHP_INT_MAX,
        int $maxBytes = PHP_INT_MAX,
        bool $moduleProfile = false,
        bool $hashFiles = true,
    ): array {
        clearstatcache(true);
        $root = rtrim($root, '/');
        if (!is_dir($root) || is_link($root) || realpath($root) !== $root) {
            throw new RuntimeException('invalid_artifact_root');
        }
        $entries = $names = $bufferedSizes = [];
        $bufferModuleFiles = $moduleProfile && $hashFiles && function_exists('openssl_digest');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $entry) {
            $name = substr($entry->getPathname(), strlen($root) + 1);
            $key = strtolower($name);
            if (isset($names[$key]) || count($entries) >= $maxEntries || $iterator->getDepth() >= $maxDepth) {
                throw new RuntimeException('invalid_artifact_tree');
            }
            $stat = @lstat($entry->getPathname());
            if ($stat === false || !in_array($stat['mode'] & 0170000, [0040000, 0100000], true)) {
                throw new RuntimeException('invalid_artifact_tree');
            }
            if ($moduleProfile && (
                preg_match('#\A(?:[A-Za-z0-9][A-Za-z0-9_.-]*|\.gitkeep)(?:/(?:[A-Za-z0-9][A-Za-z0-9_.-]*|\.gitkeep))*\z#D', $name) !== 1
                || preg_match('#(?:\A|/)(?:vendor|node_modules|\.git|\.env(?:\.[^/]*)?|composer\.(?:json|lock))(?:/|\z)#iD', $name)
            )) {
                throw new RuntimeException('invalid_module_artifact_entry');
            }
            $names[$key] = true;
            $isDirectory = ($stat['mode'] & 0170000) === 0040000;
            $path = self::checkedPath($root, $name, $isDirectory, $stat);
            if (!$isDirectory) {
                if ($stat['size'] > $maxBytes) {
                    throw new RuntimeException('artifact_size_limit');
                }
                $maxBytes -= $stat['size'];
                if ($bufferModuleFiles && $stat['size'] <= self::MAX_BUFFERED_DIGEST_BYTES) {
                    $bufferedSizes[$name] = $stat['size'];
                }
            }
            $entries[$name] = $isDirectory ? 'dir' : ($moduleProfile || !$hashFiles ? '' : self::fileDigest($path));
        }
        if ($moduleProfile && $hashFiles) {
            foreach ($entries as $name => $value) {
                if ($value !== 'dir') {
                    $path = $root . '/' . $name;
                    $entries[$name] = isset($bufferedSizes[$name])
                        ? self::bufferedDigest($path, $bufferedSizes[$name])
                        : self::fileDigest($path);
                }
            }
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    private static function fileDigest(string $path): string
    {
        return hash_file('sha256', $path) ?: throw new RuntimeException('unreadable_artifact_entry');
    }

    private static function bufferedDigest(string $path, int $size): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('unreadable_artifact_entry');
        }

        try {
            if (stream_set_read_buffer($handle, 0) !== 0) {
                throw new RuntimeException('unreadable_artifact_entry');
            }
            // Read the expected bytes and check EOF separately so a read error cannot look like EOF.
            $bytes = $size === 0 ? '' : @fread($handle, $size);
            if ($bytes === false || strlen($bytes) !== $size || @fread($handle, 1) !== '' || !feof($handle)) {
                throw new RuntimeException('unreadable_artifact_entry');
            }
        } finally {
            fclose($handle);
        }

        return @openssl_digest($bytes, 'sha256') ?: throw new RuntimeException('unreadable_artifact_entry');
    }
}
