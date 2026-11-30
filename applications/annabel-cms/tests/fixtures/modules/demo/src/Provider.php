<?php

namespace AnnabelExtension\Example\Demo;

use Codemonster\Annabel\Providers\ServiceProvider;

final class Provider extends ServiceProvider
{
    public function register(): void
    {
        $this->app()->getContainer()->instance('s3.demo', 'registered');
    }
}
