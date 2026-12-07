<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

/**
 * Seals a data-only candidate in a private staging root.
 *
 * @phpstan-import-type Inventory from PackageTree
 */
final class PackageExtractor
{
    /**
     * @return array{path: string, targetRef: string, archiveSha256: string, existing: bool}
     */
    public function extract(string $archive, PackageTarget $target, string $staging, int $quota = PackageKind::TEMP_BYTES): array
    {
        $metadata = strlen($target->canonical) + strlen($target->wrapper);
        if ($metadata > PackageKind::METADATA_BYTES || $target->archiveBytes > $target->kind->archiveBytes()) {
            throw new PackageError('package_archive_limit');
        }

        $workspace = new PackageWorkspace($staging, $quota);
        try {
            $intake = $workspace->attempt . '/intake.tar';
            $this->intake($archive, $target, $workspace, $intake);
            $stat = PackageFiles::file($intake);
            $input = PackageFiles::open($intake, $stat);
            $candidate = $workspace->attempt . '/candidate';
            $artifact = $candidate . '/artifact';

            try {
                // Match PHP's read buffer to the package transfer block size.
                stream_set_chunk_size($input, PackageKind::CHUNK_BYTES);
                if ($stat['size'] !== $target->archiveBytes || PackageFiles::transfer($input, $stat['size']) !== $target->archiveSha256) {
                    throw new PackageError('package_intake_changed');
                }
                PackageFiles::eof($input);
                PackageFiles::unchanged($input, $intake, $stat);
                if (!rewind($input)) {
                    throw new PackageError('package_read_failed');
                }

                $workspace->directory($candidate);
                $entries = (new ArchiveReader())->extract($input, $target, $workspace, $artifact);
                PackageFiles::unchanged($input, $intake, $stat);
            } finally {
                fclose($input);
            }

            $workspace->metadata($candidate . '/target.json', $target->canonical);
            $workspace->metadata($candidate . '/package.json', $target->wrapper);
            foreach (['target.json', 'package.json'] as $name) {
                PackageFiles::file($candidate . '/' . $name);
                PackageTree::protect($candidate . '/' . $name, 0400);
            }
            PackageTree::seal($artifact, $entries);
            // Moving this directory between parents needs owner write permission
            // on POSIX. Its artifact and metadata are already read-only.
            PackageFiles::syncDirectory($candidate);

            $path = $staging . '/' . $target->slot;
            $existing = $workspace->locked(function () use ($path, $candidate, $target, $entries, $staging): bool {
                $this->checkCandidate($candidate, $target, $entries);
                if (PackageFiles::info($path) !== null) {
                    try {
                        $this->checkCandidate($path, $target, $entries);
                    } catch (PackageError $error) {
                        throw new PackageError('package_destination_conflict', previous: $error);
                    }

                    return true;
                }

                if (!@rename($candidate, $path)) {
                    throw new PackageError('package_publish_failed');
                }
                PackageFiles::syncDirectory($staging);

                return false;
            });

            return ['path' => $path, 'targetRef' => $target->targetRef, 'archiveSha256' => $target->archiveSha256, 'existing' => $existing];
        } finally {
            $workspace->clean();
        }
    }

    private function intake(string $source, PackageTarget $target, PackageWorkspace $workspace, string $path): void
    {
        $stat = PackageFiles::file($source);
        if ($stat['size'] !== $target->archiveBytes) {
            throw new PackageError('package_archive_length');
        }

        $input = PackageFiles::open($source, $stat);
        try {
            stream_set_chunk_size($input, PackageKind::CHUNK_BYTES);
            $output = $workspace->file($path, $target->archiveBytes);
            try {
                $digest = PackageFiles::transfer($input, $target->archiveBytes, static function (string $chunk) use ($output): void {
                    PackageFiles::write($output, $chunk);
                });
                PackageFiles::sync($output);
                PackageFiles::eof($input);
                PackageFiles::unchanged($input, $source, $stat);
                if ($digest !== $target->archiveSha256) {
                    throw new PackageError('package_archive_digest');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }

        PackageFiles::file($path);
        PackageTree::protect($path, 0400);
    }

    /** @param Inventory $entries */
    private function checkCandidate(string $root, PackageTarget $target, array $entries): void
    {
        $stat = PackageFiles::directory($root);
        if (($stat['mode'] & 0777) !== 0700) {
            throw new PackageError('package_candidate_permissions');
        }
        $handle = @opendir($root);
        if ($handle === false) {
            throw new PackageError('package_read_failed');
        }
        try {
            while (($name = readdir($handle)) !== false) {
                if (!in_array($name, ['.', '..', 'target.json', 'package.json', 'artifact'], true)) {
                    throw new PackageError('package_candidate_contents');
                }
            }
        } finally {
            closedir($handle);
        }

        $this->checkMetadata($root . '/target.json', $target->canonical, $stat['uid']);
        $this->checkMetadata($root . '/package.json', $target->wrapper, $stat['uid']);
        $artifact = $root . '/artifact';
        $before = PackageTree::scan($artifact, $target->kind, $target->subtree);
        if ($before['entries'] !== $entries) {
            throw new PackageError('package_candidate_changed');
        }
        foreach ($before['stamps'] as $stamp) {
            $mode = $stamp[2];
            $expected = ($mode & 0170000) === PackageFiles::DIRECTORY ? 0500 : 0400;
            if (($mode & 0777) !== $expected || $stamp[3] !== $stat['uid'] || $stamp[0] !== $stat['dev']) {
                throw new PackageError('package_candidate_permissions');
            }
        }

        DomainProjection::checkExtracted($artifact, $target, $before['entries']);
        if (PackageTree::scan($artifact, $target->kind, $target->subtree) !== $before
            || PackageFiles::stamp(PackageFiles::directory($root)) !== PackageFiles::stamp($stat)
        ) {
            throw new PackageError('package_candidate_changed');
        }
        $this->checkMetadata($root . '/target.json', $target->canonical, $stat['uid']);
        $this->checkMetadata($root . '/package.json', $target->wrapper, $stat['uid']);
    }

    private function checkMetadata(string $path, string $expected, int $owner): void
    {
        $stat = PackageFiles::file($path);
        if ($stat['size'] !== strlen($expected) || $stat['uid'] !== $owner || ($stat['mode'] & 0777) !== 0400) {
            throw new PackageError('package_candidate_contents');
        }
        $handle = PackageFiles::open($path, $stat);
        try {
            if (PackageFiles::transfer($handle, $stat['size']) !== hash('sha256', $expected)) {
                throw new PackageError('package_candidate_contents');
            }
            PackageFiles::eof($handle);
            PackageFiles::unchanged($handle, $path, $stat);
        } finally {
            fclose($handle);
        }
    }
}
