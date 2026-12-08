<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Closure;
use stdClass;
use Throwable;

/** Contains only bounded role/action codes and opaque references. */
final class DecisionAudit
{
    private const ROLES = ['unidentified', 'holder', 'commercial', 'authorizer', 'credential_verifier'];
    private const ACTIONS = [
        'holder_create', 'holder_rotate', 'holder_revoke', 'holder_expire',
        'issue', 'renew_windows', 'approve', 'activate', 'renew', 'transfer', 'status', 'deactivate', 'revoke_activation',
        'revoke_license', 'download_grant', 'download_authorize',
    ];
    private const FIELDS = ['actorRole', 'action', 'actorRef', 'subjectRef', 'scopeRef', 'generation', 'credentialGeneration', 'result', 'reason'];

    private ?string $actorRef = null;
    private ?string $subjectRef = null;
    private ?string $scopeRef = null;
    private ?int $generation = null;
    private ?int $credentialGeneration = null;
    private ?string $operationId = null;
    private ?string $requestSha256 = null;
    private ?string $decisionRef = null;
    private bool $reported = false;

    /** @param (Closure(string):void)|null $sink */
    public function __construct(private string $actorRole, private readonly string $action, private readonly ?Closure $sink = null)
    {
        Wire::includes($actorRole, self::ROLES);
        Wire::includes($action, self::ACTIONS);
    }

    public function authenticate(string $holder, int $generation): void
    {
        $this->actorRole = 'holder';
        $this->holder($holder);
        $this->credentialGeneration = $generation;
    }

    public function holder(string $holder): void
    {
        $this->actorRef = hash('sha256', 'holder:' . Wire::identity($holder));
    }

    public function subject(string $holder): void
    {
        $this->subjectRef = hash('sha256', 'holder:' . Wire::identity($holder));
    }

    public function credential(string $holder, int $generation): void
    {
        $this->scopeRef = hash('sha256', 'holder:' . Wire::identity($holder));
        $this->credentialGeneration = $generation;
    }

    public function license(string $id, int $generation): void
    {
        $this->scopeRef = hash('sha256', 'license:' . Wire::identity($id));
        $this->generation = $generation;
    }

    public function operation(string $operationId, ?string $requestSha256): void
    {
        $this->operationId = $operationId;
        $this->requestSha256 = $requestSha256;
    }

    /** The enclosing journal event supplies the authoritative timestamp and correlation refs. */
    public function committed(): stdClass
    {
        return $this->record('committed', null);
    }

    public static function checkCommitted(mixed $value): void
    {
        $record = Wire::object($value, self::FIELDS);
        Wire::includes($record->actorRole, self::ROLES);
        Wire::includes($record->action, self::ACTIONS);
        if ($record->result !== 'committed' || $record->reason !== null || $record->actorRole === 'unidentified'
            || $record->scopeRef === null || ($record->generation === null && $record->credentialGeneration === null)
            || ($record->actorRole === 'holder' && ($record->actorRef === null || $record->credentialGeneration === null))
        ) {
            throw new ProtocolError('continuity_unavailable');
        }
        foreach ([$record->actorRef, $record->subjectRef, $record->scopeRef] as $ref) {
            if ($ref !== null) {
                Wire::digest($ref);
            }
        }
        foreach ([$record->generation, $record->credentialGeneration] as $generation) {
            if ($generation !== null) {
                Wire::integer($generation, 0);
            }
        }
    }

    public function replay(): void
    {
        $this->report('unchanged', null);
    }

    /** An outage or refusal never adds a domain commit to the witness history. */
    public function refused(Throwable $error): void
    {
        if ($error instanceof WitnessedDenial) {
            $this->decisionRef = $error->decisionRef;
        }
        $reason = $error instanceof ProtocolError || $error instanceof WitnessedDenial ? $error->getMessage() : '';
        $reason = match (true) {
            $reason === 'conflict' => 'conflict',
            $reason === 'clock_discrepancy' => 'clock_discrepancy',
            $reason === 'document_expired' => 'expired',
            in_array($reason, [
                'not_allowed', 'document_not_yet_valid', 'invalid_holder_approval', 'entitlement_required',
                'entitlement_release_ineligible', 'activation_binding_mismatch', 'license_binding_mismatch', 'not_found',
            ], true) => 'not_allowed',
            str_starts_with($reason, 'invalid_'), $reason === 'noncanonical_json' => 'invalid_request',
            default => 'unavailable',
        };
        $this->report($reason === 'unavailable' ? 'unavailable' : 'refused', $reason);
    }

    private function report(string $result, ?string $reason): void
    {
        if ($this->reported) {
            return;
        }
        $this->reported = true;
        $record = $this->record($result, $reason);
        $record->at = gmdate('Y-m-d\TH:i:s\Z');
        $record->operationId = $this->operationId;
        $record->requestSha256 = $this->requestSha256;
        $record->decisionRef = $this->decisionRef;
        $line = 'distribution_decision ' . json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if ($this->sink === null) {
            error_log($line);
        } else {
            try {
                ($this->sink)($line);
            } catch (Throwable $failure) {
                throw new ProtocolError('audit_unavailable', previous: $failure);
            }
        }
    }

    private function record(string $result, ?string $reason): stdClass
    {
        return (object) [
            'actorRole' => $this->actorRole, 'action' => $this->action, 'actorRef' => $this->actorRef,
            'subjectRef' => $this->subjectRef, 'scopeRef' => $this->scopeRef, 'generation' => $this->generation, 'credentialGeneration' => $this->credentialGeneration,
            'result' => $result, 'reason' => $reason,
        ];
    }
}
