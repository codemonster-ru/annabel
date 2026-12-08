<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Distribution\Continuity\DecisionAudit;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\Publication;
use Codemonster\Distribution\Continuity\TerminalDecision;
use Codemonster\Distribution\Continuity\WitnessedDenial;
use Psr\Clock\ClockInterface;
use stdClass;

final readonly class HolderDirectory
{
    public const MAX_VALIDITY = 30 * 86_400;

    private DecisionClock $decision;

    public function __construct(private Journal $journal, ClockInterface $clock, private bool $clockConfirmed)
    {
        $this->decision = new DecisionClock($clock);
    }

    public function register(string $holder, #[\SensitiveParameter] string $credential, int $validity = self::MAX_VALIDITY, ?DecisionAudit $audit = null): void
    {
        $this->replace($holder, $credential, $validity, null, $audit);
    }

    public function rotate(string $holder, int $expectedGeneration, #[\SensitiveParameter] string $credential, int $validity = self::MAX_VALIDITY, ?DecisionAudit $audit = null): void
    {
        $this->replace($holder, $credential, $validity, Wire::integer($expectedGeneration, 0), $audit);
    }

    public function revoke(string $holder, int $generation, ?DecisionAudit $audit = null): void
    {
        Wire::identity($holder);
        Wire::integer($generation, 0);
        $audit ??= new DecisionAudit('commercial', 'holder_revoke');
        $audit->credential($holder, $generation);
        $this->journal->change('authorization', self::operation('revoke', $holder, $generation), null,
            function (stdClass $state) use ($holder, $generation): Publication {
                $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
                $record = self::record($state, $holder);
                if ($record === null || $record->generation !== $generation) {
                    throw new ProtocolError('conflict');
                }
                if ($record->terminal === 'revoked') {
                    return new Publication();
                }
                self::rememberVerifier($state, $holder, $record);
                $record->terminal = 'revoked';
                $state->holders->$holder = $record;
                self::closeAuthorizations($state, $holder);
                $state->time->floor = $now;

                return new Publication();
            }, $audit);
    }

    public function identify(#[\SensitiveParameter] string $credential): HolderPrincipal
    {
        $verifier = hash('sha256', Wire::digest($credential));
        $principal = $this->journal->inspect(static function (stdClass $state) use ($verifier): HolderPrincipal {
            $match = null;
            foreach ($state->holders as $id => $entry) {
                if (hash_equals(is_string($entry) ? $entry : $entry->verifier, $verifier)) {
                    $match = (string) $id;
                }
            }
            if ($match === null) {
                throw new ProtocolError('not_allowed');
            }
            $record = self::record($state, $match);
            if ($record === null || $record->generation < 1) {
                throw new ProtocolError('not_allowed');
            }
            $principal = new HolderPrincipal($match, $record->generation);
            if ($record->terminal === 'expired') {
                throw new WitnessedDenial($principal->expiryRef());
            }
            if ($record->terminal !== null) {
                throw new ProtocolError('not_allowed');
            }

            return $principal;
        });

        // The shared verifier lookup makes no time decision. A holder can be
        // authenticated or expired only under the journal's write lock.
        return $this->journal->change('authorization', $principal->expiryRef(), null,
            function (stdClass $state) use ($principal): Publication {
                $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
                $authority = $principal->authorize($state, $now);

                return $authority instanceof TerminalDecision ? new Publication(terminal: $authority) : new Publication($principal);
            });
    }

    /** @return array{generation:int,issuedAt:?string,expiresAt:?string,state:string} */
    public function inspect(string $holder): array
    {
        Wire::identity($holder);

        return $this->journal->change('authorization', self::operation('inspect', $holder, 0), null,
            function (stdClass $state) use ($holder): Publication {
                $record = self::record($state, $holder) ?? throw new ProtocolError('not_allowed');
                $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
                $decision = null;
                if ($record->terminal === null) {
                    $principal = new HolderPrincipal($holder, $record->generation);
                    $decision = $principal->authorize($state, $now, denyExpired: false);
                }

                return new Publication(
                    ['generation' => $record->generation, 'issuedAt' => $record->issuedAt === null ? null : IssuerSigner::utc($record->issuedAt),
                        'expiresAt' => $record->expiresAt === null ? null : IssuerSigner::utc($record->expiresAt),
                        'state' => $record->terminal ?? 'active'],
                    terminal: $decision instanceof TerminalDecision ? $decision : null,
                );
            });
    }

    private function replace(string $holder, #[\SensitiveParameter] string $credential, int $validity, ?int $expected, ?DecisionAudit $audit): void
    {
        Wire::identity($holder);
        Wire::integer($validity, 1, self::MAX_VALIDITY);
        $verifier = hash('sha256', Wire::digest($credential));
        $generation = Wire::integer(($expected ?? 0) + 1);
        $audit ??= new DecisionAudit('commercial', $expected === null ? 'holder_create' : 'holder_rotate');
        $audit->credential($holder, $generation);
        $this->journal->change('authorization', self::operation($expected === null ? 'create' : 'rotate', $holder, $generation), null,
            function (stdClass $state) use ($holder, $verifier, $generation, $expected, $validity): Publication {
                $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
                $record = self::record($state, $holder);
                if ($record !== null && $record->generation === $generation && $record->terminal === null && $now < $record->expiresAt
                    && $record->expiresAt - $record->issuedAt === $validity && hash_equals($record->verifier, $verifier)
                ) {
                    return new Publication();
                }
                if ($record?->generation !== $expected || isset($state->operations->{self::verifierKey($verifier)})) {
                    throw new ProtocolError('conflict');
                }
                // Bare historical verifiers were never indexed. Preserve their identity without granting them a new lifetime.
                foreach ($state->holders as $entry) {
                    if (is_string($entry) && hash_equals($entry, $verifier)) {
                        throw new ProtocolError('conflict');
                    }
                }
                if ($record !== null) {
                    self::rememberVerifier($state, $holder, $record);
                    self::closeAuthorizations($state, $holder);
                }
                $record = (object) [
                    'generation' => $generation, 'verifier' => $verifier, 'issuedAt' => $now,
                    'expiresAt' => $now + $validity, 'terminal' => null,
                ];
                $state->holders->$holder = $record;
                self::rememberVerifier($state, $holder, $record);
                $state->time->floor = $now;

                return new Publication();
            }, $audit);
    }

    private static function record(stdClass $state, string $holder): ?stdClass
    {
        $entry = $state->holders->$holder ?? null;

        return is_string($entry) ? (object) [
            'generation' => 0, 'verifier' => $entry, 'issuedAt' => null, 'expiresAt' => null, 'terminal' => 'legacy',
        ] : $entry;
    }

    private static function closeAuthorizations(stdClass $state, string $holder): void
    {
        foreach ($state->approvals as $approval) {
            if ($approval->holder === $holder && $approval->state === 'pending') {
                $approval->state = 'closed';
            }
        }
        foreach ($state->downloads as $download) {
            if (($state->licenses->{$download->licenseId}->holder ?? null) === $holder && $download->state === 'open') {
                $download->state = 'closed';
            }
        }
    }

    private static function rememberVerifier(stdClass $state, string $holder, stdClass $credential): void
    {
        $state->operations->{self::verifierKey($credential->verifier)} = (object) [
            'holderRef' => hash('sha256', 'holder:' . $holder), 'generation' => $credential->generation,
        ];
    }

    private static function verifierKey(string $verifier): string
    {
        return hash('sha256', 'holder-verifier:' . $verifier);
    }

    private static function operation(string $action, string $holder, int $generation): string
    {
        return hash('sha256', 'holder:' . $action . ':' . $holder . ':' . $generation);
    }
}
