<?php

namespace Codemonster\Cms\Providers;

use Codemonster\Annabel\Providers\ServiceProvider;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\RuntimeDirectory;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\RazorEngine;
use Codemonster\Ui\UiComponentProvider;
use Codemonster\View\Locator\DefaultLocator;
use Composer\InstalledVersions;

final class CodeMonsterUiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $package = InstalledVersions::getInstallPath('codemonster-ru/ui-razor');
        if ($package === null) {
            throw new \RuntimeException('UI Razor package directory is unavailable.');
        }
        $views = ArtifactIntegrity::path($package, 'resources/views', directory: true);
        $cache = RuntimeDirectory::prepare($this->app()->getBasePath(), 'storage/cache/ui-razor');
        $this->app()->make(ComponentRegistry::class)->register(new UiComponentProvider(
            new RazorEngine(new DefaultLocator($views), cachePath: $cache),
        ));
    }
}
