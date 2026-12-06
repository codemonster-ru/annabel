<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DistributionFloors;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\TrustVerifier;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\Publication;
use Codemonster\Distribution\Distribution\ArchiveStore;
use Psr\Clock\ClockInterface;
use stdClass;

final readonly class IssuerCatalogue
{
    private EnvelopeCodec $codec;
    private DecisionClock $decision;

    public function __construct(
        private Journal $journal,
        private Scope $scope,
        ClockInterface $clock,
        private ArchiveStore $archives,
        private bool $clockConfirmed,
    ) {
        $this->codec = new EnvelopeCodec();
        $this->decision = new DecisionClock($clock);
    }

    /** @param array{bytes:int,sha256:string} $pin */
    public function stage(string $rootBytes, array $pin, string $freshnessBytes, string $catalogueBytes, ?string $withdrawal = null): void
    {
        [$root, $freshness, $catalogue] = $this->documents($rootBytes, $freshnessBytes, $catalogueBytes);
        if (!$root->matchesReference($pin)) {
            throw new ProtocolError('root_pin_mismatch');
        }
        $this->journal->change('metadata', $catalogue->sha256, $freshness->sha256,
            function (stdClass $state) use ($root, $freshness, $catalogue, $withdrawal): Publication {
                [$deadline, , $now] = $this->qualify($state, $root, $freshness, $catalogue);
                $staged = $state->metadata->pending ?? null;
                if ($staged === null && ($state->roots->distribution ?? null) === $root->bytes
                    && ($state->metadata->catalogue ?? null) === $catalogue->bytes && ($state->metadata->freshness ?? null) === $freshness->bytes
                ) {
                    return new Publication();
                }
                // A failed refresh can be re-staged with a new freshness for the same exact catalogue and root.
                if ($staged !== null && ($staged->root !== $root->bytes || $staged->catalogue !== $catalogue->bytes)) {
                    throw new ProtocolError('conflict');
                }
                $found = $withdrawal === null;
                $archives = [];
                foreach ($catalogue->signed->releases as $release) {
                    $target = $this->codec->encode($release->target);
                    $ref = hash('sha256', $target);
                    if (($release->target->access === 'entitlement') !== in_array($release->target->productId, $this->scope->licensedProducts, true)) {
                        throw new ProtocolError('not_allowed');
                    }
                    $previous = $state->targets->$ref ?? null;
                    $archive = $release->target->package->archiveSha256;
                    if ($release->status === 'published') {
                        if (isset($archives[$archive]) && $archives[$archive] !== $ref) {
                            throw new ProtocolError('conflict');
                        }
                        $archives[$archive] = $ref;
                        if ($previous === null) {
                            $this->archives->requireValidated(new PackageTarget($target, $ref));
                        }
                    }
                    if ($ref === $withdrawal && $previous?->status === 'published' && $release->status === 'withdrawn') {
                        $found = true;
                    }
                }
                if (!$found) {
                    throw new ProtocolError('not_allowed');
                }
                $state->metadata->pending = (object) [
                    'root' => $root->bytes, 'catalogue' => $catalogue->bytes, 'freshness' => $freshness->bytes,
                    'deadline' => $deadline,
                ];
                $state->time->floor = $now;

                return new Publication(durable: $catalogue->bytes);
            });
    }

    public function refresh(string $freshnessBytes): void
    {
        $ref = hash('sha256', $freshnessBytes);
        $this->journal->change('metadata', $ref, $ref, function (stdClass $state) use ($freshnessBytes): Publication {
            $pending = $state->metadata->pending ?? null;
            if ($pending === null) {
                if (($state->metadata->freshness ?? null) === $freshnessBytes) {
                    self::deadline($state, $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed));
                    return new Publication();
                }
                throw new ProtocolError('not_allowed');
            }
            if ($pending->freshness !== $freshnessBytes) {
                throw new ProtocolError('conflict');
            }
            [$root, $freshness, $catalogue] = $this->documents($pending->root, $freshnessBytes, $pending->catalogue);
            [$deadline, $floors, $now] = $this->qualify($state, $root, $freshness, $catalogue);
            $state->metadata->history = json_encode($floors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $state->metadata->deadline = $deadline;
            $state->metadata->floors = (object) ['catalogue' => (object) $floors['catalogue'], 'freshness' => (object) $floors['freshness']['stamp']];
            $state->metadata->catalogue = $catalogue->bytes;
            $state->metadata->freshness = $freshness->bytes;
            $state->metadata->pending = null;
            self::rememberRoot($state, 'distribution', $root);
            $state->time->floor = $now;
            foreach ($catalogue->signed->releases as $release) {
                $ref = hash('sha256', $this->codec->encode($release->target));
                $state->targets->$ref = $release;
            }

            return new Publication(durable: $freshnessBytes);
        });
    }

    /** @return array{Envelope,Envelope,Envelope} */
    private function documents(string $root, string $freshness, string $catalogue): array
    {
        $result = [
            $this->codec->decode($root, DocumentType::DistributionRoot),
            $this->codec->decode($freshness, DocumentType::Freshness),
            $this->codec->decode($catalogue, DocumentType::Catalogue),
        ];
        foreach ($result as $document) {
            $this->scope->check($document);
        }

        return $result;
    }

    /** @return array{int,array<string,mixed>,int} */
    private function qualify(stdClass $state, Envelope $root, Envelope $freshness, Envelope $catalogue): array
    {
        $now = $this->decision->sample($state->time->floor ?? null, $this->clockConfirmed);
        $previous = $state->roots->distribution ?? null;
        if ($previous === null) {
            TrustVerifier::bootstrap($root, $root->reference(), $now);
        } elseif ($previous !== $root->bytes) {
            TrustVerifier::rotate($this->codec->decode($previous, DocumentType::DistributionRoot), $root, $now);
        }
        if (isset($state->roots->licensing) && array_intersect_key(TrustVerifier::bindings($root),
            TrustVerifier::bindings($this->codec->decode($state->roots->licensing, DocumentType::LicensingRoot)))) {
            throw new ProtocolError('trust_scope_mismatch');
        }
        $deadline = min(TrustVerifier::leaf($root, $catalogue, $now), TrustVerifier::leaf($root, $freshness, $now));
        $floors = isset($state->metadata->history)
            ? json_decode($state->metadata->history, true, 32, JSON_THROW_ON_ERROR)
            : ['catalogue' => null, 'releases' => []];
        $observe = new DistributionFloors($this->codec);
        $observe->observeFreshness($floors, $freshness, $root, $deadline);
        $observe->observeCatalogue($floors, $catalogue, $freshness);

        return [$deadline, $floors, $now];
    }

    public static function rememberRoot(stdClass $state, string $role, Envelope $root): void
    {
        $version = $root->signed->rootVersion;
        $state->roots->$role = $root->bytes;
        $state->roots->floors ??= new stdClass();
        $state->roots->floors->$role = (object) ['version' => $version, 'epoch' => $root->signed->epoch, 'sha256' => $root->sha256];
        $history = $role . 'Chain';
        $state->roots->$history ??= new stdClass();
        $state->roots->$history->{'v' . $version} = $root->bytes;
    }

    public static function deadline(stdClass $state, int $now): int
    {
        if (isset($state->metadata->pending) || $now >= ($state->metadata->deadline ?? 0)) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $state->metadata->deadline;
    }

    public static function target(stdClass $state, string $product, string $ref, int $now): stdClass
    {
        self::deadline($state, $now);
        $release = $state->targets->$ref ?? null;
        if ($release === null || $release->target->productId !== $product || $release->status !== 'published'
            || $release->target->access !== 'entitlement') {
            throw new ProtocolError('not_allowed');
        }

        return $release->target;
    }
}
