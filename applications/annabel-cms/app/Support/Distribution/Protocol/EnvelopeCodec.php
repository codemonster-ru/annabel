<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use Accredify\JsonCanonicalize\Exceptions\CanonicalizationException;
use Accredify\JsonCanonicalize\JCS;
use JsonException;
use stdClass;

final class EnvelopeCodec
{
    private readonly JCS $jcs;

    public function __construct()
    {
        ReferenceProfile::requirePlatform();
        $this->jcs = new JCS();
    }

    public function decode(string $bytes, DocumentType $type): Envelope
    {
        $document = $this->canonicalObject($bytes, $type->bytes(), ReferenceProfile::JSON_DEPTH, $type->nodes());
        Wire::object($document, ['signed', 'signatures']);
        if (!$document->signed instanceof stdClass || ($document->signed->type ?? null) !== $type->value
            || ($document->signed->format ?? null) !== 1
        ) {
            throw new ProtocolError('invalid_document_type');
        }

        $signed = $document->signed;
        if ($type->isRoot()) {
            RootSchema::check($signed, $type);
        } elseif ($type->isDistribution()) {
            DistributionSchema::check($signed, $type);
        } else {
            LicensingSchema::check($signed, $type);
        }

        $signatures = [];
        foreach (Wire::list($document->signatures, 1, $type->isRoot() ? ReferenceProfile::ROOT_SIGNATURES : 1) as $entry) {
            $entry = Wire::object($entry, ['kid', 'sig']);
            $kid = Wire::digest($entry->kid);
            if (isset($signatures[$kid])) {
                throw new ProtocolError('duplicate_signer');
            }

            $signatures[$kid] = Wire::base64($entry->sig, 64);
        }
        Wire::ordered(array_keys($signatures));

        return new Envelope($type, $bytes, $signed, $this->encode($signed), $signatures);
    }

    public function wrapper(string $bytes): stdClass
    {
        $wrapper = $this->canonicalObject($bytes, ReferenceProfile::WRAPPER_BYTES, ReferenceProfile::WRAPPER_DEPTH, ReferenceProfile::WRAPPER_NODES);
        DistributionSchema::wrapper($wrapper);

        return $wrapper;
    }

    /** @return array{response: Envelope, grant: Envelope, status: Envelope} */
    public function activationFrame(string $bytes): array
    {
        $frame = $this->canonicalObject($bytes, ReferenceProfile::RESPONSE_FRAME_BYTES, ReferenceProfile::JSON_DEPTH + 1, 3 * DocumentType::Grant->nodes() + 4);
        Wire::object($frame, ['response', 'grant', 'status']);

        return [
            'response' => $this->decode($this->encode($frame->response), DocumentType::ActivationResponse),
            'grant' => $this->decode($this->encode($frame->grant), DocumentType::Grant),
            'status' => $this->decode($this->encode($frame->status), DocumentType::Status),
        ];
    }

    /** Construct JCS bytes from typed data. Incoming wire must go through decode(). */
    public function encode(mixed $value): string
    {
        try {
            return $this->jcs->canonicalizeValue($value);
        } catch (CanonicalizationException) {
            throw new ProtocolError('invalid_canonical_encoding');
        }
    }

    private function canonicalObject(string $bytes, int $bytesLimit, int $depth, int $nodes): stdClass
    {
        BoundedJson::validate($bytes, $bytesLimit, $depth, $nodes);
        try {
            if ($this->jcs->canonicalize($bytes) !== $bytes) {
                throw new ProtocolError('noncanonical_json');
            }

            $decoded = json_decode($bytes, false, $depth + 1, JSON_THROW_ON_ERROR);
        } catch (CanonicalizationException | JsonException) {
            throw new ProtocolError('invalid_canonical_encoding');
        }

        if (!$decoded instanceof stdClass) {
            throw new ProtocolError('invalid_document_shape');
        }

        return $decoded;
    }
}
