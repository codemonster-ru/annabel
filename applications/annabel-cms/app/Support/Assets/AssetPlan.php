<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

final readonly class AssetPlan
{
    /** @param list<AssetEntry> $entries */
    public function __construct(public string $generation, public array $entries)
    {
        if (!AssetRules::validDigest($generation)) {
            throw new AssetFailure('asset_generation_invalid');
        }
    }
}
