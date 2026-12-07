<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Distribution\Continuity\DecisionAudit;
use Codemonster\Distribution\Continuity\TerminalDecision;
use Codemonster\Distribution\Continuity\WitnessedDenial;
use stdClass;

/** Internal non-secret result of holder authentication. */
final readonly class HolderPrincipal
{
    public function __construct(public string $id, public int $generation)
    {
    }

    /** Evaluate under the issuer's write lock before any response or business mutation. */
    public function authorize(stdClass $state, int $now, bool $denyExpired = true): int|TerminalDecision
    {
        $record = $state->holders->{$this->id} ?? null;
        if (!$record instanceof stdClass || $record->generation !== $this->generation) {
            throw new ProtocolError('not_allowed');
        }
        if ($record->terminal === 'expired') {
            throw new WitnessedDenial($this->expiryRef());
        }
        if ($record->terminal !== null || $now < $record->issuedAt) {
            throw new ProtocolError('not_allowed');
        }
        if ($now < $record->expiresAt) {
            return $record->expiresAt;
        }

        $record->terminal = 'expired';
        $state->time->floor = $now;
        $audit = new DecisionAudit('credential_verifier', 'holder_expire');
        $audit->credential($this->id, $this->generation);

        return new TerminalDecision($this->expiryRef(), $audit, $now, $denyExpired);
    }

    public function expiryRef(): string
    {
        return hash('sha256', 'holder:expire:' . $this->id . ':' . $this->generation);
    }
}
