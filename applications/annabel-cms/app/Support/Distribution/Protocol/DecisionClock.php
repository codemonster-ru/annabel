<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use Psr\Clock\ClockInterface;

final readonly class DecisionClock
{
    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * The caller confirms the local time authority, including after a forward
     * discrepancy. Remote metadata never supplies that confirmation.
     */
    public function sample(?int $floor, bool $authorityConfirmed): int
    {
        $now = $this->clock->now()->getTimestamp();
        if (!$authorityConfirmed || ($floor !== null && $now < $floor - ReferenceProfile::FUTURE_SKEW)) {
            throw new ProtocolError('clock_discrepancy');
        }

        return $floor === null ? $now : max($floor, $now);
    }

    public static function requireIssued(Envelope $document, int $now): void
    {
        if ($document->issuedAt > $now + ReferenceProfile::FUTURE_SKEW) {
            throw new ProtocolError('clock_discrepancy');
        }

        if ($now < $document->notBefore) {
            throw new ProtocolError('document_not_yet_valid');
        }
    }

    public static function requireCurrent(Envelope $document, int $now): void
    {
        self::requireIssued($document, $now);
        if ($now >= $document->expiresAt) {
            throw new ProtocolError('document_expired');
        }
    }
}
