<?php

declare(strict_types=1);

namespace Codemonster\Cms\Providers;

use Codemonster\Annabel\Providers\ServiceProvider;
use Codemonster\Cms\Support\PublicHttpException;

final class PublicErrorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app()->getContainer()->instance('http.public_json_exception_types', [PublicHttpException::class]);
    }
}
