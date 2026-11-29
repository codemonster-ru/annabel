<?php

namespace Codemonster\Cms\Modules\AdminPages;

use Codemonster\Annabel\Providers\ServiceProvider;
use Codemonster\Cms\Modules\AdminPages\Policies\PagePolicy;
use Codemonster\Cms\Modules\Auth\Contracts\PolicyRegistrarInterface;
use Codemonster\Cms\Modules\Pages\Models\Page;

final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $authorization = $this->app()->make(PolicyRegistrarInterface::class);

        $authorization->registerPolicy(Page::class, PagePolicy::class);
    }
}
