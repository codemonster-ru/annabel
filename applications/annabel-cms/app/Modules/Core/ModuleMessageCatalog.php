<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Core\Contracts\ModuleMessages;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Cms\Support\Themes\ThemeMetadata;

/** @internal The active owning route determines both the catalogue and its locale. */
final readonly class ModuleMessageCatalog implements ModuleMessages
{
    public function __construct(
        private ModuleRequestScope $route,
        private SiteSettings $settings,
        private UserSessionInterface $users,
    ) {
    }

    public function get(string $owner, string $key): string
    {
        $module = $this->route->owner();
        if ($module->name !== $owner || !isset($module->metadata['localization']['en'])) {
            throw new PublicHttpException(503, 'The module message catalogue is unavailable.');
        }
        $locale = $this->route->public() ? self::publicLocale($this->settings)
            : InterfaceLocale::admin($this->users->current()?->adminLocale);

        return ModuleTranslations::get($module, $locale, $key);
    }

    public static function publicLocale(SiteSettings $settings): string
    {
        return ThemeMetadata::locale($settings->current()->locale) ?? 'en';
    }
}
