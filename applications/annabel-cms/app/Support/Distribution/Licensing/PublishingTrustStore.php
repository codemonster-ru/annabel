<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Licensing;

use Closure;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;

/** Close the management projection after verification and before advancing its authority. */
final readonly class PublishingTrustStore implements TrustStore
{
    public function __construct(private TrustStore $store, private Closure $beforeAdvance)
    {
    }

    public function load(): TrustSnapshot
    {
        return $this->store->load();
    }

    public function provision(array $state): TrustSnapshot
    {
        return $this->store->provision($state);
    }

    public function advance(TrustSnapshot $expected, array $state): TrustSnapshot
    {
        // ProtocolFoundation records trusted time before it validates the input.
        // Only a verified authority transition (including exact replay) closes the projection.
        $clockOnly = $state !== $expected->state
            && array_diff_key($state, ['clockFloor' => true]) === array_diff_key($expected->state, ['clockFloor' => true]);
        if (!$clockOnly) {
            ($this->beforeAdvance)();
        }

        return $this->store->advance($expected, $state);
    }
}
