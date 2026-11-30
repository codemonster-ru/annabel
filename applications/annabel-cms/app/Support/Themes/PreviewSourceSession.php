<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Session\Store;

/** Reads an existing Auth session through the published encrypted session store. */
final class PreviewSourceSession extends Store
{
    protected function setSessionCookie(): void
    {
    }

    protected function persist(): void
    {
    }
}
