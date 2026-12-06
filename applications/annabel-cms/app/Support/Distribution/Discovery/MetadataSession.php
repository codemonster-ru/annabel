<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Discovery;

use Closure;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolFoundation;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\TrustVerifier;
use Codemonster\Cms\Support\Distribution\Transport\FixedPeerTransport;
use Codemonster\Cms\Support\Distribution\Transport\TransportFailure;
use Generator;

final readonly class MetadataSession
{
    private EnvelopeCodec $codec;
    private ProtocolFoundation $protocol;

    public function __construct(
        private Scope $scope,
        private DecisionClock $clock,
        private TrustStore $store,
        private MetadataFiles $files,
    ) {
        $this->codec = new EnvelopeCodec();
        $this->protocol = new ProtocolFoundation($scope, $clock, $store);
    }

    /**
     * @param array{bytes: int, sha256: string} $confirmedHead Operator-confirmed independent pin.
     * @return array{accepted: int, rootVersion: int, complete: bool}
     */
    public function refresh(FixedPeerTransport $transport, array $confirmedHead, bool $clockConfirmed): array
    {
        $deadline = hrtime(true) + 120_000_000_000;
        $requests = 0;
        $retries = 0;
        $request = static function (Closure $attempt) use ($deadline, &$requests, &$retries): ?string {
            while ($requests < 37 && hrtime(true) < $deadline) {
                ++$requests;
                try {
                    return $attempt();
                } catch (TransportFailure $error) {
                    if (!$error->transient || $retries === 2) {
                        throw $error;
                    }
                    ++$retries;
                }
            }

            throw new TransportFailure('distribution_discovery_limit');
        };

        $version = $this->root($this->snapshot(), false)->signed->rootVersion;
        $next = static function () use ($transport, $request, $deadline, $version): Generator {
            while (true) {
                ++$version;
                $bytes = $request(static fn (): ?string => $transport->root($version, $deadline));
                if ($bytes === null) {
                    return;
                }
                yield $bytes;
            }
        };

        return $this->accept(
            $next(),
            $confirmedHead,
            static fn (): string => $request(static fn (): string => $transport->freshness($deadline))
                ?? throw new TransportFailure('distribution_freshness_missing'),
            static fn (array $ref): string => $request(static fn (): string => $transport->catalogue($ref['sha256'], $ref['bytes'], $deadline))
                ?? throw new TransportFailure('distribution_catalogue_missing'),
            $clockConfirmed,
        );
    }

    /**
     * @param iterable<string> $roots Exact version-by-version root bytes.
     * @param array{bytes: int, sha256: string} $confirmedHead
     * @param Closure(): string $freshness
     * @param Closure(array{bytes: int, sha256: string, sequence: int}): string $catalogue
     * @return array{accepted: int, rootVersion: int, complete: bool}
     */
    public function accept(iterable $roots, array $confirmedHead, Closure $freshness, Closure $catalogue, bool $clockConfirmed): array
    {
        $accepted = function () use ($roots): Generator {
            foreach ($roots as $bytes) {
                yield $bytes;
                $this->files->remember($bytes);
            }
        };
        $result = $this->protocol->rotate(DocumentType::DistributionRoot, $accepted(), $confirmedHead, $clockConfirmed);
        $this->files->remember($this->root($this->snapshot(), false)->bytes);
        if (!$result['complete']) {
            return $result;
        }

        $freshnessBytes = $freshness();
        $ref = $this->protocol->acceptFreshness($freshnessBytes, $clockConfirmed);
        $this->files->remember($freshnessBytes);
        $catalogueBytes = $catalogue($ref);
        $this->protocol->acceptCatalogue($catalogueBytes, $freshnessBytes, $clockConfirmed);
        $this->files->remember($catalogueBytes);

        return $result;
    }

    /** @return array{catalogue: Envelope, freshness: Envelope, root: Envelope, deadline: int, clockFloor: int} */
    public function current(bool $clockConfirmed): array
    {
        $snapshot = $this->snapshot();
        $state = $snapshot->state;
        $root = $this->root($snapshot);
        $deadlineNow = $this->clock->sample($state['clockFloor'], $clockConfirmed);
        $observed = $state['freshness'] ?? null;
        if ($observed === null || ($state['catalogue'] ?? null) !== $observed['catalogue']) {
            throw new ProtocolError('catalogue_reference_mismatch');
        }
        $stamp = $observed['stamp'];
        $freshness = $this->document($stamp['sha256'], DocumentType::Freshness);
        $catalogue = $this->document($state['catalogue']['sha256'], DocumentType::Catalogue);
        $deadline = min(TrustVerifier::leaf($root, $catalogue, $deadlineNow), TrustVerifier::leaf($root, $freshness, $deadlineNow));
        if ($freshness->signed->rootVersion !== $root->signed->rootVersion || $freshness->expiresAt > $deadline
            || !$catalogue->matchesReference(['bytes' => $freshness->signed->catalogue->bytes, 'sha256' => $freshness->signed->catalogue->sha256])
        ) {
            throw new ProtocolError('freshness_authority_mismatch');
        }

        return ['catalogue' => $catalogue, 'freshness' => $freshness, 'root' => $root, 'deadline' => $deadline, 'clockFloor' => $deadlineNow];
    }

    /** @return array{target: PackageTarget, deadline: int} */
    public function selectFree(string $product, string $targetRef, bool $clockConfirmed): array
    {
        return $this->select($product, $targetRef, $clockConfirmed, 'free');
    }

    /** @return array{target: PackageTarget, deadline: int} */
    public function selectPaid(string $product, string $targetRef, bool $clockConfirmed): array
    {
        return $this->select($product, $targetRef, $clockConfirmed, 'entitlement');
    }

    /** @return array{target: PackageTarget, deadline: int} */
    private function select(string $product, string $targetRef, bool $clockConfirmed, string $access): array
    {
        $current = $this->current($clockConfirmed);
        foreach ($current['catalogue']->signed->releases as $release) {
            if ($release->target->productId !== $product) {
                continue;
            }
            $canonical = $this->codec->encode($release->target);
            if (!hash_equals(hash('sha256', $canonical), $targetRef)) {
                continue;
            }
            if ($release->status !== 'published') {
                throw new ProtocolError('distribution_withdrawn');
            }
            if ($release->target->access !== $access) {
                throw new ProtocolError('entitlement_required');
            }

            return ['target' => new PackageTarget($canonical, $targetRef), 'deadline' => $current['deadline']];
        }

        throw new ProtocolError('distribution_target_unknown');
    }

    public function lastCatalogue(): ?Envelope
    {
        $stamp = $this->snapshot()->state['catalogue'] ?? null;

        return $stamp === null ? null : $this->document($stamp['sha256'], DocumentType::Catalogue);
    }

    private function snapshot(): TrustSnapshot
    {
        $snapshot = $this->store->load();
        if (($snapshot->state['scope'] ?? null) !== $this->scope->identity() || !is_int($snapshot->state['clockFloor'] ?? null)) {
            throw new ProtocolError('trust_state_scope_mismatch');
        }

        return $snapshot;
    }

    private function root(TrustSnapshot $snapshot, bool $requireHead = true): Envelope
    {
        $entry = $snapshot->state['roots'][DocumentType::DistributionRoot->value] ?? null;
        if (!is_array($entry) || !is_string($entry['bytes'] ?? null) || ($requireHead && ($entry['head'] ?? false) !== true)) {
            throw new ProtocolError('trust_chain_incomplete');
        }
        $root = $this->codec->decode($entry['bytes'], DocumentType::DistributionRoot);
        $this->scope->check($root);

        return $root;
    }

    private function document(string $sha256, DocumentType $type): Envelope
    {
        $value = $this->codec->decode($this->files->exact($sha256, $type->bytes()), $type);
        $this->scope->check($value);

        return $value;
    }
}
