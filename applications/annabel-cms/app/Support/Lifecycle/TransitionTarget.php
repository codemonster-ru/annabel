<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Modules\Core\Services\ModuleTableClaims;
use Codemonster\Cms\Support\Assets\AssetHttpVerifier;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\AssetStore;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Database\Contracts\ConnectionInterface;

final class TransitionTarget
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ThemeDeployment $themes,
        private readonly ConnectionInterface $db,
    ) {
    }

    public function staged(DeploymentTransition $transition, ?string $ca): void
    {
        $description = $transition->description();
        $pins = $description['target'];
        $this->assets($transition, $ca);
        $module = $this->module($description);
        $records = $this->installations->snapshot();
        unset($records[$module->name]);
        $owners = $this->modules->eligible($records, stagedOwner: $pins['owner']['enabled'] ? $module : null)->modules;
        if ($pins['owner']['enabled'] && !isset($owners[$module->name])) {
            throw new ModuleBootFailure('extension_target_owner_ineligible');
        }
        if ($description['action'] === 'update') {
            $this->assertDependents($module, $records, $owners);
        }
        if ($description['component'] === 'compatible') {
            $this->validatePages($pins, $owners);
        }
        $this->themeArtifact($pins);
    }

    public function assets(DeploymentTransition $transition, ?string $ca): void
    {
        $description = $transition->description();
        $pins = $description['target'];
        DeploymentSnapshot::assertRelease($pins);
        $store = new AssetStore((string) env('CMS_ASSET_STORE'));
        $metadata = $store->verifyActive($pins['assets']);
        $module = $this->module($description);
        if ($module->assets !== []) {
            $catalogue = $store->catalogue($pins['assets'], AssetScope::Public);
            $manifest = ModuleManifest::json(ArtifactIntegrity::path($module->path, $module->assets['manifest']));
            $owner = 'module/' . strtolower($module->name);
            foreach ($manifest['files'] as $name => $file) {
                if (($metadata['files']['modules/' . strtolower($module->name) . '/' . $name]['sha256'] ?? null) !== $file['sha256']) {
                    throw new ModuleBootFailure('extension_target_module_assets_invalid');
                }
            }
            foreach ($manifest['entries'] as $entry) {
                $asset = $catalogue->entries[$owner . ':' . $entry['name']] ?? null;
                if ($asset === null || $asset->owner !== $owner || $asset->version !== $module->version
                    || $asset->artifact !== $module->digest || $asset->sha256 !== $manifest['files'][$entry['file']]['sha256']
                ) {
                    throw new ModuleBootFailure('extension_target_module_assets_invalid');
                }
            }
        }
        $configuredAge = env('CMS_ASSET_STATIC_MAX_AGE');
        if ($configuredAge !== null && (!is_string($configuredAge) || !ctype_digit($configuredAge) || strlen($configuredAge) > 9)) {
            throw new ModuleBootFailure('extension_asset_cache_age_invalid');
        }
        AssetHttpVerifier::verify(
            (string) env('CMS_ORIGIN'),
            $pins['assets'],
            $metadata['files'],
            $ca,
            $configuredAge === null ? 31536000 : (int) $configuredAge,
        );
    }

    public function installed(DeploymentTransition $transition, bool $beforeEnable = false, ?string $currentPages = null): void
    {
        $description = $transition->description();
        $pins = $description['target'];
        DeploymentSnapshot::assertRelease($pins);
        $module = $this->module($description);
        $records = $this->installations->snapshot();
        $row = $records[$module->name] ?? null;
        if (($row['artifact_digest'] ?? null) !== $module->digest || $row['installed_version'] !== $module->version
            || $row['is_enabled'] !== (!$beforeEnable && $pins['owner']['enabled'])
            || $this->installations->schemaIssues([$module->name => $module]) !== []
        ) {
            throw new ModuleBootFailure('extension_target_owner_invalid');
        }
        (new ModuleTableClaims($this->db))->assertPhysical($module);
        $owners = $this->modules->eligible($records, $beforeEnable && $pins['owner']['enabled'] ? $module->name : null)->modules;
        if ($pins['owner']['enabled'] && !isset($owners[$module->name])) {
            throw new ModuleBootFailure('extension_target_owner_ineligible');
        }
        if ($description['action'] === 'update') {
            $this->assertDependents($module, $records, $owners);
        }
        $this->validatePages($pins, $owners, $currentPages);
        $this->themeArtifact($pins);
        if (DeploymentSnapshot::theme((new ThemeState())->active()) != $pins['theme']) {
            throw new ModuleBootFailure('extension_target_theme_state_invalid');
        }
    }

    /**
     * @param array<string,array<string,mixed>> $records
     * @param array<string,ModuleDefinition> $eligible
     */
    private function assertDependents(ModuleDefinition $module, array $records, array $eligible): void
    {
        $dependents = $this->modules->installedDependents($module->name, $records, enabledOnly: true);
        if (array_diff($dependents, array_keys($eligible)) !== []) {
            throw new ModuleBootFailure('extension_target_dependent_ineligible');
        }
    }

    /** @param array<string,mixed> $description */
    private function module(array $description): ModuleDefinition
    {
        $pin = $description['target']['owner'];
        $module = $this->modules->verified($description['module'], $pin['digest']);
        if ($module === null || $module->version !== $pin['version']) {
            throw new ModuleBootFailure('extension_target_owner_invalid');
        }

        return $module;
    }

    /** @param array<string,mixed> $pins */
    private function themeArtifact(array $pins): void
    {
        $theme = $pins['theme'];
        $verified = $this->themes->target($this->themes->snapshot(), $theme['id'], $theme['version'], $theme['digest']);
        if ($verified['schemaDigest'] !== $theme['schema']) {
            throw new ModuleBootFailure('extension_target_theme_state_invalid');
        }
    }

    /**
     * @param array<string,mixed> $pins
     * @param array<string,ModuleDefinition> $owners
     */
    private function validatePages(array $pins, array $owners, ?string $currentPages = null): void
    {
        $registry = ComponentRegistry::load(base_path(), $pins['assets'], $pins['registry'], $owners);
        if (DeploymentSnapshot::pages($registry) !== ($currentPages ?? $pins['pages'])) {
            throw new ModuleBootFailure('extension_target_page_inventory_changed');
        }
    }
}
