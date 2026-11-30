<?php

namespace Codemonster\Cms\Modules\Setup;

use Codemonster\Annabel\Providers\ServiceProvider;
use Codemonster\Cms\Modules\Setup\Services\EnvironmentFile;
use Codemonster\Cms\Modules\Setup\Services\SetupAssetManager;
use Codemonster\Cms\Modules\Setup\Services\SystemRequirements;
use Codemonster\Cms\Support\Assets\AssetRuntime;

class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app()->singleton(
            EnvironmentFile::class,
            fn () => new EnvironmentFile(base_path(EnvironmentFile::PATH)),
        );

        $this->app()->singleton(
            SetupAssetManager::class,
            fn () => new SetupAssetManager($this->app(), $this->app()->make(AssetRuntime::class)),
        );

        $this->app()->singleton(
            SystemRequirements::class,
            fn () => new SystemRequirements(base_path()),
        );
    }
}
