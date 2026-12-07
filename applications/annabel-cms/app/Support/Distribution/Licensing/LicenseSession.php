<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Licensing;

use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Discovery\MetadataFiles;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\LicenseBinding;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolFoundation;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Cms\Support\Installation\InstallationJournal;

/** Local operator workflow. CMS keys and credentials never participate in the wire. */
final readonly class LicenseSession
{
    private EnvelopeCodec $codec;
    private string $site;

    /** @param array<string,mixed> $installation */
    public function __construct(
        private Scope $scope,
        private DecisionClock $clock,
        private TrustStore $trust,
        private MetadataFiles $files,
        private AuthorityFiles $pending,
        private LicenseProjection $projection,
        array $installation,
        ModuleOperationLock $lock,
    ) {
        if (PHP_SAPI !== 'cli' || !$lock->exclusive || !$lock->hasInstallationFence()
            || ($installation['phase'] ?? null) !== 'installed' || ($installation['legacy'] ?? false)
            || !InstallationJournal::matchesRuntime($installation)
        ) {
            throw new ProtocolError('license_installation_unconfirmed');
        }
        $this->site = Wire::identity($installation['id']);
        $this->codec = new EnvelopeCodec();
    }

    /** @param array{activationId:string,activationGeneration:int}|null $previous */
    public function create(string $product, string $license, string $action, ?array $previous): Envelope
    {
        $binding = new LicenseBinding($product, $license, $this->site);
        $bytes = (new ProtocolFoundation($this->scope, $this->clock, $this->trust))->createRequest($binding, $action, $previous, true);
        $request = $this->codec->decode($bytes, DocumentType::Request);
        $this->pending->publish('request-' . $request->sha256 . '.json', $bytes);

        return $request;
    }

    public function pending(string $digest): Envelope
    {
        $bytes = $this->pending->bytes('request-' . Wire::digest($digest) . '.json', DocumentType::Request->bytes());
        if ($bytes === null || !hash_equals($digest, hash('sha256', $bytes))) {
            throw new ProtocolError('license_request_unavailable');
        }
        $request = $this->codec->decode($bytes, DocumentType::Request);
        $this->scope->check($request);
        (new LicenseBinding($request->signed->productId, $request->signed->licenseId, $this->site))->check($request);

        return $request;
    }

    /** @return array{activationId:string,activationGeneration:int,grantSerial:int,statusSequence:int,state:string} */
    public function accept(string $digest, string $frame): array
    {
        $request = $this->pending($digest);
        $binding = new LicenseBinding($request->signed->productId, $request->signed->licenseId, $this->site);
        $documents = $this->codec->activationFrame($frame);
        $store = new PublishingTrustStore($this->trust, function () use ($documents, $binding): void {
            foreach ($documents as $document) {
                $this->files->remember($document->bytes);
            }
            $this->projection->withhold($binding->productId);
        });
        $state = (new ProtocolFoundation($this->scope, $this->clock, $store))->acceptActivationFrame($request->bytes, $binding, $frame, true);

        return $this->project($state, $documents['grant'], $documents['status']);
    }

    /** @return array{trust:string,projection:string} */
    public function statusCheckpoint(string $product): array
    {
        return ['trust' => $this->trust->load()->sha256, 'projection' => $this->projection->publicationMarker($product)];
    }

    /**
     * @param array{activationId:string,activationGeneration:int}|null $expectedActivation
     * @return array{activationId:string,activationGeneration:int,grantSerial:int,statusSequence:int,state:string}
     */
    public function acceptStatus(string $product, string $license, string $bytes, ?array $expectedActivation = null): array
    {
        $binding = new LicenseBinding($product, $license, $this->site);
        $status = $this->codec->decode($bytes, DocumentType::Status);
        if ($expectedActivation !== null && ($status->signed->activationId !== $expectedActivation['activationId']
            || $status->signed->activationGeneration !== $expectedActivation['activationGeneration'])
        ) {
            throw new ProtocolError('license_binding_mismatch');
        }
        $store = new PublishingTrustStore($this->trust, function () use ($status, $product): void {
            $this->files->remember($status->bytes);
            $this->projection->withhold($product);
        });
        $state = (new ProtocolFoundation($this->scope, $this->clock, $store))->acceptStatus($status->bytes, $binding, true);
        $grant = null;
        $accepted = $state->state['licenses'][$license]['grant'] ?? null;
        if ($status->signed->state === 'active' && ($accepted['serial'] ?? null) === $status->signed->grantSerial) {
            $grant = $this->codec->decode($this->files->exact($accepted['sha256'], DocumentType::Grant->bytes()), DocumentType::Grant);
        }

        return $this->project($state, $grant, $status);
    }

    /**
     * @param iterable<string> $successors
     * @param array{bytes:int,sha256:string} $head
     * @return array{accepted:int,rootVersion:int,complete:bool}
     */
    public function rotate(iterable $successors, array $head): array
    {
        $store = new PublishingTrustStore($this->trust, $this->projection->withholdRoot(...));
        $result = (new ProtocolFoundation($this->scope, $this->clock, $store))->rotate(DocumentType::LicensingRoot, $successors, $head, true);
        if ($result['complete']) {
            $this->projection->publishRoot($this->root($this->trust->load()));
        }

        return $result;
    }

    /** @return array{activationId:string,activationGeneration:int,grantSerial:int,statusSequence:int,state:string} */
    private function project(TrustSnapshot $state, ?Envelope $grant, Envelope $status): array
    {
        $this->projection->publish($this->root($state), $grant, $status, $state->state['clockFloor']);

        return [
            'activationId' => $status->signed->activationId, 'activationGeneration' => $status->signed->activationGeneration,
            'grantSerial' => $status->signed->grantSerial, 'statusSequence' => $status->signed->statusSequence,
            'state' => $status->signed->state,
        ];
    }

    private function root(TrustSnapshot $state): Envelope
    {
        $entry = $state->state['roots'][DocumentType::LicensingRoot->value] ?? null;
        if (($entry['head'] ?? false) !== true || !is_string($entry['bytes'] ?? null)) {
            throw new ProtocolError('trust_chain_incomplete');
        }
        $root = $this->codec->decode($entry['bytes'], DocumentType::LicensingRoot);
        $this->scope->check($root);

        return $root;
    }
}
