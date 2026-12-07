<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Discovery;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Package\PackageTree;
use Codemonster\Cms\Support\Distribution\Package\PackageWorkspace;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Transport\FixedPeerTransport;
use Codemonster\Cms\Support\Distribution\Transport\TransportFailure;
use Psr\Clock\ClockInterface;

final readonly class ArchiveIntake
{
    private const RETRY_DELAYS_MICROS = [100_000, 200_000];

    public function __construct(
        private string $staging,
        private string $installationLock,
        private int $operator,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{archiveSha256: string, targetRef: string, archiveBytes: int, reused: bool} */
    public function download(PackageTarget $target, int $validUntil, FixedPeerTransport $transport, #[\SensitiveParameter] ?string $bearer = null): array
    {
        $started = hrtime(true);
        new AuthorityFiles(dirname($this->installationLock), $this->operator);
        $lockStat = PackageFiles::file($this->installationLock);
        $lockParent = PackageFiles::directory(dirname($this->installationLock));
        if ($lockStat['uid'] !== $this->operator || ($lockStat['mode'] & 0777) !== 0440
            || $lockParent['uid'] !== $this->operator || ($lockParent['mode'] & 0022) !== 0
        ) {
            throw new ProtocolError('distribution_download_lock_unprotected');
        }

        $lock = PackageFiles::open($this->installationLock, $lockStat);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new ProtocolError('distribution_download_busy');
            }
            PackageFiles::unchanged($lock, $this->installationLock, $lockStat);
            $remaining = $validUntil - $this->clock->now()->getTimestamp();
            if ($remaining < 1) {
                throw new ProtocolError('participation_stale');
            }
            $deadline = $started + min(300, $remaining) * 1_000_000_000;
            $result = ['archiveSha256' => $target->archiveSha256, 'targetRef' => $target->targetRef, 'archiveBytes' => $target->archiveBytes];

            for ($attempt = 0; ; ++$attempt) {
                $workspace = new PackageWorkspace($this->staging);
                try {
                    $path = $this->staging . '/' . $target->archiveSha256 . '.tar';
                    if (PackageFiles::info($path) !== null) {
                        $this->confirm($path, $target);
                        $this->requireDeadline($deadline, $validUntil);

                        return [...$result, 'reused' => true];
                    }

                    $intake = $workspace->attempt . '/archive.tar';
                    $file = $workspace->file($intake, $target->archiveBytes);
                    try {
                        $transport->archive($target, $file, $deadline, $bearer);
                    } finally {
                        fclose($file);
                    }
                    $this->requireDeadline($deadline, $validUntil);
                    PackageTree::protect($intake, 0400);
                    $workspace->locked(function () use ($path, $intake): void {
                        if (PackageFiles::info($path) !== null || !@rename($intake, $path)) {
                            throw new ProtocolError('distribution_intake_publication_failed');
                        }
                        PackageFiles::syncDirectory($this->staging);
                    });

                    return [...$result, 'reused' => false];
                } catch (TransportFailure $error) {
                    $delay = self::RETRY_DELAYS_MICROS[$attempt] ?? null;
                    if (!$error->transient || $delay === null) {
                        throw $error;
                    }
                } finally {
                    $workspace->clean();
                }

                if (hrtime(true) + $delay * 1_000 >= $deadline) {
                    throw $error;
                }
                $this->requireDeadline($deadline, $validUntil);
                usleep($delay);
                $this->requireDeadline($deadline, $validUntil);
            }
        } finally {
            fclose($lock);
        }
    }

    private function confirm(string $path, PackageTarget $target): void
    {
        $stat = PackageFiles::file($path);
        if ($stat['size'] !== $target->archiveBytes || ($stat['mode'] & 0777) !== 0400
            || $stat['uid'] !== PackageFiles::directory($this->staging)['uid']
        ) {
            throw new ProtocolError('distribution_archive_changed');
        }
        $input = PackageFiles::open($path, $stat);
        try {
            if (PackageFiles::transfer($input, $stat['size']) !== $target->archiveSha256) {
                throw new ProtocolError('distribution_archive_changed');
            }
            PackageFiles::eof($input);
            PackageFiles::unchanged($input, $path, $stat);
        } finally {
            fclose($input);
        }
    }

    private function requireDeadline(int $deadline, int $validUntil): void
    {
        if (hrtime(true) >= $deadline || $this->clock->now()->getTimestamp() >= $validUntil) {
            throw new ProtocolError('participation_stale');
        }
    }
}
