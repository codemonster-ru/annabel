<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Licensing\Entitlement;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\HolderApproval;
use Codemonster\Cms\Support\Distribution\Protocol\LicenseBinding;
use Codemonster\Cms\Support\Distribution\Protocol\OfflineRequest;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\TrustVerifier;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Distribution\Continuity\DecisionAudit;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\Publication;
use Codemonster\Distribution\Continuity\TerminalDecision;
use Psr\Clock\ClockInterface;
use stdClass;

/** Issuer-only service. HTTP or operator adapters authenticate the holder and commercial operator before calling it. */
final readonly class LicensingIssuer
{
    private EnvelopeCodec $codec;
    private OfflineRequest $offline;
    private DecisionClock $decision;

    public function __construct(
        private Journal $journal,
        private Scope $scope,
        private IssuerSigner $signer,
        ClockInterface $clock,
        private bool $clockConfirmed,
        private ?int $statusLifetime = null,
    ) {
        if ($statusLifetime !== null) {
            Wire::integer($statusLifetime, 1, DocumentType::Status->validity());
        }
        $this->codec = new EnvelopeCodec();
        $this->offline = new OfflineRequest($this->codec, $scope);
        $this->decision = new DecisionClock($clock);
        $scope->check($signer->root);
    }

    public function publishRoot(): void
    {
        $root = $this->signer->root;
        $this->journal->change('metadata', $root->sha256, null, function (stdClass $state) use ($root): Publication {
            $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
            DecisionClock::requireCurrent($root, $now);
            $previous = $state->roots->licensing ?? null;
            if ($previous === null) {
                TrustVerifier::bootstrap($root, $root->reference(), $now);
            } elseif ($previous !== $root->bytes) {
                TrustVerifier::rotate($this->codec->decode($previous, DocumentType::LicensingRoot), $root, $now);
            }
            if (isset($state->roots->distribution) && array_intersect_key(TrustVerifier::bindings($root),
                TrustVerifier::bindings($this->codec->decode($state->roots->distribution, DocumentType::DistributionRoot)))) {
                throw new ProtocolError('trust_scope_mismatch');
            }
            IssuerCatalogue::rememberRoot($state, 'licensing', $root);
            $state->time->floor = $now;

            return new Publication(durable: $root->bytes);
        });
    }

    /** Commercial operator authority, separate from a holder's activation authorization. */
    public function issue(string $licenseId, string $holder, stdClass $commercialTerms, ?DecisionAudit $audit = null): void
    {
        Wire::identity($licenseId);
        Wire::identity($holder);
        $terms = LicenseTerms::read($commercialTerms);
        $audit ??= new DecisionAudit('commercial', 'issue');
        $this->journal->change('license', $this->op('issue', $holder, $licenseId), null, function (stdClass $state) use ($licenseId, $holder, $terms, $audit): Publication {
            $now = $this->now($state);
            IssuerCatalogue::target($state, $terms->productId, $terms->baseTargetRef, $now);
            if (!isset($state->holders->$holder)) {
                throw new ProtocolError('not_allowed');
            }
            if (isset($state->licenses->$licenseId)) {
                throw new ProtocolError('conflict');
            }
            $audit->license($licenseId, 0);
            $state->licenses->$licenseId = (object) [
                'id' => $licenseId, 'holder' => $holder, 'terms' => $terms, 'activationId' => bin2hex(random_bytes(16)),
                'generation' => 0, 'serial' => 0, 'sequence' => 0, 'revoked' => false, 'slots' => new stdClass(),
            ];
            $state->time->floor = $now;

            return new Publication();
        }, $audit);
    }

    /** Explicit commercial decision. Renewal itself never extends purchased windows. */
    public function replaceTerms(string $licenseId, string $holder, stdClass $newTerms, ?DecisionAudit $audit = null): void
    {
        $terms = LicenseTerms::read($newTerms);
        $audit ??= new DecisionAudit('commercial', 'renew_windows');
        $this->journal->change('license', $this->op('terms', $holder, $licenseId), null, function (stdClass $state) use ($licenseId, $holder, $terms, $audit): Publication {
            $now = $this->now($state);
            $license = $this->owned($state, $holder, $licenseId, $terms->productId);
            $audit->license($license->id, $license->generation);
            if ($license->revoked || $license->terms->baseTargetRef !== $terms->baseTargetRef) {
                throw new ProtocolError('not_allowed');
            }
            $license->terms = $terms;
            $this->invalidate($state, $licenseId);
            $state->time->floor = $now;

            return new Publication();
        }, $audit);
    }

    /** Holder is authenticated by the private authority channel, which independently presents the approved digest. */
    public function approve(string $holder, string $requestBytes, string $approvedDigest, int $notAfter, ?DecisionAudit $audit = null): void
    {
        $audit ??= new DecisionAudit('commercial', 'approve');
        Wire::identity($holder);
        Wire::digest($approvedDigest);
        $this->journal->change('authorization', $this->op('approve', $holder, $approvedDigest), $approvedDigest,
            function (stdClass $state) use ($holder, $requestBytes, $approvedDigest, $notAfter, $audit): Publication {
                $now = $this->now($state);
                $request = $this->request($state, $requestBytes, $now);
                $body = $request->signed;
                $license = $this->owned($state, $holder, $body->licenseId, $body->productId);
                $audit->license($license->id, $license->generation);
                $audit->subject($holder);
                if ($license->revoked || !hash_equals($approvedDigest, $request->sha256)) {
                    throw new ProtocolError('not_allowed');
                }
                $current = $state->approvals->$approvedDigest ?? null;
                if ($current !== null) {
                    if ($current->state !== 'pending' || $current->holder !== $holder || $current->deadline <= $now) {
                        throw new ProtocolError('not_allowed');
                    }
                    return new Publication();
                }
                $deadline = min($notAfter, $request->expiresAt);
                $approval = new HolderApproval($holder, $this->scope->issuerId,
                    new LicenseBinding($body->productId, $body->licenseId, $body->installationId), $body->action, $approvedDigest,
                    IssuerSigner::utc($now), IssuerSigner::utc($deadline));
                $approval->check($request, $holder, $now);
                $state->approvals->$approvedDigest = (object) [
                    'holder' => $holder, 'licenseId' => $body->licenseId, 'product' => $body->productId,
                    'installation' => $body->installationId, 'action' => $body->action, 'issued' => $now,
                    'deadline' => $deadline, 'state' => 'pending',
                ];
                $state->time->floor = $now;

                return new Publication();
            }, $audit);
    }

    public function activation(string|HolderPrincipal $authority, string $action, string $bytes, ?DecisionAudit $audit = null): string
    {
        $holder = self::holderId($authority);
        $audit ??= self::operationAudit($authority, $action);
        $body = $this->codec->decode($bytes, DocumentType::Request)->signed;
        $key = $this->op($action, $holder, $body->requestId);
        $digest = hash('sha256', $bytes);

        return $this->journal->change('activation', $key, $digest, function (stdClass $state) use ($action, $holder, $bytes, $key, $digest, $authority, $audit): Publication {
            $now = $this->now($state);
            if ($authority instanceof HolderPrincipal) {
                $decision = $authority->authorize($state, $now);
                if ($decision instanceof TerminalDecision) {
                    return new Publication(terminal: $decision);
                }
            }
            $request = $this->request($state, $bytes, $now);
            $body = $request->signed;
            $license = $this->owned($state, $holder, $body->licenseId, $body->productId);
            $audit->license($license->id, $license->generation);
            if ($body->action !== $action || $license->revoked) {
                throw new ProtocolError('not_allowed');
            }
            $old = $this->retry($state, $key, $digest);
            if ($old !== null) {
                $this->requireReceiptCurrent($old, $license, $now, true);
                return new Publication($old->bytes);
            }
            $approval = $state->approvals->$digest ?? null;
            if ($approval === null || $approval->state !== 'pending' || $approval->holder !== $holder) {
                throw new ProtocolError('not_allowed');
            }
            (new HolderApproval($approval->holder, $this->scope->issuerId,
                new LicenseBinding($approval->product, $approval->licenseId, $approval->installation), $approval->action, $digest,
                IssuerSigner::utc($approval->issued), IssuerSigner::utc($approval->deadline)))->check($request, $holder, $now);
            $approval->state = 'consumed';
            $slot = $this->advanceSlot($state, $license, $body);
            $audit->license($license->id, $slot->generation);
            $license->serial = Wire::integer($license->serial + 1);
            $slot->serial = $license->serial;
            $grant = $this->signer->leaf(DocumentType::Grant, $this->binding($license, $slot) + [
                'grantSerial' => $slot->serial, 'model' => $license->terms->model, 'baseTargetRef' => $license->terms->baseTargetRef,
                'rights' => $license->terms->rights, 'updateWindow' => $license->terms->updateWindow, 'supportWindow' => $license->terms->supportWindow,
            ], $now);
            $slot->grant = $grant->bytes;
            $status = $this->signStatus($license, $slot, $now);
            $response = $this->signer->leaf(DocumentType::ActivationResponse, $this->binding($license, $slot) + [
                'requestDigest' => $digest, 'nonce' => $body->nonce, 'action' => $action,
                'grant' => (object) $grant->reference(), 'status' => (object) $status->reference(),
            ], $now, $request->expiresAt);
            $frame = $this->codec->encode((object) [
                'response' => json_decode($response->bytes, false, 32, JSON_THROW_ON_ERROR),
                'grant' => json_decode($grant->bytes, false, 32, JSON_THROW_ON_ERROR),
                'status' => json_decode($status->bytes, false, 32, JSON_THROW_ON_ERROR),
            ]);
            $this->remember($state, $key, $digest, $slot, $frame, min($response->expiresAt, $grant->expiresAt, $status->expiresAt));
            $state->time->floor = $now;

            return new Publication($frame, $frame);
        }, $audit);
    }

    public function status(HolderPrincipal $authority, string $body, ?DecisionAudit $audit = null): string
    {
        return $this->manage($authority, 'status', $body, $audit);
    }

    public function deactivate(string|HolderPrincipal $authority, string $body, ?DecisionAudit $audit = null): string
    {
        return $this->manage($authority, 'deactivate', $body, $audit);
    }

    /** Revocation is an issuer operator action. An activation revoke pins the exact expected active generation. */
    public function revoke(string $licenseId, string $product, string $scope, ?int $generation, string $operationId, ?DecisionAudit $audit = null): void
    {
        Wire::identity($licenseId);
        Wire::product($product);
        Wire::includes($scope, ['activation', 'license']);
        $audit ??= new DecisionAudit('commercial', 'revoke_' . $scope);
        $this->journal->change('license', Wire::digest($operationId), null, function (stdClass $state) use ($licenseId, $product, $scope, $generation, $audit): Publication {
            $now = $this->now($state);
            $license = $state->licenses->$licenseId ?? null;
            $slot = $license === null ? null : self::slot($license, $license->generation);
            if ($license === null || $license->terms->productId !== $product) {
                throw new ProtocolError('not_allowed');
            }
            $audit->license($license->id, $license->generation);
            if ($license->revoked || ($scope === 'activation' && ($license->generation !== $generation
                || $slot === null || $slot->state !== 'active'))) {
                throw new ProtocolError('not_allowed');
            }
            $license->revoked = $scope === 'license';
            if ($slot !== null && $slot->state === 'active') {
                $slot->state = 'revoked';
                $slot->revocationScope = $scope;
            }
            $this->invalidate($state, $licenseId);
            $state->time->floor = $now;

            return new Publication();
        }, $audit);
    }

    /** @return array{targetRef:string,archiveSha256:string,expiresAt:string,token:string} */
    public function issueDownload(HolderPrincipal $authority, string $bytes, ?DecisionAudit $audit = null): array
    {
        $holder = $authority->id;
        $audit ??= self::operationAudit($authority, 'download_grant');
        $body = $this->managementBody($bytes, ['targetRef', 'archiveSha256']);
        $key = $this->op('download-grant', $holder, $body->requestId);
        $digest = hash('sha256', $bytes);
        Wire::digest($body->targetRef);
        Wire::digest($body->archiveSha256);

        return $this->journal->change('authorization', $key, $digest, function (stdClass $state) use ($holder, $body, $key, $digest, $authority, $audit): Publication {
            $now = $this->now($state);
            $holderDeadline = $authority->authorize($state, $now);
            if ($holderDeadline instanceof TerminalDecision) {
                return new Publication(terminal: $holderDeadline);
            }
            [$license, $slot] = $this->authorizedSlot($state, $holder, $body, $audit);
            $old = $this->retry($state, $key, $digest);
            if ($old !== null) {
                throw new ProtocolError('conflict');
            }
            $deadline = min($holderDeadline,
                $this->downloadDeadline($state, $license, $slot, $body->targetRef, $body->archiveSha256, $now));
            $token = bin2hex(random_bytes(32));
            $verifier = hash('sha256', $token);
            foreach ($state->downloads as $record) {
                if ($record->licenseId === $license->id && $record->generation === $slot->generation && $record->targetRef === $body->targetRef) {
                    $record->state = 'closed';
                }
            }
            $state->downloads->$verifier = (object) [
                'product' => $body->productId, 'targetRef' => $body->targetRef, 'archiveSha256' => $body->archiveSha256,
                'licenseId' => $license->id, 'activationId' => $license->activationId, 'generation' => $slot->generation,
                'deadline' => $deadline, 'uses' => 0, 'state' => 'open',
            ];
            $this->remember($state, $key, $digest, $slot, null, $deadline);
            $state->time->floor = $now;

            return new Publication(['targetRef' => $body->targetRef, 'archiveSha256' => $body->archiveSha256,
                'expiresAt' => IssuerSigner::utc($deadline), 'token' => $token]);
        }, $audit);
    }

    /** Called under scoped gateway authorization before an exact bounded attempt. */
    public function authorizeDownload(#[\SensitiveParameter] string $token, string $archiveSha256): int
    {
        $verifier = hash('sha256', Wire::digest($token));
        Wire::digest($archiveSha256);
        $audit = new DecisionAudit('authorizer', 'download_authorize');

        return $this->journal->change('authorization', $this->op('download', $verifier, $archiveSha256), null,
            function (stdClass $state) use ($verifier, $archiveSha256, $audit): Publication {
                $now = $this->now($state);
                $record = $state->downloads->$verifier ?? null;
                if ($record === null || !hash_equals($record->archiveSha256, $archiveSha256)) {
                    throw new ProtocolError('not_allowed');
                }
                $license = $state->licenses->{$record->licenseId};
                $audit->license($license->id, $record->generation);
                if ($record->state !== 'open' || $record->uses >= 3 || $record->deadline <= $now) {
                    throw new ProtocolError('not_allowed');
                }
                $slot = self::slot($license, $record->generation);
                if ($license->activationId !== $record->activationId || $license->generation !== $record->generation
                    || $license->terms->productId !== $record->product || $slot === null
                ) {
                    throw new ProtocolError('not_allowed');
                }
                $deadline = min($record->deadline, $this->downloadDeadline($state, $license, $slot, $record->targetRef, $archiveSha256, $now));
                ++$record->uses;
                $state->time->floor = $now;

                return new Publication($deadline);
            }, $audit);
    }

    private function manage(string|HolderPrincipal $authority, string $action, string $bytes, ?DecisionAudit $audit): string
    {
        $holder = self::holderId($authority);
        $audit ??= self::operationAudit($authority, $action);
        $body = $this->managementBody($bytes, $action === 'status' ? [] : ['expectedGrantSerial']);
        $key = $this->op($action, $holder, $body->requestId);
        $digest = hash('sha256', $bytes);

        return $this->journal->change('activation', $key, $digest, function (stdClass $state) use ($holder, $action, $body, $key, $digest, $authority, $audit): Publication {
            $now = $this->now($state);
            if ($authority instanceof HolderPrincipal) {
                $decision = $authority->authorize($state, $now);
                if ($decision instanceof TerminalDecision) {
                    return new Publication(terminal: $decision);
                }
            }
            [$license, $slot] = $this->authorizedSlot($state, $holder, $body, $audit);
            $old = $this->retry($state, $key, $digest);
            if ($old !== null) {
                $this->requireReceiptCurrent($old, $license, $now, false);
                return new Publication($old->bytes);
            }
            if ($action === 'deactivate') {
                if ($license->revoked || $slot->state !== 'active' || Wire::integer($body->expectedGrantSerial) !== $slot->serial) {
                    throw new ProtocolError('conflict');
                }
                $slot->state = 'deactivated';
                $this->invalidate($state, $license->id);
            }
            $status = $this->signStatus($license, $slot, $now);
            $this->remember($state, $key, $digest, $slot, $status->bytes, $status->expiresAt);
            $state->time->floor = $now;

            return new Publication($status->bytes, $status->bytes);
        }, $audit);
    }

    private function advanceSlot(stdClass $state, stdClass $license, stdClass $request): stdClass
    {
        $current = self::slot($license, $license->generation);
        if ($request->action === 'activate') {
            if ($current !== null && $current->state !== 'deactivated') {
                throw new ProtocolError('conflict');
            }
        } else {
            if ($current === null || $current->state !== 'active' || $request->previous->activationId !== $license->activationId
                || $request->previous->activationGeneration !== $current->generation
                || (($request->action === 'renew') !== ($current->installationId === $request->installationId))
            ) {
                throw new ProtocolError('conflict');
            }
            if ($request->action === 'renew') {
                $this->invalidate($state, $license->id);
                return $current;
            }
            $current->state = 'transferred';
        }
        $this->invalidate($state, $license->id);
        $license->generation = Wire::integer($license->generation + 1);
        $slot = (object) [
            'installationId' => $request->installationId, 'generation' => $license->generation,
            'state' => 'active', 'revocationScope' => null, 'serial' => 0, 'sequence' => 0, 'grant' => null, 'status' => null,
        ];
        $license->slots->{'generation-' . $slot->generation} = $slot;

        return $slot;
    }

    private function signStatus(stdClass $license, stdClass $slot, int $now): Envelope
    {
        $license->sequence = Wire::integer($license->sequence + 1);
        $slot->sequence = $license->sequence;
        $state = $license->revoked ? 'revoked' : $slot->state;
        $scope = $license->revoked ? 'license' : $slot->revocationScope;
        $deadline = $this->statusLifetime === null ? PHP_INT_MAX : $now + $this->statusLifetime;
        if ($state === 'active' && $slot->grant !== null) {
            $grant = $this->codec->decode($slot->grant, DocumentType::Grant);
            try {
                $deadline = min($deadline, TrustVerifier::leaf($this->signer->root, $grant, $now));
            } catch (ProtocolError) {
                $state = 'expired';
            }
        }
        $status = $this->signer->leaf(DocumentType::Status, $this->binding($license, $slot) + [
            'grantSerial' => $slot->serial, 'statusSequence' => $slot->sequence, 'state' => $state, 'revocationScope' => $scope,
        ], $now, $deadline);
        $slot->status = $status->bytes;

        return $status;
    }

    private function downloadDeadline(stdClass $state, stdClass $license, stdClass $slot, string $ref, string $archive, int $now): int
    {
        if ($license->revoked || $license->generation !== $slot->generation || $slot->state !== 'active'
            || !is_string($slot->grant) || !is_string($slot->status)
        ) {
            throw new ProtocolError('not_allowed');
        }
        $target = IssuerCatalogue::target($state, $license->terms->productId, $ref, $now);
        if ($target->package->archiveSha256 !== $archive) {
            throw new ProtocolError('not_allowed');
        }
        $grant = $this->codec->decode($slot->grant, DocumentType::Grant);
        $status = $this->codec->decode($slot->status, DocumentType::Status);
        Entitlement::requireActivePair(new LicenseBinding($license->terms->productId, $license->id, $slot->installationId), $grant, $status);
        Entitlement::requireRelease($grant->signed, $target->productId, $ref, $target->publishedAt, 'download');
        Entitlement::requireRelease($license->terms, $target->productId, $ref, $target->publishedAt, 'download');

        return min($now + ReferenceProfile::DOWNLOAD_AUTHORIZATION_SECONDS, $state->metadata->deadline,
            TrustVerifier::leaf($this->signer->root, $grant, $now), TrustVerifier::leaf($this->signer->root, $status, $now));
    }

    private function request(stdClass $state, string $bytes, int $now): Envelope
    {
        $request = $this->offline->verify($bytes, $now);
        $keys = TrustVerifier::bindings($this->signer->root);
        if (isset($state->roots->distribution)) {
            $keys += TrustVerifier::bindings($this->codec->decode($state->roots->distribution, DocumentType::DistributionRoot));
        }
        if (isset($keys[array_key_first($request->signatures)])) {
            throw new ProtocolError('not_allowed');
        }

        return $request;
    }

    /** @param list<string> $extra */
    private function managementBody(string $bytes, array $extra): stdClass
    {
        BoundedJson::validate($bytes, 16_384, 8, 64);
        $body = Wire::object(json_decode($bytes, false, 9, JSON_THROW_ON_ERROR), [
            'format', 'issuerId', 'productId', 'licenseId', 'installationId', 'activationId', 'activationGeneration', 'requestId', ...$extra,
        ]);
        if ($body->format !== 1 || $body->issuerId !== $this->scope->issuerId) {
            throw new ProtocolError('invalid_request');
        }
        Wire::product($body->productId);
        Wire::identity($body->licenseId);
        Wire::identity($body->installationId);
        Wire::identity($body->activationId);
        Wire::integer($body->activationGeneration);
        Wire::identity($body->requestId);

        return $body;
    }

    private function owned(stdClass $state, string $holder, string $licenseId, string $product): stdClass
    {
        $license = $state->licenses->$licenseId ?? null;
        if ($license === null || $license->holder !== $holder || $license->terms->productId !== $product) {
            throw new ProtocolError('not_allowed');
        }

        return $license;
    }

    /** @return array{stdClass,stdClass} */
    private function authorizedSlot(stdClass $state, string $holder, stdClass $body, DecisionAudit $audit): array
    {
        $license = $this->owned($state, $holder, $body->licenseId, $body->productId);
        $audit->license($license->id, $license->generation);
        $slot = self::slot($license, $body->activationGeneration);
        if ($slot === null || $license->activationId !== $body->activationId || $slot->installationId !== $body->installationId) {
            throw new ProtocolError('not_allowed');
        }

        $audit->license($license->id, $slot->generation);
        return [$license, $slot];
    }

    private static function slot(stdClass $license, int $generation): ?stdClass
    {
        return $license->slots->{'generation-' . $generation} ?? null;
    }

    /** @return array<string,mixed> */
    private function binding(stdClass $license, stdClass $slot): array
    {
        return ['licenseId' => $license->id, 'productId' => $license->terms->productId, 'installationId' => $slot->installationId,
            'activationId' => $license->activationId, 'activationGeneration' => $slot->generation];
    }

    private function invalidate(stdClass $state, string $license): void
    {
        foreach ($state->approvals as $approval) {
            if ($approval->licenseId === $license && $approval->state === 'pending') {
                $approval->state = 'closed';
            }
        }
        foreach ($state->downloads as $download) {
            if ($download->licenseId === $license) {
                $download->state = 'closed';
            }
        }
    }

    private function retry(stdClass $state, string $key, string $digest): ?stdClass
    {
        $entry = $state->operations->$key ?? null;
        if ($entry !== null && !hash_equals($entry->request, $digest)) {
            throw new ProtocolError('conflict');
        }

        return $entry;
    }

    private function remember(stdClass $state, string $key, string $digest, stdClass $slot, ?string $bytes, int $deadline): void
    {
        $state->operations->$key = (object) [
            'request' => $digest, 'generation' => $slot->generation, 'serial' => $slot->serial, 'sequence' => $slot->sequence,
            'state' => $slot->state, 'deadline' => $deadline, 'bytes' => $bytes,
        ];
    }

    private function requireReceiptCurrent(stdClass $entry, stdClass $license, int $now, bool $activation): void
    {
        $slot = self::slot($license, $entry->generation);
        if ($now >= $entry->deadline || $slot === null || $entry->state !== $slot->state || $entry->serial !== $slot->serial
            || $entry->sequence !== $slot->sequence || !is_string($entry->bytes)
            || ($license->revoked && $entry->state !== 'revoked')
        ) {
            throw new ProtocolError('not_allowed');
        }
        $documents = $activation ? $this->codec->activationFrame($entry->bytes)
            : [$this->codec->decode($entry->bytes, DocumentType::Status)];
        foreach ($documents as $document) {
            TrustVerifier::leaf($this->signer->root, $document, $now);
        }
        if (!$activation && $documents[0]->signed->state === 'active') {
            $grant = $this->codec->decode($slot->grant, DocumentType::Grant);
            TrustVerifier::leaf($this->signer->root, $grant, $now);
            Entitlement::requireActivePair(new LicenseBinding($license->terms->productId, $license->id, $slot->installationId), $grant, $documents[0]);
        }
    }

    private function now(stdClass $state): int
    {
        if (($state->roots->licensing ?? null) !== $this->signer->root->bytes) {
            throw new ProtocolError('continuity_unavailable');
        }
        $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
        DecisionClock::requireCurrent($this->signer->root, $now);
        if (isset($state->metadata->pending)) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $now;
    }

    private static function holderId(string|HolderPrincipal $authority): string
    {
        return $authority instanceof HolderPrincipal ? $authority->id : $authority;
    }

    private static function operationAudit(string|HolderPrincipal $authority, string $action): DecisionAudit
    {
        $audit = new DecisionAudit('commercial', $action);
        if ($authority instanceof HolderPrincipal) {
            $audit->authenticate($authority->id, $authority->generation);
        }

        return $audit;
    }

    private function op(string $action, string $holder, string $id): string
    {
        return hash('sha256', $this->codec->encode([$holder, $action, $id]));
    }
}
