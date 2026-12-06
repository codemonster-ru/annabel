<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;

final readonly class WitnessClient implements TrustStore
{
    public function __construct(private LocalRpc $rpc)
    {
    }

    public function load(): TrustSnapshot
    {
        return self::snapshot($this->rpc->call(['action' => 'load']));
    }

    /** @param array<string,mixed> $state */
    public function provision(array $state): TrustSnapshot
    {
        return self::snapshot($this->rpc->call(['action' => 'provision', 'point' => $state]));
    }

    /** @param array<string,mixed> $state */
    public function advance(TrustSnapshot $expected, array $state): TrustSnapshot
    {
        return self::snapshot($this->rpc->call(['action' => 'advance', 'point' => $state,
            'revision' => $expected->revision, 'sha256' => $expected->sha256]));
    }

    private static function snapshot(mixed $reply): TrustSnapshot
    {
        if (!is_array($reply) || !is_array($reply['state'] ?? null)) {
            throw new ProtocolError('continuity_unavailable');
        }

        return new TrustSnapshot(Wire::integer($reply['revision'] ?? null, 1), Wire::digest($reply['sha256'] ?? null), $reply['state']);
    }
}
