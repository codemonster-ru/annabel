<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Assets\AssetRenderer;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\ViteAssetManifest;

class AdminAssetManager
{
    private const ENTRY = 'resources/js/main.js';

    public function __construct(
        private Application $app,
        private AssetRuntime $runtime,
    ) {
    }

    /** @return array{head: string, body: string, generation?: string} */
    public function tags(): array
    {
        return $this->runtime->configured()
            ? $this->runtime->tags(AssetScope::Admin, 'system/admin:entry')
            : AssetRenderer::legacyVite($this->entrypoints());
    }

    /**
     * @return array{script: string, styles: list<string>, favicon: string|null}
     */
    public function entrypoints(): array
    {
        return (new ViteAssetManifest(
            ArtifactIntegrity::path($this->app->getBasePath(), 'public/admin/assets', directory: true),
            '/admin/assets',
            self::ENTRY,
            'resources/images/codemonster-icon.svg',
        ))->entrypoints(
            'Admin assets are not built. Run: npm run build:admin',
            'Admin assets are invalid. Rebuild them with: npm run build:admin',
        );
    }
}
