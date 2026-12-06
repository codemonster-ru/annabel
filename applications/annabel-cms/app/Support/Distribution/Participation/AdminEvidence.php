<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Participation;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Distribution\Discovery\OperatorCandidate;
use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use stdClass;

/** Rebuildable operator evidence for display. Lifecycle never reads these files. */
final readonly class AdminEvidence
{
    public function __construct(private AuthorityFiles $local, private AuthorityFiles $independent)
    {
    }

    /** The caller holds the operator lock and has verified $catalogue through MetadataSession. */
    public function rememberCatalogue(PolicySnapshot $policy, Envelope $catalogue): void
    {
        $this->publish(self::catalogueName($policy), (new EnvelopeCodec())->encode($catalogue->signed));
    }

    /** @return array<string,stdClass> Exact public targets authenticated by the currently protected policy. */
    public function catalogue(PolicySnapshot $policy): array
    {
        $bytes = $this->matching(self::catalogueName($policy), DocumentType::Catalogue->bytes());
        if ($bytes === null) {
            return [];
        }

        $document = json_decode($bytes, false, 33, JSON_THROW_ON_ERROR);
        $pins = array_column($policy->body->targets, null, 'targetRef');
        if (!$document instanceof stdClass || ($document->publisherId ?? null) !== $policy->body->scope->publisherId
            || ($document->repositoryId ?? null) !== $policy->body->scope->repositoryId
            || !is_array($document->releases ?? null) || count($document->releases) !== count($pins)
        ) {
            throw new ModuleBootFailure('distribution_evidence_unavailable');
        }

        $codec = new EnvelopeCodec();
        $targets = [];
        foreach ($document->releases as $release) {
            if (!$release instanceof stdClass || !(($release->target ?? null) instanceof stdClass)) {
                throw new ModuleBootFailure('distribution_evidence_unavailable');
            }
            $ref = hash('sha256', $codec->encode($release->target));
            if (!isset($pins[$ref]) || isset($targets[$ref]) || $pins[$ref]->withdrawnAt !== ($release->withdrawnAt ?? null)) {
                throw new ModuleBootFailure('distribution_evidence_unavailable');
            }
            $targets[$ref] = $release->target;
        }

        return $targets;
    }

    /** The caller holds the operator lock and has completed exact archive seal and rechecked participation. */
    public function rememberHandoff(string $base, string $release, PackageTarget $target, int $verifiedAt): void
    {
        $path = OperatorCandidate::directory($base, $target->kind === PackageKind::Theme) . '/' . $target->slot;
        $stat = PackageFiles::directory($path);
        if (($stat['mode'] & 0777) !== 0700) {
            throw new ModuleBootFailure('distribution_evidence_unavailable');
        }
        $body = (object) [
            'release' => $release, 'target' => $target->targetRef, 'verifiedAt' => $verifiedAt,
        ];
        $this->publish('candidate-' . $target->targetRef . '.json', (new EnvelopeCodec())->encode($body));
    }

    public function handoffTime(string $release, string $ref): ?int
    {
        $bytes = $this->matching('candidate-' . $ref . '.json', 1_024);
        if ($bytes === null) {
            return null;
        }
        $receipt = json_decode($bytes, false, 8, JSON_THROW_ON_ERROR);
        if (!$receipt instanceof stdClass || ($receipt->target ?? null) !== $ref || ($receipt->release ?? null) !== $release
            || !is_int($receipt->verifiedAt ?? null)
        ) {
            return null;
        }

        return $receipt->verifiedAt;
    }

    private function matching(string $name, int $limit): ?string
    {
        $bytes = $this->local->bytes($name, $limit);
        if ($bytes !== $this->independent->bytes($name, $limit)) {
            throw new ModuleBootFailure('distribution_evidence_unavailable');
        }

        return $bytes;
    }

    private function publish(string $name, string $bytes): void
    {
        $this->local->publish($name, $bytes);
        $this->independent->publish($name, $bytes);
    }

    private static function catalogueName(PolicySnapshot $policy): string
    {
        return 'admin-' . hash('sha256', $policy->bytes) . '.json';
    }
}
