<?php

declare(strict_types=1);

namespace AnnabelExtension\Northstar\Noticeboard;

use Codemonster\Annabel\Providers\ServiceProvider;

final class Provider extends ServiceProvider
{
    public function register(): void
    {
        $this->app()->singleton(NoticeStore::class, NoticeStore::class);
        $this->app()->bind(NoticeReader::class, fn (): NoticeReader => $this->app()->make(NoticeStore::class));
    }
}
