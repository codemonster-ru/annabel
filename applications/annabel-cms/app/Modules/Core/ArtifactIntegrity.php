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
            if ($moduleProfile && (
                preg_match('#\A(?:[A-Za-z0-9][A-Za-z0-9_.-]*|\.gitkeep)(?:/(?:[A-Za-z0-9][A-Za-z0-9_.-]*|\.gitkeep))*\z#D', $name) !== 1
                || preg_match('#(?:\A|/)(?:vendor|node_modules|\.git|\.env(?:\.[^/]*)?|composer\.(?:json|lock))(?:/|\z)#iD', $name)
            )) {
                throw new RuntimeException('invalid_module_artifact_entry');
            }
            $names[$key] = true;
            $path = self::path($root, $name, $entry->isDir());
            if ($entry->isFile()) {
                if ($entry->getSize() > $maxBytes) {
                    throw new RuntimeException('artifact_size_limit');
                }
                $maxBytes -= $entry->getSize();
            }
            $entries[$name] = $entry->isDir() ? 'dir' : ($moduleProfile || !$hashFiles ? '' : self::fileDigest($path));
        }
        if ($moduleProfile && $hashFiles) {
            foreach ($entries as $name => $value) {
                if ($value !== 'dir') {
                    $entries[$name] = self::fileDigest($root . '/' . $name);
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

    private static function linked(string $file): bool
    {
        $stat = lstat($file);

        return $stat === false || $stat['nlink'] !== 1;
    }
}
