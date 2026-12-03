<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\AdmissionCatalog;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ReferenceFaqMigration;
use Codemonster\Env\Env;

final class ReferenceFaqTransition
{
    public static function migration(DeploymentTransition $transition, string $source, string $ledger): ReferenceFaqMigration
    {
        $pins = $transition->description();
        $target = base_path();
        $parent = dirname($target);
        if ($pins['component'] !== 'reference_faq_v1_v2' || $pins['module'] !== 'example/content-reference'
            || $pins['action'] !== 'update' || $source === $target || dirname($source) !== $parent || realpath($source) !== $source
            || !is_dir($source) || (fileperms($source) & 0022) !== 0 || (fileperms($parent) & 0022) !== 0
        ) {
            throw new ModuleBootFailure('extension_faq_source_release_invalid');
        }
        $file = ArtifactIntegrity::path($source, '.env');
        $bytes = @file_get_contents($file, length: 65_537);
        if ((fileperms($file) & 0022) !== 0 || !is_string($bytes) || strlen($bytes) > 65_536) {
            throw new ModuleBootFailure('extension_faq_source_release_invalid');
        }
        $env = Env::parseToArray($bytes, strict: true);
        if (($env['CMS_EXTENSION_RELEASE_SHA256'] ?? null) !== $pins['source']['release']
            || ($env['CMS_ASSET_GENERATION'] ?? null) !== $pins['source']['assets']
            || ($env['CMS_COMPONENT_REGISTRY_SHA256'] ?? null) !== $pins['source']['registry']
            || ($env['CMS_EXTENSION_LIFECYCLE_DIR'] ?? null) !== env('CMS_EXTENSION_LIFECYCLE_DIR')
        ) {
            throw new ModuleBootFailure('extension_faq_source_release_invalid');
        }
        DeploymentSnapshot::assertRelease($pins['target']);

        return new ReferenceFaqMigration(
            self::registry($source, $pins['source']),
            self::registry($target, $pins['target']),
            $ledger,
            $transition->digest,
        );
    }

    /** @param array<string,mixed> $pins */
    private static function registry(string $release, array $pins): ComponentRegistry
    {
        $catalog = new AdmissionCatalog($release);
        $issues = [];
        $admitted = $catalog->verify($catalog->entries(), $issues);

        return ComponentRegistry::load($release, $pins['assets'], $pins['registry'], [])->withAdmittedOwners($admitted);
    }
}
