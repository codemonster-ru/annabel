<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use RuntimeException;

final class ThemeDeployment
{
    public function __construct(private readonly AssetRuntime $assets)
    {
    }

    /** @return array{catalogue:AssetCatalogue,themes:array<string,array<string,mixed>>} */
    public function snapshot(): array
    {
        $catalogue = $this->assets->catalogue(AssetScope::Public);
        if ($catalogue->themeRegistry === null) {
            throw new ThemeFailure('theme_generation_required');
        }
        $root = env('CMS_ASSET_STORE') . '/generations/' . $catalogue->generation;

        try {
            return ['catalogue' => $catalogue, 'themes' => ThemeRegistry::readSnapshot($root, $catalogue->themeRegistry)];
        } catch (\RuntimeException|\JsonException $error) {
            throw new ThemeFailure('theme_registry_unavailable', previous: $error);
        }
    }

    /**
     * @param array{catalogue:AssetCatalogue,themes:array<string,array<string,mixed>>} $deployment
     * @return array<string,mixed>
     */
    public function target(array $deployment, string $id, string $version, string $digest): array
    {
        $theme = $deployment['themes'][$id] ?? null;
        if ($theme === null || $theme['version'] !== $version || !hash_equals($theme['digest'], $digest)
            || !ThemeArtifact::compatible($theme, (string) config('cms.version'))) {
            throw new ThemeFailure('theme_target_ineligible');
        }
        try {
            $owner = 'theme/' . $id;
            foreach ($theme['assets']['entries'] ?? [] as $entry) {
                $record = $deployment['catalogue']->entries[$owner . ':' . $entry['name']] ?? null;
                if ($record === null || $record->owner !== $owner || $record->version !== $version || $record->artifact !== $digest
                    || $record->sha256 !== $theme['assets']['files'][$entry['file']]['sha256']) {
                    throw new ThemeFailure('theme_asset_owner_unavailable');
                }
            }
            ThemeArtifact::ready((new ThemeRegistry(base_path()))->root($theme), $theme);
        } catch (RuntimeException $error) {
            throw new ThemeFailure('theme_artifact_unavailable', previous: $error);
        }

        return $theme;
    }

    public function recheckGeneration(string $generation): void
    {
        clearstatcache();
        if (env('CMS_ASSET_GENERATION') !== $generation) {
            throw new ThemeFailure('theme_generation_changed');
        }
        ThemeArtifact::protectedPath(env('CMS_ASSET_STORE') . '/generations/' . $generation . '/ready', false);
    }
}
