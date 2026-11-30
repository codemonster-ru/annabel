<?php

namespace Codemonster\Cms\Modules\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class ArtifactIntegrity
{
    public static function path(string $root, string $relative, bool $directory = false): string
    {
        if (!preg_match('#\A[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*\z#D', $relative)
            || !is_dir($root) || is_link($root)
        ) {
            throw new RuntimeException('invalid_artifact_path');
        }
        $root = realpath($root) ?: throw new RuntimeException('invalid_artifact_root');
        $path = $root;
        foreach (explode('/', $relative) as $segment) {
            $path .= '/' . $segment;
            if ($segment === '.' || $segment === '..' || is_link($path)) {
                throw new RuntimeException('invalid_artifact_path');
            }
        }
        if (realpath($path) !== $path || ($directory ? !is_dir($path) : !is_file($path) || self::linked($path))) {
            throw new RuntimeException('missing_or_invalid_artifact_entry');
        }

        return $path;
    }

    public static function digest(string $root): string
    {
        return hash('sha256', json_encode(self::inventory($root), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    public static function inventory(string $root, int $maxEntries = 4096, int $maxDepth = PHP_INT_MAX, int $maxBytes = PHP_INT_MAX): array
    {
        clearstatcache(true);
        $root = rtrim($root, '/');
        if (!is_dir($root) || is_link($root) || realpath($root) !== $root) {
            throw new RuntimeException('invalid_artifact_root');
        }
        $entries = $names = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $entry) {
            $name = substr($entry->getPathname(), strlen($root) + 1);
            $key = strtolower($name);
            if (isset($names[$key]) || count($entries) >= $maxEntries || $iterator->getDepth() >= $maxDepth
                || $entry->isLink() || (!$entry->isDir() && !$entry->isFile())
            ) {
                throw new RuntimeException('invalid_artifact_tree');
            }
            $names[$key] = true;
            $path = self::path($root, $name, $entry->isDir());
            if ($entry->isFile()) {
                if ($entry->getSize() > $maxBytes) {
                    throw new RuntimeException('artifact_size_limit');
                }
                $maxBytes -= $entry->getSize();
            }
            $entries[$name] = $entry->isDir() ? 'dir' : (hash_file('sha256', $path)
                ?: throw new RuntimeException('unreadable_artifact_entry'));
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    private static function linked(string $file): bool
    {
        $stat = lstat($file);

        return $stat === false || $stat['nlink'] !== 1;
    }
}
