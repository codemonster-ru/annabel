<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Protocol\Wire;

/** An authoritative terminal fact and the response to send after witness confirmation. */
final readonly class TerminalDecision
{
    public function __construct(
        public string $operationId,
        public DecisionAudit $audit,
        public int $decidedAt,
        public bool $deny,
    ) {
        Wire::digest($operationId);
    }
}
