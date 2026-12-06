<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\DistributionSchema;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use JsonException;
use stdClass;

/**
 * An independently supplied target pin. The caller establishes the authority of the
 * catalogue or local reference before constructing this value.
 *
 * @phpstan-import-type Projection from DomainProjection
 */
final readonly class PackageTarget
{
    public PackageKind $kind;
    public ?string $subtree;
    public string $wrapper;
    public string $archiveSha256;
    public int $archiveBytes;
    public string $slot;
    private stdClass $target;

    public function __construct(public string $canonical, public string $targetRef)
    {
        $codec = new EnvelopeCodec();
        $type = DocumentType::Catalogue;
        try {
            BoundedJson::validate($canonical, $type->bytes(), ReferenceProfile::JSON_DEPTH, $type->nodes());
            $target = json_decode($canonical, false, ReferenceProfile::JSON_DEPTH + 1, JSON_THROW_ON_ERROR);
            if (!$target instanceof stdClass || $codec->encode($target) !== $canonical || hash('sha256', $canonical) !== $targetRef) {
                throw new PackageError('package_target_ref');
            }

            // Supply only schema context for one projection. There is no signed
            // envelope or authority decision in this data-only package step.
            DistributionSchema::check((object) [
                'type' => $type->value, 'format' => 1,
                'repositoryId' => $target->repositoryId ?? null, 'publisherId' => $target->publisherId ?? null,
                'epoch' => 1, 'sequence' => 1, 'issuedAt' => $target->publishedAt ?? null, 'expiresAt' => $target->publishedAt ?? null,
                'releases' => [(object) ['target' => $target, 'status' => 'published', 'withdrawnAt' => null]],
            ], $type);

            $this->kind = PackageKind::from($target->extension->kind);
            $this->subtree = $target->owner->subtreePath ?? null;
            PackageLayout::componentPath($this->kind, $this->subtree);
            $this->wrapper = self::wrapperBytes($codec, $target->productId, $target->extension, $target->package->treeSha256, $target->owner);
            $this->archiveSha256 = $target->package->archiveSha256;
            $this->archiveBytes = $target->package->archiveBytes;
            $this->slot = hash('sha256', $target->productId . '@' . $target->extension->version);
            $this->target = $target;
        } catch (ProtocolError | JsonException $error) {
            throw new PackageError('package_target_invalid', previous: $error);
        }
    }

    /** @param Projection $actual */
    public function checkProjection(array $actual): void
    {
        $codec = new EnvelopeCodec();
        if ($actual['treeSha256'] !== $this->target->package->treeSha256) {
            throw new PackageError('package_tree_digest');
        }
        if ($this->kind === PackageKind::Component && $actual['owner']?->subtreeSha256 !== $this->target->owner->subtreeSha256) {
            throw new PackageError('package_subtree_digest');
        }
        if ($this->wrapper !== self::wrapperBytes($codec, $this->target->productId, $actual['extension'], $actual['treeSha256'], $actual['owner'])) {
            throw new PackageError('package_manifest_identity');
        }
        if ($codec->encode($actual['compatibility']) !== $codec->encode($this->target->compatibility)
            || $codec->encode($actual['requires']) !== $codec->encode($this->target->requires)
        ) {
            throw new PackageError('package_manifest_projection');
        }
    }

    public static function wrapperBytes(EnvelopeCodec $codec, string $product, stdClass $extension, string $tree, ?stdClass $owner): string
    {
        $bytes = $codec->encode((object) [
            'format' => 1, 'productId' => $product, 'extension' => $extension, 'treeSha256' => $tree, 'owner' => $owner,
        ]);
        try {
            $codec->wrapper($bytes);
        } catch (ProtocolError $error) {
            throw new PackageError('package_wrapper_invalid', previous: $error);
        }

        return $bytes;
    }
}
