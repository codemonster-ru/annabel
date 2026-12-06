<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Closure;

/**
 * @phpstan-type Entry array{bytes: int, sha256: string|null}
 * @phpstan-type Inventory array<int|string, Entry>
 * @phpstan-type Stamps array<int|string, list<int>>
 */
final class PackageTree
{
    /** @var Inventory */
    private array $entries = [];
    /** @var Stamps */
    private array $stamps = [];

    private function __construct(
        private readonly PackageLayout $layout,
        private readonly ?PackageWorkspace $workspace,
        private readonly ?string $copy,
    ) {
    }

    /**
     * @return array{entries: Inventory, stamps: Stamps}
     */
    public static function scan(
        string $root,
        PackageKind $kind,
        ?string $subtree,
        ?PackageWorkspace $workspace = null,
        ?string $copy = null,
    ): array {
        $tree = new self(new PackageLayout($kind, $subtree), $workspace, $copy);
        $tree->visit($root, '');
        ksort($tree->entries, SORT_STRING);
        ksort($tree->stamps, SORT_STRING);

        return ['entries' => $tree->entries, 'stamps' => $tree->stamps];
    }

    private function visit(string $path, string $relative): void
    {
        $root = PackageFiles::directory($path);
        $handle = @opendir($path);
        if ($handle === false) {
            throw new PackageError('package_read_failed');
        }

        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }

                $local = $relative === '' ? $name : $relative . '/' . $name;
                $child = $path . '/' . $name;
                $stat = PackageFiles::info($child);
                if ($stat === null || $stat['dev'] !== $root['dev']) {
                    throw new PackageError('package_source_changed');
                }
                $type = PackageFiles::type($stat);
                if ($type !== PackageFiles::DIRECTORY && $type !== PackageFiles::REGULAR) {
                    throw new PackageError('package_file_untrusted');
                }

                $directory = $type === PackageFiles::DIRECTORY;
                $size = $directory ? 0 : $stat['size'];
                $this->layout->add($local, $directory, $size);
                $output = $this->copy === null ? null : $this->copy . '/' . $local;
                if ($directory) {
                    if ($output !== null) {
                        $this->workspace?->directory($output);
                    }
                    $this->visit($child, $local);
                    $hash = null;
                } else {
                    $hash = $this->hashFile($child, $local, $stat, $output);
                }

                $this->entries[$local] = ['bytes' => $size, 'sha256' => $hash];
                $this->stamps[$local] = PackageFiles::stamp($stat);
            }
        } finally {
            closedir($handle);
        }
        $stamp = PackageFiles::stamp($root);
        if ($stamp !== PackageFiles::stamp(PackageFiles::directory($path))) {
            throw new PackageError('package_source_changed');
        }
        if ($relative === '') {
            $this->stamps[''] = $stamp;
        }
    }

    /** @param array<string|int, int> $stat */
    private function hashFile(string $file, string $relative, array $stat, ?string $copy): string
    {
        $source = PackageFiles::open($file, $stat);
        $target = null;
        try {
            if ($copy !== null) {
                $target = $this->workspace?->file($copy, $stat['size']);
            }
            $guard = self::inspect($relative);
            $hash = PackageFiles::transfer($source, $stat['size'], static function (string $bytes) use ($guard, $target): void {
                $guard($bytes);
                if ($target !== null) {
                    PackageFiles::write($target, $bytes);
                }
            });

            PackageFiles::eof($source);
            PackageFiles::unchanged($source, $file, $stat);
            if ($target !== null) {
                PackageFiles::sync($target);
            }

            return $hash;
        } finally {
            if ($target !== null) {
                fclose($target);
            }
            fclose($source);
        }
    }

    /** @return Closure(string): void */
    private static function inspect(string $path): Closure
    {
        $text = preg_match('/(?:\.(?:php|json|css|mjs|js|svg|txt|md)|(?:^|\/)LICENSE)\z/D', $path) === 1;
        $first = true;
        $tail = '';

        return static function (string $bytes) use ($text, &$first, &$tail): void {
            if ($first) {
                $first = false;
                if (in_array(substr($bytes, 0, 4), ["PK\x03\x04", "PK\x05\x06", "7z\xbc\xaf", "\x28\xb5\x2f\xfd"], true)
                    || str_starts_with($bytes, "\x1f\x8b") || preg_match('/\ABZh[1-9](?:1AY&SY|\x17\x72\x45\x38\x50\x90)/D', $bytes) === 1
                    || str_starts_with($bytes, "\xfd7zXZ\0") || str_starts_with($bytes, "Rar!\x1a\x07")
                    || in_array(substr($bytes, 257, 6), ["ustar\0", 'ustar '], true)
                ) {
                    throw new PackageError('package_nested_archive');
                }
            }
            if ($text && (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $bytes) === 1
                || preg_match('/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/', $tail . $bytes) === 1)
            ) {
                throw new PackageError('package_text_content_forbidden');
            }
            $tail = $text ? substr($bytes, -64) : '';
        };
    }

    /**
     * @param Inventory $entries
     */
    public static function seal(string $root, array $entries): void
    {
        foreach (array_reverse($entries, true) as $path => $entry) {
            $full = $root . '/' . $path;
            if ($entry['sha256'] === null) {
                PackageFiles::directory($full);
                self::protect($full, 0500);
                PackageFiles::syncDirectory($full);
            } else {
                PackageFiles::file($full);
                self::protect($full, 0400);
            }
        }

        PackageFiles::directory($root);
        self::protect($root, 0500);
        PackageFiles::syncDirectory($root);
    }

    public static function protect(string $path, int $mode): void
    {
        if (!@chmod($path, $mode)) {
            throw new PackageError('package_seal_failed');
        }
    }
}
