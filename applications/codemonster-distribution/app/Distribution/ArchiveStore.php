<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Distribution;

use Codemonster\Cms\Support\Distribution\Package\PackageError;
use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Distribution\Config;
use Throwable;

/** A single publisher group owns the directory. Gateway processes can only read it. */
final readonly class ArchiveStore
{
    public function __construct(private string $root)
    {
    }

    /** @return resource open and rewound handle to the verified inode */
    public function open(string $digest, int $length, PackageKind $kind)
    {
        return self::verified($this->path($digest), $digest, $length, $kind);
    }

    public function requireValidated(PackageTarget $target): void
    {
        $reference = $this->root . '/' . $target->targetRef . '.target.json';
        if (Config::file($reference, strlen($target->canonical)) !== $target->canonical) {
            throw new ProtocolError('archive_conflict');
        }
        fclose($this->open($target->archiveSha256, $target->archiveBytes, $target->kind));
    }

    public function publish(string $source, PackageTarget $target): void
    {
        $digest = $target->archiveSha256;
        $length = $target->archiveBytes;
        $destination = $this->path($digest);
        $lockPath = $this->root . '/publication.lock';
        $lockStat = PackageFiles::file($lockPath);
        $lock = PackageFiles::open($lockPath, $lockStat);
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new ProtocolError('archive_unavailable');
            }
            PackageFiles::unchanged($lock, $lockPath, $lockStat);
            $input = self::verified($source, $digest, $length, $target->kind);
            try {
                if (PackageFiles::info($destination) !== null) {
                    fclose(self::verified($destination, $digest, $length, $target->kind));
                } else {
                    $this->commit($input, $destination, $digest, $length);
                }
                $reference = $this->root . '/' . $target->targetRef . '.target.json';
                if (PackageFiles::info($reference) === null) {
                    $metadata = fopen('php://temp', 'w+b');
                    if ($metadata === false) {
                        throw new ProtocolError('archive_unavailable');
                    }
                    try {
                        PackageFiles::write($metadata, $target->canonical);
                        rewind($metadata);
                        $this->commit($metadata, $reference, $target->targetRef, strlen($target->canonical));
                    } finally {
                        fclose($metadata);
                    }
                } elseif (Config::file($reference, strlen($target->canonical)) !== $target->canonical) {
                    throw new ProtocolError('archive_conflict');
                }
            } finally {
                fclose($input);
            }
        } finally {
            fclose($lock);
        }
    }

    /** @param resource $input */
    private function commit($input, string $destination, string $digest, int $length): void
    {
        // A crash leaves at most one bounded private intake for this exact digest.
        $temporary = $this->root . '/.intake-' . $digest;
        if (PackageFiles::info($temporary) !== null) {
            PackageFiles::file($temporary);
            if (!@unlink($temporary)) {
                throw new ProtocolError('archive_unavailable');
            }
        }
        $output = @fopen($temporary, 'xb');
        if ($output === false) {
            throw new ProtocolError('archive_unavailable');
        }
        try {
            if (!chmod($temporary, 0600)) {
                throw new ProtocolError('archive_unavailable');
            }
            $hash = PackageFiles::transfer($input, $length, static fn (string $chunk) => PackageFiles::write($output, $chunk));
            PackageFiles::eof($input);
            if ($hash !== $digest || !chmod($temporary, 0440)) {
                throw new ProtocolError('archive_conflict');
            }
            PackageFiles::sync($output);
            if (PackageFiles::info($destination) !== null || !@rename($temporary, $destination)) {
                throw new ProtocolError('archive_conflict');
            }
            PackageFiles::syncDirectory($this->root);
        } finally {
            fclose($output);
            if (PackageFiles::info($temporary) !== null) {
                @unlink($temporary);
            }
        }
    }

    private function path(string $digest): string
    {
        Wire::digest($digest);
        $stat = PackageFiles::directory($this->root);
        if (($stat['mode'] & 0022) !== 0) {
            throw new ProtocolError('archive_unavailable');
        }

        return $this->root . '/' . $digest . '.tar';
    }

    /** @return resource */
    private static function verified(string $path, string $digest, int $length, PackageKind $kind)
    {
        Wire::integer($length, 1, $kind->archiveBytes());
        try {
            $stat = PackageFiles::file($path);
            if ($stat['size'] !== $length || ($stat['mode'] & 0022) !== 0) {
                throw new ProtocolError('archive_conflict');
            }
            $input = PackageFiles::open($path, $stat);
            try {
                $actual = PackageFiles::transfer($input, $length);
                PackageFiles::eof($input);
                PackageFiles::unchanged($input, $path, $stat);
                if ($actual !== $digest || !rewind($input)) {
                    throw new ProtocolError('archive_conflict');
                }
                return $input;
            } catch (Throwable $error) {
                fclose($input);
                throw $error;
            }
        } catch (PackageError $error) {
            throw new ProtocolError('archive_unavailable', previous: $error);
        }
    }
}
