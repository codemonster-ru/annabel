<?php

namespace Codemonster\Cms\Support;

final class InterfaceLocale
{
    public static function supported(mixed $value): ?string
    {
        return $value === 'en' || $value === 'ru' ? $value : null;
    }

    public static function admin(mixed $individual = null): string
    {
        return self::supported($individual) ?? self::supported(config('cms.admin_locale')) ?? 'en';
    }

    public static function setup(mixed $choice): string
    {
        return self::supported($choice) ?? self::supported(config('cms.setup_locale')) ?? 'en';
    }
}
