<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Support\Themes\ThemeMetadata;
use stdClass;

final readonly class ComponentTexts
{
    /** @param array<string,array<string,string>> $catalogues */
    private function __construct(private string $locale, private string $default, private array $catalogues)
    {
    }

    public static function for(stdClass $definition, string $locale): self
    {
        $catalogues = [];
        foreach ((array) $definition->texts->catalogues as $tag => $catalogue) {
            $catalogues[$tag] = get_object_vars($catalogue);
        }

        return new self(ThemeMetadata::locale($locale) ?? 'en', $definition->texts->default, $catalogues);
    }

    /** @param array<string, scalar> $params */
    public function get(string $key, array $params = [], string $fallback = ''): string
    {
        $locale = $this->localeFor($key);
        if ($locale === null) {
            return $fallback;
        }
        $tokens = [];
        foreach ($params as $name => $value) {
            $tokens['{' . $name . '}'] = (string) $value;
        }

        return strtr($this->catalogues[$locale][$key], $tokens);
    }

    public function localeFor(string $key): ?string
    {
        foreach (array_unique([$this->locale, explode('-', $this->locale, 2)[0], $this->default]) as $tag) {
            if (isset($this->catalogues[$tag][$key])) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * @param list<stdClass> $fields
     * @return list<stdClass>
     */
    public function fields(array $fields): array
    {
        return array_map($this->descriptor(...), $fields);
    }

    private function descriptor(stdClass $field): stdClass
    {
        $output = clone $field;
        if (isset($field->key)) {
            $output->label = isset($field->labelKey) ? $this->get($field->labelKey, fallback: $field->key) : $field->key;
        }
        if ($field->type === 'object') {
            $output->fields = $this->fields($field->fields);
        } elseif ($field->type === 'list') {
            $output->item = $this->descriptor($field->item);
        }

        return $output;
    }
}
