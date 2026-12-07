<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Licensing;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\LicenseBinding;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustVerifier;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Psr\Clock\ClockInterface;
use stdClass;

final readonly class LicenseProjection
{
    private const MAX_BYTES = 110_592;

    private EnvelopeCodec $codec;
    private DecisionClock $clock;

    public function __construct(
        private AuthorityFiles $local,
        private AuthorityFiles $independent,
        private string $site,
        private string $profile,
        ClockInterface $clock,
    ) {
        $this->codec = new EnvelopeCodec();
        $this->clock = new DecisionClock($clock);
    }

    /** The verified decision is consumed only by the existing mutation authority. */
    public function requireTarget(stdClass $target, string $right, int $distributionDeadline): stdClass
    {
        $data = $this->publication($target->productId);
        if ($data === null
            || !is_string($data->grant) || !is_string($data->status) || !is_string($data->root)
        ) {
            throw new ProtocolError('entitlement_required');
        }
        $now = $this->clock->sample(Wire::integer($data->floor, 0), true);
        $root = $this->codec->decode($data->root, DocumentType::LicensingRoot);
        if ($this->independent->bytes('root.sha256', 64) !== $root->sha256) {
            throw new ProtocolError('entitlement_required');
        }
        $grant = $this->codec->decode($data->grant, DocumentType::Grant);
        $status = $this->codec->decode($data->status, DocumentType::Status);
        $binding = new LicenseBinding($target->productId, $grant->signed->licenseId, $this->site);
        Entitlement::requireActivePair($binding, $grant, $status);
        if ($root->signed->issuerId !== $grant->signed->issuerId) {
            throw new ProtocolError('trust_scope_mismatch');
        }
        $deadline = min($distributionDeadline, TrustVerifier::leaf($root, $grant, $now), TrustVerifier::leaf($root, $status, $now));
        if ($now >= $deadline) {
            throw new ProtocolError('document_expired');
        }
        Entitlement::requireRelease($grant->signed, $target->productId, $target->targetRef, $target->publishedAt, $right);

        return (object) [
            'rootRef' => $root->sha256, 'grantRef' => $grant->sha256, 'statusRef' => $status->sha256,
            'targetRef' => $target->targetRef, 'licenseId' => $grant->signed->licenseId,
            'activationId' => $grant->signed->activationId, 'activationGeneration' => $grant->signed->activationGeneration,
            'grantSerial' => $grant->signed->grantSerial, 'statusSequence' => $status->signed->statusSequence,
            'installationId' => $this->site, 'right' => $right, 'deadline' => $deadline,
        ];
    }

    /** @return array<string,mixed>|null Sanitized history, never an authorization receipt. */
    public function observe(string $product): ?array
    {
        $data = $this->publication($product);
        if ($data === null) {
            return null;
        }
        if (!is_string($data->root) || !is_string($data->status) || ($data->grant !== null && !is_string($data->grant))) {
            throw new ProtocolError('entitlement_required');
        }
        $now = $this->clock->sample(Wire::integer($data->floor, 0), true);
        $root = $this->codec->decode($data->root, DocumentType::LicensingRoot);
        if ($this->independent->bytes('root.sha256', 64) !== $root->sha256) {
            throw new ProtocolError('trust_scope_mismatch');
        }
        $status = $this->codec->decode($data->status, DocumentType::Status);
        $binding = new LicenseBinding($product, $status->signed->licenseId, $this->site);
        $binding->check($status);
        if ($root->signed->issuerId !== $status->signed->issuerId) {
            throw new ProtocolError('trust_scope_mismatch');
        }
        // Verify history at the signed validity boundary to distinguish expired evidence from a trust failure.
        $statusDeadline = TrustVerifier::leaf($root, $status, $status->notBefore);
        $grant = $data->grant === null ? null : $this->codec->decode($data->grant, DocumentType::Grant);
        $grantDeadline = null;
        if ($grant !== null) {
            Entitlement::requireActivePair($binding, $grant, $status);
            $grantDeadline = TrustVerifier::leaf($root, $grant, $grant->notBefore);
        }
        $state = match (true) {
            $status->signed->state === 'revoked' => $status->signed->revocationScope . '_revoked',
            $status->signed->state !== 'active' => $status->signed->state,
            $now < max($status->notBefore, $grant->notBefore ?? 0) => 'not_yet_valid',
            $grantDeadline !== null && $now >= $grantDeadline => 'grant_expired',
            $now >= $statusDeadline => 'status_expired',
            $grant === null => 'unknown',
            default => 'valid',
        };

        return [
            'productId' => $product,
            'state' => $state,
            'binding' => 'confirmed',
            'model' => $grant?->signed->model,
            'generation' => $status->signed->activationGeneration,
            'grantNotBefore' => $grant?->signed->notBefore,
            'grantExpiresAt' => $grant?->signed->expiresAt,
            'statusNotBefore' => $status->signed->notBefore,
            'statusExpiresAt' => $status->signed->expiresAt,
            'updateWindow' => $grant?->signed->updateWindow,
            'supportWindow' => $grant?->signed->supportWindow,
            'rights' => $grant?->signed->rights,
            'baseTargetRef' => $grant?->signed->baseTargetRef,
            'lastVerifiedAt' => gmdate('Y-m-d\TH:i:s\Z', $data->floor),
            'effectiveDeadline' => $grantDeadline === null ? null : min($grantDeadline, $statusDeadline),
        ];
    }

    private function publication(string $product): ?stdClass
    {
        $name = self::name($product);
        $record = $this->local->bytes($name, self::MAX_BYTES);
        if ($record === null) {
            return null;
        }
        if ($record !== $this->independent->bytes($name, self::MAX_BYTES)) {
            throw new ProtocolError('entitlement_required');
        }

        $data = Wire::object(json_decode($record, false, 17, JSON_THROW_ON_ERROR), [
            'format', 'site', 'profile', 'root', 'grant', 'status', 'floor',
        ]);
        if ($this->codec->encode($data) !== $record || $data->format !== 1 || $data->site !== $this->site || $data->profile !== $this->profile) {
            throw new ProtocolError('entitlement_required');
        }

        return $data;
    }

    /** Caller holds the installation lock. Preserve absence and an interrupted publication in the comparison. */
    public function publicationMarker(string $product): string
    {
        $name = self::name($product);

        return hash('sha256', serialize([
            $this->local->bytes($name, self::MAX_BYTES), $this->independent->bytes($name, self::MAX_BYTES),
            $this->independent->bytes('root.sha256', 64),
        ]));
    }

    /** Caller holds the installation-wide lock and has validated the prospective trust transition. */
    public function withhold(string $product): void
    {
        $this->independent->publish(self::name($product), 'pending');
    }

    public function withholdRoot(): void
    {
        $this->independent->publish('root.sha256', 'pending');
    }

    public function publishRoot(Envelope $root): void
    {
        $this->independent->publish('root.sha256', $root->sha256);
    }

    /** Caller has committed the verified envelopes and monotonic floors. */
    public function publish(Envelope $root, ?Envelope $grant, Envelope $status, int $floor): void
    {
        $name = self::name($status->signed->productId);
        $record = $this->codec->encode((object) [
            'format' => 1, 'site' => $this->site, 'profile' => $this->profile, 'root' => $root->bytes,
            'grant' => $grant?->bytes, 'status' => $status->bytes, 'floor' => $floor,
        ]);
        if (strlen($record) > self::MAX_BYTES) {
            throw new ModuleBootFailure('participation_unavailable');
        }
        $this->local->publish($name, $record);
        $this->publishRoot($root);
        $this->independent->publish($name, $record);
    }

    private static function name(string $product): string
    {
        return 'license-' . hash('sha256', $product) . '.json';
    }
}
