<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use stdClass;

/** Internal parsed data. An envelope is not authenticated until its role is verified. */
final readonly class Envelope
{
    public const CONTEXT = "ANNABEL-SIGNED-v1\n";

    public string $sha256;

    public int $issuedAt;

    public int $notBefore;

    public int $expiresAt;

    /** @param array<string, string> $signatures Key ID to raw signature. */
    public function __construct(
        public DocumentType $type,
        public string $bytes,
        public stdClass $signed,
        public string $payload,
        public array $signatures,
    ) {
        $this->sha256 = hash('sha256', $bytes);
        $this->issuedAt = Wire::utc($signed->issuedAt);
        $this->notBefore = property_exists($signed, 'notBefore') ? Wire::utc($signed->notBefore) : $this->issuedAt;
        $this->expiresAt = Wire::utc($signed->expiresAt);

        if ($this->expiresAt <= $this->issuedAt || $this->expiresAt - $this->issuedAt > $type->validity()) {
            throw new ProtocolError('invalid_document_interval');
        }
    }

    /** @return array{sha256: string, bytes: int} */
    public function reference(): array
    {
        return ['sha256' => $this->sha256, 'bytes' => strlen($this->bytes)];
    }

    /** @param array{sha256: string, bytes: int} $expected */
    public function matchesReference(array $expected): bool
    {
        return count($expected) === 2 && ($expected['sha256'] ?? null) === $this->sha256
            && ($expected['bytes'] ?? null) === strlen($this->bytes);
    }

    public function verifies(string $kid, string $publicKey): bool
    {
        return isset($this->signatures[$kid])
            && sodium_crypto_sign_verify_detached($this->signatures[$kid], self::CONTEXT . $this->payload, $publicKey);
    }
}
