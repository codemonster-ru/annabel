<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Assets\AssetRenderer;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\ViteAssetManifest;
use Codemonster\Cms\Support\Installation\SetupFailure;

class SetupAssetManager
{
    private const ENTRY = 'resources/js/main.js';
    private const FAVICON = 'resources/images/setup-brand.svg';

    public function __construct(
        private Application $app,
        private AssetRuntime $runtime,
    ) {
    }

    /** @return array{head: string, body: string} */
    public function tags(): array
    {
        return $this->runtime->configured()
            ? $this->runtime->tags(AssetScope::Setup, 'system/setup:entry')
            : AssetRenderer::legacyVite($this->entrypoints());
    }

    public function themeGeneration(): ?string
    {
        if (!$this->runtime->configured()) {
            return null;
        }
        $catalogue = $this->runtime->catalogue(AssetScope::Setup);
        if ($catalogue->policy !== AssetRules::THEME_POLICY) {
            throw new SetupFailure('theme_generation_required', 503);
        }

        return $catalogue->generation;
    }

    /**
     * @return array{script: string, styles: list<string>, favicon: string|null}
     */
    public function entrypoints(): array
    {
        return (new ViteAssetManifest(
            ArtifactIntegrity::path($this->app->getBasePath(), 'public/setup/assets', directory: true),
            '/setup/assets',
            self::ENTRY,
            self::FAVICON,
        ))->entrypoints(
            'Setup assets are not built. Run: npm run build:setup',
            'Setup assets are invalid. Rebuild them with: npm run build:setup',
        );
    }
}
