<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;

/**
 * Parses the pinned intake from the same open stream and hashes the bytes it consumes.
 *
 * @phpstan-import-type Inventory from PackageTree
 */
final class ArchiveReader
{
    /**
     * @param resource $intake
     * @return Inventory
     */
    public function extract($intake, PackageTarget $target, PackageWorkspace $workspace, string $root): array
    {
        $hash = hash_init('sha256');
        $read = static function (int $length, string $failure = 'package_body_truncated') use ($intake, $hash): string {
            $bytes = PackageFiles::read($intake, $length, $failure);
            hash_update($hash, $bytes);

            return $bytes;
        };

        $wrapperHeader = UstarHeader::read($read(UstarHeader::BLOCK, 'package_header_truncated'));
        if ($wrapperHeader->name !== 'package.json' || $wrapperHeader->directory) {
            throw new PackageError('package_wrapper_first');
        }
        if ($wrapperHeader->bytes < 1 || $wrapperHeader->bytes > ReferenceProfile::WRAPPER_BYTES) {
            throw new PackageError('package_wrapper_limit');
        }
        $wrapper = $read($wrapperHeader->bytes);
        if ($read(UstarHeader::padding($wrapperHeader->bytes)) !== str_repeat(UstarHeader::ZERO, UstarHeader::padding($wrapperHeader->bytes))) {
            throw new PackageError('package_padding_invalid');
        }
        try {
            (new EnvelopeCodec())->wrapper($wrapper);
        } catch (ProtocolError $error) {
            throw new PackageError('package_wrapper_invalid', previous: $error);
        }
        if ($wrapper !== $target->wrapper) {
            throw new PackageError('package_wrapper_mismatch');
        }
        $artifact = UstarHeader::read($read(UstarHeader::BLOCK, 'package_header_truncated'));
        if ($artifact->name !== 'artifact' || !$artifact->directory) {
            throw new PackageError('package_artifact_root');
        }

        $workspace->directory($root);
        $entries = [];
        $previous = '';
        $layout = new PackageLayout($target->kind, $target->subtree);
        $zero = str_repeat(UstarHeader::ZERO, UstarHeader::BLOCK);
        while (($raw = $read(UstarHeader::BLOCK, 'package_header_truncated')) !== $zero) {
            $header = UstarHeader::read($raw);
            if (!str_starts_with($header->name, 'artifact/') || $header->name === 'artifact/') {
                throw new PackageError('package_path_invalid');
            }
            $path = substr($header->name, strlen('artifact/'));
            $layout->add($path, $header->directory, $header->bytes);
            if (strcmp($path, $previous) <= 0) {
                throw new PackageError('package_order');
            }

            $previous = $path;
            $output = $root . '/' . $path;
            if ($header->directory) {
                $workspace->directory($output);
                $digest = null;
            } else {
                $file = $workspace->file($output, $header->bytes);
                try {
                    $digest = PackageFiles::transfer($intake, $header->bytes, static function (string $chunk) use ($file): void {
                        PackageFiles::write($file, $chunk);
                    }, $hash);
                    PackageFiles::sync($file);
                } finally {
                    fclose($file);
                }
                $padding = UstarHeader::padding($header->bytes);
                if ($read($padding) !== str_repeat(UstarHeader::ZERO, $padding)) {
                    throw new PackageError('package_padding_invalid');
                }
            }

            $entries[$path] = ['bytes' => $header->bytes, 'sha256' => $digest];
        }
        if ($read(UstarHeader::BLOCK, 'package_header_truncated') !== $zero) {
            throw new PackageError('package_end_blocks');
        }
        PackageFiles::eof($intake);
        if (hash_final($hash) !== $target->archiveSha256) {
            throw new PackageError('package_intake_changed');
        }

        return $entries;
    }
}
