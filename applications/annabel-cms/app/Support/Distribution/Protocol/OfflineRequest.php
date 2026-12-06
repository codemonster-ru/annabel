<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use stdClass;

final readonly class OfflineRequest
{
    public function __construct(private EnvelopeCodec $codec, private Scope $scope)
    {
    }

    /**
     * The caller confirms the local installation and time before creating a request.
     * This proof does not authenticate the holder or uniquely attest a machine.
     *
     * @param array{activationId: string, activationGeneration: int}|null $previous
     */
    public function sign(LicenseBinding $binding, string $action, ?array $previous, int $now): string
    {
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);

        try {
            $signed = (object) [
                'type' => DocumentType::Request->value, 'format' => 1,
                'issuerId' => $this->scope->issuerId, 'productId' => $binding->productId,
                'licenseId' => $binding->licenseId, 'installationId' => $binding->installationId,
                'action' => $action, 'requestId' => bin2hex(random_bytes(16)), 'nonce' => bin2hex(random_bytes(16)),
                'previous' => $previous === null ? null : (object) $previous, 'clientKey' => Wire::encode64($public),
                'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
                'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + DocumentType::Request->validity()),
            ];
            LicensingSchema::check($signed, DocumentType::Request);
            $payload = $this->codec->encode($signed);
            $envelope = $this->signPayload($signed, $payload, $public, $secret);
            $this->verify($envelope, $now);

            return $envelope;
        } finally {
            sodium_memzero($secret);
            sodium_memzero($pair);
        }
    }

    public function verify(string $bytes, int $now): Envelope
    {
        $request = $this->codec->decode($bytes, DocumentType::Request);
        $this->scope->check($request);
        DecisionClock::requireCurrent($request, $now);
        $public = Wire::base64($request->signed->clientKey, 32);
        if (!$request->verifies(hash('sha256', $public), $public)) {
            throw new ProtocolError('invalid_request_signature');
        }

        return $request;
    }

    private function signPayload(stdClass $signed, string $payload, string $public, #[\SensitiveParameter] string $secret): string
    {
        $signature = sodium_crypto_sign_detached(Envelope::CONTEXT . $payload, $secret);

        return $this->codec->encode((object) [
            'signed' => $signed,
            'signatures' => [(object) ['kid' => hash('sha256', $public), 'sig' => Wire::encode64($signature)]],
        ]);
    }
}
