<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use stdClass;

/**
 * Builds a data-only archive in an operator's private output directory.
 *
 * @phpstan-import-type Inventory from PackageTree
 */
final class PackageBuilder
{
    /**
     * @return array{path: string, wrapper: string, package: stdClass, compatibility: stdClass, requires: stdClass, inventory: Inventory}
     */
    public function build(
        string $source,
        string $output,
        PackageKind $kind,
        string $productId,
        ?string $subtree = null,
        int $quota = PackageKind::TEMP_BYTES,
    ): array {
        PackageFiles::directory($source);
        if ($source === $output || str_starts_with($output . '/', $source . '/') || str_starts_with($source . '/', $output . '/')) {
            throw new PackageError('package_workspace_overlap');
        }
        try {
            Wire::product($productId);
        } catch (ProtocolError $error) {
            throw new PackageError('package_manifest_identity', previous: $error);
        }

        $workspace = new PackageWorkspace($output, $quota);
        try {
            $copy = $workspace->attempt . '/artifact';
            $workspace->directory($copy);
            $before = PackageTree::scan($source, $kind, $subtree, $workspace, $copy);
            $entries = $before['entries'];
            if (PackageTree::scan($copy, $kind, $subtree)['entries'] !== $entries) {
                throw new PackageError('package_source_changed');
            }

            $projection = DomainProjection::inspect($copy, $kind, $subtree, $entries);
            $wrapper = PackageTarget::wrapperBytes(
                new EnvelopeCodec(),
                $productId,
                $projection['extension'],
                $projection['treeSha256'],
                $projection['owner'],
            );
            $length = 4 * UstarHeader::BLOCK + strlen($wrapper) + UstarHeader::padding(strlen($wrapper));
            foreach ($entries as $entry) {
                $length += UstarHeader::BLOCK + $entry['bytes'] + UstarHeader::padding($entry['bytes']);
            }
            if ($length > $kind->archiveBytes()) {
                throw new PackageError('package_archive_limit');
            }

            $archive = $workspace->attempt . '/output.tar';
            $file = $workspace->file($archive, $length);
            $archiveDigest = hash_init('sha256');
            $emit = static function (string $bytes) use ($file, $archiveDigest): void {
                PackageFiles::write($file, $bytes);
                hash_update($archiveDigest, $bytes);
            };

            try {
                $emit((new UstarHeader('package.json', false, strlen($wrapper)))->encode());
                $emit($wrapper . str_repeat(UstarHeader::ZERO, UstarHeader::padding(strlen($wrapper))));
                $emit((new UstarHeader('artifact', true, 0))->encode());
                foreach ($entries as $path => $entry) {
                    $directory = $entry['sha256'] === null;
                    $emit((new UstarHeader('artifact/' . $path, $directory, $entry['bytes']))->encode());
                    if ($directory) {
                        continue;
                    }
                    $from = $copy . '/' . $path;
                    $stat = PackageFiles::file($from);
                    $input = PackageFiles::open($from, $stat);
                    try {
                        $hash = PackageFiles::transfer($input, $entry['bytes'], $emit);
                        PackageFiles::eof($input);
                        PackageFiles::unchanged($input, $from, $stat);
                        if ($hash !== $entry['sha256']) {
                            throw new PackageError('package_source_changed');
                        }
                    } finally {
                        fclose($input);
                    }
                    $emit(str_repeat(UstarHeader::ZERO, UstarHeader::padding($entry['bytes'])));
                }
                $emit(str_repeat(UstarHeader::ZERO, 2 * UstarHeader::BLOCK));
                PackageFiles::sync($file);
            } finally {
                fclose($file);
            }

            $sha256 = hash_final($archiveDigest);
            $path = $output . '/' . $sha256 . '.tar';
            $workspace->locked(function () use ($before, $source, $kind, $subtree, $archive, $length, $sha256, $path, $output): void {
                if (PackageTree::scan($source, $kind, $subtree) !== $before) {
                    throw new PackageError('package_source_changed');
                }
                self::confirmArchive($archive, $length, $sha256, 'package_output_changed');
                if (PackageFiles::info($path) !== null) {
                    self::confirmArchive($path, $length, $sha256, 'package_output_conflict');

                    return;
                }
                PackageTree::protect($archive, 0400);
                if (!@rename($archive, $path)) {
                    throw new PackageError('package_publish_failed');
                }
                PackageFiles::syncDirectory($output);
            });

            return [
                'path' => $path, 'wrapper' => $wrapper,
                'package' => (object) ['format' => PackageKind::FORMAT, 'archiveSha256' => $sha256, 'archiveBytes' => $length, 'treeSha256' => $projection['treeSha256']],
                'compatibility' => $projection['compatibility'], 'requires' => $projection['requires'], 'inventory' => $entries,
            ];
        } finally {
            $workspace->clean();
        }
    }

    private static function confirmArchive(string $path, int $length, string $expected, string $failure): void
    {
        $stat = PackageFiles::file($path);
        if ($stat['size'] !== $length) {
            throw new PackageError($failure);
        }

        $input = PackageFiles::open($path, $stat);
        try {
            $actual = PackageFiles::transfer($input, $length);
            PackageFiles::eof($input);
            PackageFiles::unchanged($input, $path, $stat);
            if ($actual !== $expected) {
                throw new PackageError($failure);
            }
        } finally {
            fclose($input);
        }
    }
}
