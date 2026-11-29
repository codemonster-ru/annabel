<?php

namespace Codemonster\Cms\Modules\Auth;

use Codemonster\Annabel\Providers\ServiceProvider;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatorInterface;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\PolicyRegistrarInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AuthenticationService;
use Codemonster\Cms\Modules\Auth\Services\AuthorizationService;
use Codemonster\Cms\Modules\Auth\Services\PermissionRegistry;
use Codemonster\Cms\Modules\Auth\Services\RememberMeService;
use Codemonster\Cms\Modules\Auth\Services\SessionUserService;

class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app()->bind(AuthenticatorInterface::class, AuthenticationService::class);
        $this->app()->bind(UserSessionInterface::class, SessionUserService::class);
        $this->app()->singleton(RememberMeService::class, RememberMeService::class);
        $this->app()->singleton(AuthorizationInterface::class, AuthorizationService::class);
        $this->app()->bind(PolicyRegistrarInterface::class, fn () => $this->app()->make(AuthorizationInterface::class));
        $this->app()->singleton(PermissionRegistry::class, PermissionRegistry::class);
    }
}
