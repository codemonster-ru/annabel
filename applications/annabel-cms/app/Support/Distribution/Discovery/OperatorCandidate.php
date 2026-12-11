<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Discovery;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationAuthority;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Psr\Clock\ClockInterface;
use stdClass;

final class OperatorCandidate
{
    /** @return array{handle:string,targetRef:string,archiveSha256:string,existing:bool} */
    public static function seal(string $release, string $archive, PackageTarget $target, ParticipationAuthority $policy, ClockInterface $clock): array
    {
        BoundedJson::validate($target->canonical, DocumentType::Catalogue->bytes(), 32, 262_144);
        /** @var stdClass $tuple */
        $tuple = json_decode($target->canonical, false, 33, JSON_THROW_ON_ERROR);
        $authorize = static function () use ($tuple, $target, $policy, $clock): void {
            $receipt = $policy->requireTarget(
                $tuple->extension->kind,
                $tuple->extension->id,
                $tuple->extension->version,
                $tuple->package->treeSha256,
                $clock->now()->getTimestamp(),
                $tuple->owner->subtreeSha256 ?? null,
            );
            if ($receipt['targetRef'] !== $target->targetRef) {
                throw new ModuleBootFailure('participation_target_unknown');
            }
        };
        $authorize();
        $staging = self::directory($release, $target->kind === PackageKind::Theme);
        $result = (new PackageExtractor())->extract($archive, $target, $staging);
        $authorize();

        return [
            'handle' => 'distribution-' . $target->slot,
            'targetRef' => $result['targetRef'], 'archiveSha256' => $result['archiveSha256'], 'existing' => $result['existing'],
        ];
    }

    public static function relative(string $handle): ?string
    {
        if (preg_match('/\Adistribution-([a-f0-9]{64})\z/D', $handle, $match) !== 1) {
            return null;
        }

        return 'distribution-candidates/' . $match[1] . '/artifact';
    }

    public static function directory(string $release, bool $theme): string
    {
        return $release . ($theme ? '/theme-artifacts' : '/extensions') . '/distribution-candidates';
    }
}
