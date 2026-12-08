<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

/** Durable bytes are public signed documents or redacted records, never bearer material. */
final readonly class Publication
{
    public function __construct(
        #[\SensitiveParameter] public mixed $reply = null,
        public ?string $durable = null,
        public ?TerminalDecision $terminal = null,
    ) {
    }
}
