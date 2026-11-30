<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\StrictJson;

final readonly class ThemeTexts
{
    /** @param array<string, array<string, string>> $catalogues */
    public function __construct(private string $locale, private string $default, private array $catalogues)
    {
    }

    public static function validKey(mixed $key): bool
    {
        return is_string($key) && strlen($key) <= 96 && preg_match('/\A[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*\z/D', $key) === 1;
    }

    /** @return array{default: string, catalogues: array<string, array<string, string>>} */
    public static function load(string $root, mixed $data): array
    {
        $spec = ThemeMetadata::object($data, ['defaultLocale', 'catalogues']);
        $default = ThemeMetadata::locale($spec['defaultLocale']);
        $files = $spec['catalogues'] instanceof \stdClass ? get_object_vars($spec['catalogues']) : [];
        if ($default === null || count($files) > 8) {
            throw new ThemeFailure('theme_locales_invalid');
        }
        $catalogues = $parameters = [];
        foreach ($files as $tag => $file) {
            $locale = ThemeMetadata::locale($tag);
            if ($locale === null || isset($catalogues[$locale]) || !ThemeMetadata::path($file)) {
                throw new ThemeFailure('theme_locale_file_invalid');
            }
            $values = get_object_vars(StrictJson::read(ArtifactIntegrity::path($root, $file), 65536, 16));
            if (count($values) > 512) {
                throw new ThemeFailure('theme_locale_limit');
            }
            foreach ($values as $key => $value) {
                if (!self::validKey($key)) {
                    throw new ThemeFailure('theme_locale_key_invalid');
                }
                $values[$key] = ThemeMetadata::text($value, 512);
                preg_match_all('/\{([a-zA-Z][a-zA-Z0-9]*)\}/', $values[$key], $matches);
                $names = array_unique($matches[1]);
                sort($names);
                if (strpbrk(preg_replace('/\{[a-zA-Z][a-zA-Z0-9]*\}/', '', $values[$key]) ?? '', '{}<>') !== false
                    || (isset($parameters[$key]) && $parameters[$key] !== $names)) {
                    throw new ThemeFailure('theme_translation_invalid');
                }
                $parameters[$key] = $names;
            }
            $catalogues[$locale] = $values;
        }
        if (!isset($catalogues[$default])) {
            throw new ThemeFailure('theme_default_locale_missing');
        }

        return ['default' => $default, 'catalogues' => $catalogues];
    }

    /** @param array<string, scalar> $params */
    public function get(string $key, array $params = []): string
    {
        $locale = $this->localeFor($key);
        if ($locale === null) {
            error_log('Annabel theme translation missing: ' . (self::validKey($key) ? $key : '[invalid]'));

            return '…';
        }
        $tokens = [];
        foreach ($params as $name => $value) {
            if (is_scalar($value)) {
                $tokens['{' . $name . '}'] = (string) $value;
            }
        }

        return strtr($this->catalogues[$locale][$key], $tokens);
    }

    public function localeFor(string $key): ?string
    {
        $tag = ThemeMetadata::locale($this->locale) ?? 'en';
        foreach (array_unique([$tag, explode('-', $tag, 2)[0], $this->default, 'en']) as $locale) {
            if (isset($this->catalogues[$locale][$key])) {
                return $locale;
            }
        }

        return null;
    }
}
