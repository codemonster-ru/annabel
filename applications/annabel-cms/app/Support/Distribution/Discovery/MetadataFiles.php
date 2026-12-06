<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Discovery;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTree;
use Codemonster\Cms\Support\Distribution\Package\PackageWorkspace;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;

final readonly class MetadataFiles
{
    public function __construct(private string $root)
    {
    }

    public function remember(string $bytes): void
    {
        $hash = hash('sha256', $bytes);
        $path = $this->root . '/' . $hash . '.json';
        $workspace = new PackageWorkspace($this->root, PackageKind::METADATA_BYTES);
        try {
            $workspace->locked(function () use ($path, $bytes, $workspace, $hash): void {
                if (PackageFiles::info($path) !== null) {
                    $this->exact($hash, strlen($bytes));

                    return;
                }
                $temp = $workspace->attempt . '/wire.json';
                $workspace->metadata($temp, $bytes);
                PackageTree::protect($temp, 0400);
                if (!@rename($temp, $path)) {
                    throw new ProtocolError('distribution_metadata_unavailable');
                }
                PackageFiles::syncDirectory($this->root);
            });
        } finally {
            $workspace->clean();
        }
    }

    public function exact(string $sha256, int $maxBytes): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $sha256)) {
            throw new ProtocolError('distribution_metadata_unavailable');
        }
        $path = $this->root . '/' . $sha256 . '.json';
        $stat = PackageFiles::file($path);
        if ($stat['uid'] !== PackageFiles::directory($this->root)['uid'] || ($stat['mode'] & 0777) !== 0400
            || $stat['size'] < 1 || $stat['size'] > $maxBytes
        ) {
            throw new ProtocolError('distribution_metadata_unavailable');
        }
        $handle = PackageFiles::open($path, $stat);
        try {
            $body = '';
            $hash = PackageFiles::transfer($handle, $stat['size'], static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            });
            PackageFiles::eof($handle);
            PackageFiles::unchanged($handle, $path, $stat);
            if (!hash_equals($sha256, $hash)) {
                throw new ProtocolError('distribution_metadata_digest');
            }

            return $body;
        } finally {
            fclose($handle);
        }
    }
}
