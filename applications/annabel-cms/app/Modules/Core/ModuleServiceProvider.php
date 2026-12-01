<?php

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Annabel\Providers\ServiceProvider;
use Codemonster\Cms\Modules\Core\Contracts\ModuleMessages;
use Codemonster\Cms\Modules\Core\Contracts\ModulePublicPage;
use Codemonster\Cms\Support\Installation\InstallationState;
use Psr\Clock\ClockInterface;

class ModuleServiceProvider extends ServiceProvider
{
    public function register(?ModuleOperationLock $operationLock = null): void
    {
        $this->app()->singleton(
            InstallationState::class,
            fn () => new InstallationState(
                base_path('storage/app/setup/installed.json'),
                $this->app()->make(ClockInterface::class),
            ),
        );
        $this->app()->singleton(
            ModuleManager::class,
            fn () => new ModuleManager($this->app(), $operationLock),
        );
        $this->app()->singleton(ModuleRequestScope::class, ModuleRequestScope::class);
        $this->app()->bind(ModuleMessages::class, ModuleMessageCatalog::class);
        $this->app()->bind(ModulePublicPage::class, ModulePublicRenderer::class);
    }

    public function boot(bool $systemOnly = false, ?ModuleProfile $profile = null): void
    {
        $manager = $this->app()->make(ModuleManager::class);
        $manager->bootAll(systemOnly: $systemOnly, profile: $profile);
    }
}
