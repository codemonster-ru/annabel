<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

/** Local storage revision and its independently anchored digest. */
final readonly class TrustSnapshot
{
    /** @param array<string, mixed> $state */
    public function __construct(public int $revision, public string $sha256, public array $state)
    {
    }
}
