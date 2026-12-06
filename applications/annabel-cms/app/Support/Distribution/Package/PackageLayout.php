<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

/** Checks the physical inventory shared by author snapshots and archive entries. */
final class PackageLayout
{
    private const DEVICES = '/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/iD';
    private const FORBIDDEN = [
        'vendor', 'node_modules', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
        'web.config', 'php.ini', 'php-fpm.conf', 'nginx.conf', 'httpd.conf', 'dockerfile',
        'docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml',
        'env', 'secrets', 'credentials', 'credentials.json', 'auth.json', 'id_rsa', 'id_ed25519',
    ];

    /** @var array<string, bool> */
    private array $seen = [];
    /** @var array<string, true> */
    private array $folded = [];
    private int $bytes = 0;
    private int $subtreeEntries = 0;
    private int $subtreeBytes = 0;

    public function __construct(private readonly PackageKind $kind, private readonly ?string $subtree)
    {
        self::componentPath($kind, $subtree);
    }

    public static function componentPath(PackageKind $kind, ?string $subtree): void
    {
        if (($kind === PackageKind::Component) !== ($subtree !== null)) {
            throw new PackageError('package_component_path_required');
        }
        if ($subtree !== null) {
            self::path($subtree);
            if (!str_starts_with($subtree, 'components/')) {
                throw new PackageError('package_component_path_invalid');
            }
        }
    }

    public function add(string $path, bool $directory, int $size): void
    {
        self::path($path, !$directory && $size === 0 && $this->kind !== PackageKind::Theme
            && ($this->subtree === null || !str_starts_with($path, $this->subtree . '/')));
        if ($size < 0 || ($directory && $size !== 0)) {
            throw new PackageError('package_entry_size');
        }

        $key = ':' . $path;
        $fold = strtolower($key);
        if (isset($this->seen[$key]) || isset($this->folded[$fold])) {
            throw new PackageError('package_path_collision');
        }
        if (count($this->seen) >= $this->kind->entries()) {
            throw new PackageError('package_entry_limit');
        }
        if (substr_count($path, '/') >= 12) {
            throw new PackageError('package_depth_limit');
        }
        $this->bytes += $size;
        if ($this->bytes > $this->kind->payloadBytes()) {
            throw new PackageError('package_payload_limit');
        }

        $parent = dirname($path);
        if ($parent !== '.' && ($this->seen[':' . $parent] ?? false) !== true) {
            throw new PackageError('package_parent_missing');
        }
        if ($this->subtree !== null && str_starts_with($path, $this->subtree . '/')) {
            $inside = substr($path, strlen($this->subtree) + 1);
            $this->subtreeBytes += $size;
            if (++$this->subtreeEntries > PackageKind::SUBTREE_ENTRIES
                || substr_count($inside, '/') >= PackageKind::SUBTREE_LEVELS || $this->subtreeBytes > PackageKind::SUBTREE_BYTES
            ) {
                throw new PackageError('package_subtree_limit');
            }
        }

        $this->seen[$key] = $directory;
        $this->folded[$fold] = true;
    }

    public static function path(string $path, bool $gitkeep = false): void
    {
        if ($path === '' || strlen($path) > 240) {
            throw new PackageError('package_path_invalid');
        }
        $segments = explode('/', $path);
        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($gitkeep && $index === $last && $segment === '.gitkeep') {
                continue;
            }
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\z/D', $segment) !== 1 || str_ends_with($segment, '.')
                || preg_match(self::DEVICES, $segment) === 1
            ) {
                throw new PackageError('package_path_invalid');
            }
            if (in_array(strtolower($segment), self::FORBIDDEN, true)
                || preg_match('/\.(?:tar|tgz|tbz|tbz2|txz|zip|gz|bz2|xz|zst|rar|7z|phar|pem|key|p12|pfx)\z/iD', $segment) === 1
            ) {
                throw new PackageError('package_path_forbidden');
            }
        }
    }
}
