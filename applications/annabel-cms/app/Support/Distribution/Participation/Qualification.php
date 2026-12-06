<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Participation;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;

final class Qualification
{
    /** @return array{cmsVersion: string, releaseSha256: string, composerLockSha256: string, packageLockSha256: string, protocolCapabilities: list<string>, siteProfileId: string} */
    public static function deployment(string $base, string $version, mixed $release, string $profile): array
    {
        $composer = @hash_file('sha256', $base . '/composer.lock');
        $npm = @hash_file('sha256', $base . '/package-lock.json');
        if ($version !== '1.1.0' || !is_string($release) || !preg_match('/\A[a-f0-9]{64}\z/D', $release) || $composer === false || $npm === false) {
            throw new ModuleBootFailure('participation_release_mismatch');
        }

        return [
            'cmsVersion' => $version, 'releaseSha256' => $release, 'composerLockSha256' => $composer, 'packageLockSha256' => $npm,
            'protocolCapabilities' => ['ann-007', 'ann-008-free', 'ann-009-paid', 'participation-v1'],
            'siteProfileId' => $profile,
        ];
    }
}
