<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

enum DocumentType: string
{
    case DistributionRoot = 'distribution-root';
    case Catalogue = 'distribution-catalogue';
    case Freshness = 'distribution-freshness';
    case LicensingRoot = 'licensing-root';
    case Grant = 'license-grant';
    case Status = 'license-status';
    case ActivationResponse = 'license-activation-response';
    case Request = 'license-request';

    public function isRoot(): bool
    {
        return $this === self::DistributionRoot || $this === self::LicensingRoot;
    }

    public function isDistribution(): bool
    {
        return match ($this) {
            self::DistributionRoot, self::Catalogue, self::Freshness => true,
            default => false,
        };
    }

    public function bytes(): int
    {
        return match ($this) {
            self::DistributionRoot, self::LicensingRoot => 65_536,
            self::Catalogue => 4_194_304,
            default => 16_384,
        };
    }

    public function nodes(): int
    {
        return match ($this) {
            self::Catalogue => 262_144,
            self::Freshness => 1024,
            default => 4096,
        };
    }

    public function validity(): int
    {
        return 86_400 * match ($this) {
            self::DistributionRoot, self::LicensingRoot => 365,
            self::Catalogue => 30,
            self::Grant => 90,
            self::Status => 7,
            default => 1,
        };
    }

    public function role(): string
    {
        return match ($this) {
            self::DistributionRoot, self::LicensingRoot => 'root',
            self::Catalogue => 'catalogue',
            self::Freshness => 'freshness',
            self::Request => 'request',
            default => 'issuer',
        };
    }
}
