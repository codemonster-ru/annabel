<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\HolderApproval;
use Codemonster\Cms\Support\Distribution\Protocol\LicenseBinding;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use DateTimeImmutable;

final class OfflineLicenceTest extends ProtocolTestCase
{
    public function testEphemeralRequestAndExternalHolderApproval(): void
    {
        $foundation = $this->provision(license: $this->root(true, end: 100_000));
        $left = $foundation->createRequest($this->binding, 'activate', null, true);
        $right = $foundation->createRequest($this->binding, 'activate', null, true);
        $first = $this->codec->decode($left, DocumentType::Request);
        $second = $this->codec->decode($right, DocumentType::Request);
        self::assertNotSame($first->signed->clientKey, $second->signed->clientKey);
        self::assertNotSame($first->signed->requestId, $second->signed->requestId);
        self::assertNotSame($first->signed->nonce, $second->signed->nonce);

        $approval = new HolderApproval(
            'synthetic-holder',
            $this->scope->issuerId,
            $this->binding,
            'activate',
            $first->sha256,
            self::START,
            $this->time(300),
        );
        self::assertSame($first->sha256, $foundation->verifyApprovedRequest($left, $approval, 'synthetic-holder', true));
        $this->refused('invalid_holder_approval', fn () => $foundation->verifyApprovedRequest($right, $approval, 'synthetic-holder', true));
        $this->refused('invalid_holder_approval', fn () => $foundation->verifyApprovedRequest($left, $approval, 'other-holder', true));
        $this->refused('invalid_holder_approval', fn () => $this->foundation(new DateTimeImmutable($this->time(300)))->verifyApprovedRequest($left, $approval, 'synthetic-holder', true));
        $this->refused('document_expired', fn () => $this->foundation(new DateTimeImmutable($this->time(86_400)))->verifyApprovedRequest($left, $approval, 'synthetic-holder', true));
        self::assertSame([], $this->store->load()->state['licenses']);
    }

    public function testSignedFrameAndTerminalFactsSurviveExpiryAndIssuerEpoch(): void
    {
        $foundation = $this->provision();
        $request = $foundation->createRequest($this->binding, 'activate', null, true);
        [$response, $grant, $status] = $this->bundle($request);
        $frame = $this->codec->encode((object) [
            'response' => json_decode($response, false, 32, JSON_THROW_ON_ERROR),
            'grant' => json_decode($grant, false, 32, JSON_THROW_ON_ERROR),
            'status' => json_decode($status, false, 32, JSON_THROW_ON_ERROR),
        ]);
        $accepted = $foundation->acceptActivationFrame($request, $this->binding, $frame, true);
        self::assertSame(1, $accepted->state['licenses'][self::LICENCE]['generation']);
        self::assertSame($accepted->revision, $foundation->acceptActivationResponse($request, $this->binding, $response, $grant, $status, true)->revision);
        [$changed] = $this->bundle($request, expires: $this->time(599));
        $this->refused('activation_response_mismatch', fn () => $foundation->acceptActivationResponse($request, $this->binding, $changed, $grant, $status, true));
        $this->refused('json_byte_limit', fn () => $foundation->acceptActivationFrame($request, $this->binding, str_repeat(' ', 53_249), true));

        $revoked = $this->leaf(DocumentType::Status, [
            'grantSerial' => 1, 'state' => 'revoked', 'revocationScope' => 'license', 'statusSequence' => 2,
        ]);
        $foundation->acceptStatus($revoked, $this->binding, true);
        $this->refused('license_terminal', fn () => $foundation->acceptActivationResponse($request, $this->binding, $response, $grant, $status, true));
        $next = $this->foundation(new DateTimeImmutable($this->time(3601)));
        $newRoot = $this->root(true, 2, 2);
        $next->rotate(DocumentType::LicensingRoot, [$newRoot], self::ref($newRoot), true);
        $newActive = $this->leaf(DocumentType::Status, [
            'grantSerial' => 2, 'state' => 'active', 'revocationScope' => null, 'statusSequence' => 3,
            'issuedAt' => $this->time(3601), 'notBefore' => $this->time(3601), 'expiresAt' => $this->time(5000),
        ], 2, 2);
        $this->refused('license_terminal', fn () => $next->acceptStatus($newActive, $this->binding, true));
        self::assertTrue($this->store->load()->state['licenses'][self::LICENCE]['revoked']);
    }

    public function testIssuerKeyCannotSubstituteForAnEphemeralRequestKey(): void
    {
        $foundation = $this->provision();
        $request = $foundation->createRequest($this->binding, 'activate', null, true);
        $signed = $this->codec->decode($request, DocumentType::Request)->signed;
        $signed->clientKey = Wire::encode64($this->publicKey('license/issuer'));
        $reused = $this->envelope((array) $signed, ['license/issuer']);
        $approval = new HolderApproval(
            'synthetic-holder',
            $this->scope->issuerId,
            $this->binding,
            'activate',
            hash('sha256', $reused),
            self::START,
            $this->time(300),
        );
        $this->refused('request_key_role_conflict', fn () => $foundation->verifyApprovedRequest($reused, $approval, 'synthetic-holder', true));
    }

    public function testResponseChecksNonceRefBindingDeadlineAndTransferGeneration(): void
    {
        $foundation = $this->provision();
        $request = $foundation->createRequest($this->binding, 'activate', null, true);
        [$response, $grant, $status] = $this->bundle($request);
        $other = $foundation->createRequest($this->binding, 'activate', null, true);
        $this->refused('activation_response_mismatch', fn () => $foundation->acceptActivationResponse($other, $this->binding, $response, $grant, $status, true));
        $this->refused('activation_response_mismatch', fn () => $foundation->acceptActivationResponse($request, $this->binding, $response, $this->grant(serial: 2), $status, true));
        $this->refused('activation_response_mismatch', function () use ($request, $grant, $status): void {
            [$late] = $this->bundle($request, expires: $this->time(86_401), issuesOffset: 1);
            $later = $this->foundation(new DateTimeImmutable($this->time(1)));
            $later->acceptActivationResponse($request, $this->binding, $late, $grant, $status, true);
        });
        $alien = new LicenseBinding(self::PRODUCT, self::LICENCE, str_repeat('f', 32));
        $this->refused('license_binding_mismatch', fn () => $foundation->acceptActivationResponse($request, $alien, $response, $grant, $status, true));

        $foundation->acceptActivationResponse($request, $this->binding, $response, $grant, $status, true);

        $moved = new LicenseBinding(self::PRODUCT, self::LICENCE, str_repeat('f', 32));
        $transfer = $foundation->createRequest($moved, 'transfer', ['activationId' => self::SLOT, 'activationGeneration' => 1], true);
        [$reusedResponse, $reusedGrant, $reusedStatus] = $this->bundle($transfer, 2);
        $this->refused('license_floor_conflict', fn () => $foundation->acceptActivationResponse($transfer, $moved, $reusedResponse, $reusedGrant, $reusedStatus, true));
        [$movedResponse, $movedGrant, $movedStatus] = $this->bundle($transfer, 2, serial: 2, sequence: 2);
        $after = $foundation->acceptActivationResponse($transfer, $moved, $movedResponse, $movedGrant, $movedStatus, true);
        self::assertSame(2, $after->state['licenses'][self::LICENCE]['generation']);
        $this->refused('license_floor_conflict', fn () => $foundation->acceptStatus($status, $this->binding, true));
    }

    public function testTerminalStatusDoesNotRequireActiveGrant(): void
    {
        $foundation = $this->provision();
        $status = $this->leaf(DocumentType::Status, [
            'grantSerial' => 2, 'statusSequence' => 4, 'state' => 'transferred', 'revocationScope' => null,
        ]);
        self::assertSame('transferred', $foundation->acceptStatus($status, $this->binding, true)->state['licenses'][self::LICENCE]['terminal'][1]['state']);
        $older = $this->leaf(DocumentType::Status, [
            'grantSerial' => 2, 'statusSequence' => 3, 'state' => 'transferred', 'revocationScope' => null,
        ]);
        $this->refused('license_floor_conflict', fn () => $foundation->acceptStatus($older, $this->binding, true));
        $changed = $this->leaf(DocumentType::Status, [
            'grantSerial' => 2, 'statusSequence' => 4, 'state' => 'deactivated', 'revocationScope' => null,
        ]);
        $this->refused('license_floor_conflict', fn () => $foundation->acceptStatus($changed, $this->binding, true));

        $next = $this->leaf(DocumentType::Status, [
            'grantSerial' => 2, 'statusSequence' => 5, 'state' => 'transferred', 'revocationScope' => null,
            'notBefore' => $this->time(10),
        ]);
        $this->refused('document_not_yet_valid', fn () => $this->foundation(new DateTimeImmutable($this->time(9)))->acceptStatus($next, $this->binding, true));
        $accepted = $this->foundation(new DateTimeImmutable($this->time(10)))->acceptStatus($next, $this->binding, true);
        self::assertSame(5, $accepted->state['licenses'][self::LICENCE]['status']['sequence']);
    }

    /** @return array{string, string, string} */
    private function bundle(
        string $request,
        int $generation = 1,
        ?string $expires = null,
        ?int $issuesOffset = null,
        int $serial = 1,
        int $sequence = 1,
    ): array {
        $payload = $this->codec->decode($request, DocumentType::Request)->signed;
        $issued = $issuesOffset === null ? $payload->issuedAt : $this->time($issuesOffset);
        $grant = $this->grant($generation, $payload->installationId, serial: $serial);
        $status = $this->leaf(DocumentType::Status, [
            'grantSerial' => $serial, 'statusSequence' => $sequence, 'state' => 'active', 'revocationScope' => null,
        ], $generation, site: $payload->installationId);
        $response = $this->leaf(DocumentType::ActivationResponse, [
            'requestDigest' => hash('sha256', $request), 'nonce' => $payload->nonce, 'action' => $payload->action,
            'grant' => (object) self::ref($grant), 'status' => (object) self::ref($status),
            'issuedAt' => $issued, 'notBefore' => $issued,
            'expiresAt' => $expires ?? $this->time(600),
        ], $generation, site: $payload->installationId);

        return [$response, $grant, $status];
    }
}
