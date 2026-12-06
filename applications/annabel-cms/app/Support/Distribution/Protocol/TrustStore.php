<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

interface TrustStore
{
    /** @param array<string, mixed> $state */
    public function provision(array $state): TrustSnapshot;

    public function load(): TrustSnapshot;

    /** @param array<string, mixed> $state */
    public function advance(TrustSnapshot $expected, array $state): TrustSnapshot;
}
