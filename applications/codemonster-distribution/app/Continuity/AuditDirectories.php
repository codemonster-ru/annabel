<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;

final readonly class AuditDirectories
{
    public function __construct(public string $access, public string $operations)
    {
        $ingress = PackageFiles::directory($access);
        $private = self::privateDirectory($operations);
        if (($ingress['dev'] === $private['dev'] && $ingress['ino'] === $private['ino'])
            || str_starts_with($operations, rtrim($access, '/') . '/')
            || str_starts_with($access, rtrim($operations, '/') . '/')
        ) {
            throw new ProtocolError('audit_unavailable');
        }
    }

    /** @return array<string|int, int> */
    public static function privateDirectory(string $directory): array
    {
        $stat = PackageFiles::directory($directory);
        if (($stat['mode'] & 07777) !== 0700) {
            throw new ProtocolError('audit_unavailable');
        }

        return $stat;
    }
}
