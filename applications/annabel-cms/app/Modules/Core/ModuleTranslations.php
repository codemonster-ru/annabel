<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Support\StrictJson;
use RuntimeException;

/** @internal Bounded, plain-text catalogues owned by an admitted artifact. */
final class ModuleTranslations
{
    /** @return array<string, array<string, string>> */
    public static function read(string $root, mixed $declaration): array
    {
        $fields = ModuleManifestV2::shape($declaration, ['defaultLocale', 'catalogues']);
        if ($fields['defaultLocale'] !== 'en') {
            throw new RuntimeException('invalid_module_localization');
        }
        $catalogues = [];
        foreach (ModuleManifestV2::shape($fields['catalogues'], ['en'], ['ru']) as $locale => $file) {
            if ($file !== 'locales/' . $locale . '.json') {
                throw new RuntimeException('invalid_module_localization');
            }
            $catalogue = get_object_vars(StrictJson::read(ArtifactIntegrity::path($root, $file), 65_536, 16));
            if (count($catalogue) > 512) {
                throw new RuntimeException('invalid_module_localization');
            }
            foreach ($catalogue as $key => $value) {
                if (!self::validKey($key) || !ModuleManifestV2::label($value, 512) || strpbrk($value, '{}') !== false) {
                    throw new RuntimeException('invalid_module_localization');
                }
            }
            $catalogues[$locale] = $catalogue;
        }

        return $catalogues;
    }

    public static function validKey(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 96 && preg_match('/\A[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*\z/D', $value) === 1;
    }

    public static function get(ModuleDefinition $module, string $locale, string $key): string
    {
        $catalogues = $module->metadata['localization'] ?? [];
        $locale = strtolower($locale);
        $text = $catalogues[$locale][$key] ?? $catalogues[explode('-', $locale, 2)[0]][$key] ?? $catalogues['en'][$key] ?? null;
        if (!is_string($text)) {
            error_log('Annabel module message unavailable for ' . $module->name . ': ' . (self::validKey($key) ? $key : '[invalid]'));

            return '…';
        }

        return $text;
    }
}
