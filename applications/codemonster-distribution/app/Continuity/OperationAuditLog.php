<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Package\PackageError;
use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;

final readonly class OperationAuditLog
{
    public function __construct(private string $directory)
    {
    }

    public function append(string $line): void
    {
        $owner = AuditDirectories::privateDirectory($this->directory)['uid'];
        $path = $this->directory . '/operation-' . gmdate('Y-m-d') . '.log';
        $handle = null;
        $created = false;
        if (PackageFiles::info($path) === null) {
            try {
                $handle = PackageFiles::create($path);
                $created = true;
            } catch (PackageError $error) {
                if (PackageFiles::info($path) === null) {
                    throw $error;
                }
            }
        }
        if ($handle === null) {
            PackageFiles::file($path);
            $handle = @fopen($path, 'r+b');
        }
        if ($handle === false) {
            throw new ProtocolError('audit_unavailable');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new ProtocolError('audit_unavailable');
            }
            $opened = fstat($handle);
            $current = PackageFiles::file($path);
            if ($opened === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
                || $current['uid'] !== $owner || ($current['mode'] & 0177) !== 0 || fseek($handle, 0, SEEK_END) !== 0
            ) {
                throw new ProtocolError('audit_unavailable');
            }
            PackageFiles::write($handle, $line . "\n");
            PackageFiles::sync($handle);
        } finally {
            fclose($handle);
        }
        if ($created) {
            PackageFiles::syncDirectory($this->directory);
        }
    }
}
