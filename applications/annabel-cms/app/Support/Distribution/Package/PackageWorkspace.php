<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Closure;

/** An operator-owned staging root and one disposable attempt on the same filesystem. */
final class PackageWorkspace
{
    private const BLOCK_RESERVATION = 4096;

    public readonly string $attempt;
    private readonly int $owner;
    /** @var list<int> */
    private readonly array $identity;
    private int $reserved = self::BLOCK_RESERVATION;
    private int $metadata = 0;

    public function __construct(public readonly string $root, private readonly int $quota = PackageKind::TEMP_BYTES)
    {
        if ($quota < self::BLOCK_RESERVATION || $quota > PackageKind::TEMP_BYTES) {
            throw new PackageError('package_disk_limit');
        }

        $stat = PackageFiles::directory($root);
        if ($root === '/' || ($stat['mode'] & 0777) !== 0700 || !is_writable($root)) {
            throw new PackageError('package_workspace_unprotected');
        }
        $this->owner = $stat['uid'];
        $this->checkRoot();

        $this->attempt = $root . '/.attempt-' . bin2hex(random_bytes(16));
        PackageFiles::mkdir($this->attempt);
        $node = PackageFiles::directory($this->attempt);
        if ($node['uid'] !== $this->owner || $node['dev'] !== $stat['dev']) {
            throw new PackageError('package_workspace_unprotected');
        }
        $this->identity = [$node['dev'], $node['ino'], $node['uid']];
    }

    public function reserve(int $bytes, bool $metadata = false): void
    {
        if ($bytes < 0 || $bytes > $this->quota) {
            throw new PackageError('package_disk_limit');
        }
        $blocks = max(1, intdiv($bytes + self::BLOCK_RESERVATION - 1, self::BLOCK_RESERVATION));
        $cost = $blocks * self::BLOCK_RESERVATION;
        if ($this->reserved + $cost > $this->quota || ($metadata && $this->metadata + $cost > PackageKind::METADATA_BYTES)) {
            throw new PackageError('package_disk_limit');
        }
        $this->reserved += $cost;
        if ($metadata) {
            $this->metadata += $cost;
        }
    }

    public function directory(string $path): void
    {
        $this->reserve(0);
        PackageFiles::mkdir($path);
    }

    /** @return resource */
    public function file(string $path, int $bytes, bool $metadata = false)
    {
        $this->reserve($bytes, $metadata);

        return PackageFiles::create($path);
    }

    public function metadata(string $path, string $contents): void
    {
        $file = $this->file($path, strlen($contents), metadata: true);
        try {
            PackageFiles::write($file, $contents);
            PackageFiles::sync($file);
        } finally {
            fclose($file);
        }
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function locked(Closure $operation): mixed
    {
        $this->checkRoot();
        $this->checkAttempt();
        $path = $this->root . '/.g2-lock';
        if (PackageFiles::info($path) === null) {
            try {
                fclose(PackageFiles::create($path));
            } catch (PackageError $error) {
                if (PackageFiles::info($path) === null) {
                    throw $error;
                }
            }
        }

        $stat = PackageFiles::file($path);
        if ($stat['uid'] !== $this->owner || ($stat['mode'] & 0777) !== 0600) {
            throw new PackageError('package_workspace_unprotected');
        }
        $handle = PackageFiles::open($path, $stat);
        try {
            if (!@flock($handle, LOCK_EX)) {
                throw new PackageError('package_lock_failed');
            }
            PackageFiles::unchanged($handle, $path, $stat);
            $this->checkRoot();
            $this->checkAttempt();

            return $operation();
        } finally {
            fclose($handle);
        }
    }

    public function clean(): void
    {
        $this->checkRoot();
        $this->checkAttempt();
        self::remove($this->attempt, $this->identity[0]);
    }

    private function checkRoot(): void
    {
        $stat = PackageFiles::directory($this->root);
        if ($stat['uid'] !== $this->owner || ($stat['mode'] & 0777) !== 0700) {
            throw new PackageError('package_workspace_unprotected');
        }
        for ($path = dirname($this->root); ; $path = dirname($path)) {
            $node = PackageFiles::directory($path);
            if (($node['uid'] !== $this->owner && $node['uid'] !== 0)
                || (($node['mode'] & 0022) !== 0 && ($node['mode'] & 01000) === 0)
            ) {
                throw new PackageError('package_workspace_unprotected');
            }
            if ($path === '/') {
                break;
            }
        }
    }

    private function checkAttempt(): void
    {
        $stat = PackageFiles::directory($this->attempt);
        if ([$stat['dev'], $stat['ino'], $stat['uid']] !== $this->identity || ($stat['mode'] & 0777) !== 0700) {
            throw new PackageError('package_attempt_changed');
        }
    }

    private static function remove(string $path, int $device): void
    {
        $stat = PackageFiles::info($path);
        if ($stat === null || $stat['dev'] !== $device) {
            throw new PackageError('package_cleanup_failed');
        }
        if (PackageFiles::type($stat) !== PackageFiles::DIRECTORY) {
            if (!@unlink($path)) {
                throw new PackageError('package_cleanup_failed');
            }

            return;
        }

        PackageFiles::directory($path);
        if (!@chmod($path, 0700) || ($handle = @opendir($path)) === false) {
            throw new PackageError('package_cleanup_failed');
        }
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name !== '.' && $name !== '..') {
                    self::remove($path . '/' . $name, $device);
                }
            }
        } finally {
            closedir($handle);
        }
        if (!@rmdir($path)) {
            throw new PackageError('package_cleanup_failed');
        }
    }
}
