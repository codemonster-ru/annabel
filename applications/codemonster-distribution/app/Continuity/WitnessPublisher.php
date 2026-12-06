<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;

final readonly class WitnessPublisher
{
    public function __construct(private TrustStore $store, private Journal $journal)
    {
    }

    /** @param array<string,mixed> $call */
    public function publish(array $call): TrustSnapshot
    {
        $action = $call['action'] ?? null;
        if ($action === 'load' && count($call) === 1) {
            return $this->store->load();
        }
        $point = $call['point'] ?? null;
        if (!is_array($point)) {
            throw new ProtocolError('continuity_unavailable');
        }
        if ($action === 'provision' && ($point['journalSeq'] ?? null) === 0 && count($call) === 2
            && $this->journal->committed($point)
        ) {
            return $this->store->provision($point);
        }
        $current = $this->store->load();
        if ($action !== 'advance' || count($call) !== 4 || $current->revision !== ($call['revision'] ?? null)
            || $current->sha256 !== ($call['sha256'] ?? null)
        ) {
            throw new ProtocolError('continuity_unavailable');
        }
        $codec = new EnvelopeCodec();
        if ($codec->encode((object) $point) === $codec->encode((object) $current->state)) {
            if (!$this->journal->committed($point)) {
                throw new ProtocolError('continuity_unavailable');
            }
            return $current;
        }
        if (($point['journalSeq'] ?? null) !== $current->state['journalSeq'] + 1
            || !$this->journal->committed($point, $current->state['eventSha256'])
        ) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $this->store->advance($current, $point);
    }
}
