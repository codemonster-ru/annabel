<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

/**
 * Operator protocol API. Inputs are exact wire bytes and confirmed local
 * authority. Accepted metadata is not an admission or lifecycle permission.
 */
final readonly class ProtocolFoundation
{
    private EnvelopeCodec $codec;

    private DistributionFloors $distribution;

    private OfflineRequest $offline;

    public function __construct(private Scope $scope, private DecisionClock $clock, private TrustStore $store)
    {
        $this->codec = new EnvelopeCodec();
        $this->distribution = new DistributionFloors($this->codec);
        $this->offline = new OfflineRequest($this->codec, $scope);
    }

    /**
     * Pins are obtained by the operator out of band. This is explicit and
     * only permitted in a newly provisioned area.
     *
     * @param array{sha256: string, bytes: int} $distributionPin
     * @param array{sha256: string, bytes: int} $licensingPin
     */
    public function provision(
        string $distributionRoot,
        array $distributionPin,
        string $licensingRoot,
        array $licensingPin,
        bool $clockConfirmed,
    ): TrustSnapshot {
        $now = $this->clock->sample(null, $clockConfirmed);
        $distribution = $this->scoped($distributionRoot, DocumentType::DistributionRoot);
        $licensing = $this->scoped($licensingRoot, DocumentType::LicensingRoot);
        TrustVerifier::bootstrap($distribution, $distributionPin, $now);
        TrustVerifier::bootstrap($licensing, $licensingPin, $now);
        $keys = self::withBindings(TrustVerifier::bindings($distribution), $licensing);

        return $this->store->provision([
            'scope' => $this->scope->identity(),
            'clockFloor' => $now,
            'roots' => [
                $distribution->type->value => self::rootEntry($distribution),
                $licensing->type->value => self::rootEntry($licensing),
            ],
            'keys' => $keys,
            'freshness' => null,
            'catalogue' => null,
            'releases' => [],
            'licenses' => [],
        ]);
    }

    /**
     * The caller confirms the exact end of the chain out of band.
     * A full batch requires another attempt even at an active root.
     *
     * @param iterable<string> $successors
     * @param array{sha256: string, bytes: int}|null $confirmedHead
     *
     * @return array{accepted: int, rootVersion: int, complete: bool}
     */
    public function rotate(
        DocumentType $type,
        iterable $successors,
        ?array $confirmedHead,
        bool $clockConfirmed,
    ): array {
        if (!$type->isRoot()) {
            throw new ProtocolError('invalid_document_type');
        }

        $accepted = 0;
        foreach ($successors as $bytes) {
            [$snapshot, $now] = $this->decision($clockConfirmed);
            $state = $snapshot->state;
            $previous = $this->root($snapshot, $type, requireHead: false);
            $next = $this->scoped($bytes, $type);
            TrustVerifier::rotate($previous, $next, $now);

            $state['keys'] = self::withBindings($state['keys'], $next);
            $state['roots'][$type->value] = self::rootEntry($next, $state['roots'][$type->value]['history']);
            $this->store->advance($snapshot, $state);
            ++$accepted;

            if ($accepted === ReferenceProfile::ROOT_STEPS) {
                return ['accepted' => $accepted, 'rootVersion' => $next->signed->rootVersion, 'complete' => false];
            }
        }

        [$snapshot, $now] = $this->decision($clockConfirmed);
        $root = $this->root($snapshot, $type, requireHead: false);
        if ($confirmedHead !== null) {
            if (!$root->matchesReference($confirmedHead)) {
                throw new ProtocolError('root_head_mismatch');
            }
            DecisionClock::requireCurrent($root, $now);
        }

        $state = $snapshot->state;
        $state['roots'][$type->value]['head'] = $confirmedHead !== null;
        $this->store->advance($snapshot, $state);

        return ['accepted' => $accepted, 'rootVersion' => $root->signed->rootVersion, 'complete' => $confirmedHead !== null];
    }

    /** @return array{bytes: int, sha256: string, sequence: int} Exact expected catalogue reference. */
    public function acceptFreshness(string $bytes, bool $clockConfirmed): array
    {
        [$snapshot, $now] = $this->decision($clockConfirmed);
        $root = $this->root($snapshot, DocumentType::DistributionRoot);
        $document = $this->scoped($bytes, DocumentType::Freshness);
        $deadline = TrustVerifier::leaf($root, $document, $now);

        $state = $snapshot->state;
        $this->distribution->observeFreshness($state, $document, $root, $deadline);
        $this->store->advance($snapshot, $state);

        return get_object_vars($document->signed->catalogue);
    }

    /** @return array{sha256: string, expiresAt: int, revision: int} */
    public function acceptCatalogue(string $bytes, string $freshnessBytes, bool $clockConfirmed): array
    {
        [$snapshot, $now] = $this->decision($clockConfirmed);
        $root = $this->root($snapshot, DocumentType::DistributionRoot);
        $freshness = $this->scoped($freshnessBytes, DocumentType::Freshness);
        $catalogue = $this->scoped($bytes, DocumentType::Catalogue);

        $freshnessDeadline = TrustVerifier::leaf($root, $freshness, $now);
        $catalogueDeadline = TrustVerifier::leaf($root, $catalogue, $now);
        if ($freshness->signed->rootVersion !== $root->signed->rootVersion
            || $freshness->expiresAt > min($freshnessDeadline, $catalogueDeadline)
        ) {
            throw new ProtocolError('freshness_authority_mismatch');
        }

        $state = $snapshot->state;
        $this->distribution->observeCatalogue($state, $catalogue, $freshness);
        $updated = $this->store->advance($snapshot, $state);

        return ['sha256' => $catalogue->sha256, 'expiresAt' => $freshnessDeadline, 'revision' => $updated->revision];
    }

    /** @param array{activationId: string, activationGeneration: int}|null $previous */
    public function createRequest(LicenseBinding $binding, string $action, ?array $previous, bool $clockConfirmed): string
    {
        [$snapshot, $now] = $this->decision($clockConfirmed);
        $root = $this->root($snapshot, DocumentType::LicensingRoot);
        DecisionClock::requireCurrent($root, $now);

        $request = $this->offline->sign($binding, $action, $previous, $now);
        $this->store->advance($snapshot, $snapshot->state);

        return $request;
    }

    /** Verifies the two independent proofs. One-time consumption belongs to the issuer. */
    public function verifyApprovedRequest(string $bytes, HolderApproval $approval, string $holderId, bool $clockConfirmed): string
    {
        [$snapshot, $now] = $this->decision($clockConfirmed);
        DecisionClock::requireCurrent($this->root($snapshot, DocumentType::LicensingRoot), $now);
        $verified = $this->offline->verify($bytes, $now);
        self::requireEphemeral($snapshot, $verified);
        $approval->check($verified, $holderId, $now);
        $this->store->advance($snapshot, $snapshot->state);

        return $verified->sha256;
    }

    /** Records a signed status, including a terminal status with no fresh grant. */
    public function acceptStatus(string $bytes, LicenseBinding $binding, bool $clockConfirmed): TrustSnapshot
    {
        [$snapshot, $now] = $this->decision($clockConfirmed);
        $document = $this->scoped($bytes, DocumentType::Status);
        $binding->check($document);
        TrustVerifier::leaf($this->root($snapshot, DocumentType::LicensingRoot), $document, $now);

        $state = $snapshot->state;
        LicenseFloors::observe($state, $document);

        return $this->store->advance($snapshot, $state);
    }

    /** Imports three separately supplied offline envelopes using the original pending request. */
    public function acceptActivationResponse(
        string $pendingRequest,
        LicenseBinding $binding,
        string $response,
        string $grant,
        string $status,
        bool $clockConfirmed,
    ): TrustSnapshot {
        return $this->acceptResponse(
            $pendingRequest,
            $binding,
            $this->scoped($response, DocumentType::ActivationResponse),
            $this->scoped($grant, DocumentType::Grant),
            $this->scoped($status, DocumentType::Status),
            $clockConfirmed,
        );
    }

    public function acceptActivationFrame(
        string $pendingRequest,
        LicenseBinding $binding,
        string $frame,
        bool $clockConfirmed,
    ): TrustSnapshot {
        $documents = $this->codec->activationFrame($frame);
        foreach ($documents as $document) {
            $this->scope->check($document);
        }

        return $this->acceptResponse($pendingRequest, $binding, $documents['response'], $documents['grant'], $documents['status'], $clockConfirmed);
    }

    private function acceptResponse(
        string $pendingRequest,
        LicenseBinding $binding,
        Envelope $response,
        Envelope $grant,
        Envelope $status,
        bool $clockConfirmed,
    ): TrustSnapshot {
        [$snapshot, $now] = $this->decision($clockConfirmed);
        $root = $this->root($snapshot, DocumentType::LicensingRoot);
        $request = $this->offline->verify($pendingRequest, $now);
        self::requireEphemeral($snapshot, $request);
        $binding->check($request);

        foreach ([$response, $grant, $status] as $document) {
            $binding->check($document);
            TrustVerifier::leaf($root, $document, $now);
            if ($document->signed->activationId !== $response->signed->activationId
                || $document->signed->activationGeneration !== $response->signed->activationGeneration
            ) {
                throw new ProtocolError('license_binding_mismatch');
            }
        }

        $result = $response->signed;
        if ($result->requestDigest !== $request->sha256 || $result->nonce !== $request->signed->nonce
            || $result->action !== $request->signed->action
            || $response->issuedAt < $request->issuedAt || $response->expiresAt > $request->expiresAt
            || Wire::ref($result->grant, DocumentType::Grant->bytes()) !== $grant->reference()
            || Wire::ref($result->status, DocumentType::Status->bytes()) !== $status->reference()
            || $status->signed->state !== 'active' || $status->signed->grantSerial !== $grant->signed->grantSerial
        ) {
            throw new ProtocolError('activation_response_mismatch');
        }

        $previous = $request->signed->previous;
        if ($previous !== null) {
            $expected = $previous->activationGeneration + ($result->action === 'transfer' ? 1 : 0);
            if ($result->activationId !== $previous->activationId || $result->activationGeneration !== $expected) {
                throw new ProtocolError('activation_response_mismatch');
            }
        }

        $state = $snapshot->state;
        LicenseFloors::observeActivation($state, $request, $response, $grant, $status);

        return $this->store->advance($snapshot, $state);
    }

    private function scoped(string $bytes, DocumentType $type): Envelope
    {
        $document = $this->codec->decode($bytes, $type);
        $this->scope->check($document);

        return $document;
    }

    private function root(TrustSnapshot $snapshot, DocumentType $type, bool $requireHead = true): Envelope
    {
        $entry = $snapshot->state['roots'][$type->value] ?? null;
        if (!is_array($entry) || !is_string($entry['bytes'] ?? null)) {
            throw new ProtocolError('trust_root_missing');
        }
        if ($requireHead && ($entry['head'] ?? false) !== true) {
            throw new ProtocolError('trust_chain_incomplete');
        }

        return $this->scoped($entry['bytes'], $type);
    }

    /**
     * @param array<int, array{epoch: int, sha256: string, bytes: int}> $history
     * @return array{bytes: string, head: bool, history: array<int, array{epoch: int, sha256: string, bytes: int}>}
     */
    private static function rootEntry(Envelope $document, array $history = []): array
    {
        $history[$document->signed->rootVersion] = ['epoch' => $document->signed->epoch, ...$document->reference()];

        return ['bytes' => $document->bytes, 'head' => false, 'history' => $history];
    }

    private static function requireEphemeral(TrustSnapshot $snapshot, Envelope $request): void
    {
        if (isset($snapshot->state['keys'][array_key_first($request->signatures)])) {
            throw new ProtocolError('request_key_role_conflict');
        }
    }

    /** @return array{TrustSnapshot, int} */
    private function decision(bool $confirmed): array
    {
        $snapshot = $this->store->load();
        if (($snapshot->state['scope'] ?? null) !== $this->scope->identity() || !is_int($snapshot->state['clockFloor'] ?? null)) {
            throw new ProtocolError('trust_state_scope_mismatch');
        }

        $now = $this->clock->sample($snapshot->state['clockFloor'], $confirmed);
        if ($now > $snapshot->state['clockFloor']) {
            $state = $snapshot->state;
            $state['clockFloor'] = $now;
            $snapshot = $this->store->advance($snapshot, $state);
        }

        return [$snapshot, $now];
    }

    /**
     * @param array<string, string> $bindings
     * @return array<string, string>
     */
    private static function withBindings(array $bindings, Envelope $root): array
    {
        foreach (TrustVerifier::bindings($root) as $kid => $role) {
            if (isset($bindings[$kid]) && $bindings[$kid] !== $role) {
                throw new ProtocolError('key_role_reassignment');
            }

            $bindings[$kid] = $role;
        }

        return $bindings;
    }
}
