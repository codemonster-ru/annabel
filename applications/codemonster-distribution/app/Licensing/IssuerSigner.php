<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustVerifier;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use stdClass;

final class IssuerSigner
{
    private EnvelopeCodec $codec;
    private string $kid;
    private int $notAfter;
    private ?string $secret = null;

    /** @param array{bytes:int,sha256:string} $pin Independently chosen current issuer root. */
    public function __construct(public readonly Envelope $root, array $pin, #[\SensitiveParameter] string $secret, int $now)
    {
        if ($root->type !== DocumentType::LicensingRoot || !$root->matchesReference($pin) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new ProtocolError('issuer_key_unavailable');
        }
        DecisionClock::requireCurrent($root, $now);
        $kid = hash('sha256', sodium_crypto_sign_publickey_from_secretkey($secret));
        if (!in_array($kid, $root->signed->roles->issuer->kids, true)) {
            throw new ProtocolError('issuer_key_unavailable');
        }
        foreach ($root->signed->keys as $key) {
            if ($key->kid === $kid) {
                $this->notAfter = min($root->expiresAt, Wire::utc($key->notAfter));
                $this->codec = new EnvelopeCodec();
                $this->kid = $kid;
                $this->secret = $secret;
                return;
            }
        }
        throw new ProtocolError('issuer_key_unavailable');
    }

    public function __destruct()
    {
        if ($this->secret !== null) {
            sodium_memzero($this->secret);
        }
    }

    /** @param array<string,mixed> $fields */
    public function leaf(DocumentType $type, array $fields, int $now, ?int $limit = null): Envelope
    {
        Wire::includes($type, [DocumentType::Grant, DocumentType::Status, DocumentType::ActivationResponse]);
        $signed = (object) [
            ...$fields, 'type' => $type->value, 'format' => 1, 'issuerId' => $this->root->signed->issuerId,
            'epoch' => $this->root->signed->epoch, 'issuedAt' => self::utc($now), 'notBefore' => self::utc($now),
            'expiresAt' => self::utc(min($now + $type->validity(), $this->notAfter, $limit ?? PHP_INT_MAX)),
        ];
        $payload = $this->codec->encode($signed);
        $secret = $this->secret ?? throw new ProtocolError('issuer_key_unavailable');
        $signature = sodium_crypto_sign_detached(Envelope::CONTEXT . $payload, $secret);
        $bytes = $this->codec->encode((object) ['signed' => $signed, 'signatures' => [(object) ['kid' => $this->kid, 'sig' => Wire::encode64($signature)]]]);
        $leaf = $this->codec->decode($bytes, $type);
        TrustVerifier::leaf($this->root, $leaf, $now);

        return $leaf;
    }

    public static function utc(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
