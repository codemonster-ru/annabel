<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Support\Themes\ThemeSettings;
use Codemonster\Cms\Support\Themes\ThemeTexts;
use stdClass;

final class ComponentSchema
{
    private const TYPES = [
        'string' => [['maxBytes'], ['minBytes']],
        'multiline' => [['maxBytes'], ['minBytes']],
        'boolean' => [[], []],
        'integer' => [[], ['min', 'max']],
        'decimal' => [['scale'], ['min', 'max']],
        'enum' => [['values'], []],
        'url' => [[], []],
        'color' => [[], []],
        'richText' => [[], []],
        'object' => [['fields'], []],
        'list' => [['item', 'maxItems'], ['minItems']],
    ];

    public static function definition(mixed $schema, bool $settings): stdClass
    {
        $schema = self::shape($schema, ['fields'], [], 'schema');
        if (strlen(ComponentDocument::encode($schema)) > 32768) {
            throw new ComponentFailure('schema_size');
        }
        self::fields($schema->fields, $settings, 0);

        return $schema;
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     */
    public static function shape(mixed $value, array $required, array $optional, string $path): stdClass
    {
        if (!$value instanceof stdClass) {
            throw new ComponentFailure('object_required', $path);
        }
        $keys = array_keys(get_object_vars($value));
        $unknown = array_diff($keys, $required, $optional);
        if (array_diff($required, $keys) || $unknown !== []) {
            throw new ComponentFailure('invalid_fields', $path);
        }

        return $value;
    }

    private static function fields(mixed $fields, bool $settings, int $depth): void
    {
        if (!is_array($fields) || count($fields) > 32) {
            throw new ComponentFailure('schema_fields');
        }
        $keys = [];
        foreach ($fields as $field) {
            self::descriptor($field, $settings, $depth, true);
            if (isset($keys[$field->key])) {
                throw new ComponentFailure('schema_duplicate_key');
            }
            $keys[$field->key] = true;
        }
    }

    private static function descriptor(mixed $field, bool $settings, int $depth, bool $keyed): void
    {
        $type = $field instanceof stdClass ? ($field->type ?? null) : null;
        if (!is_string($type) || !isset(self::TYPES[$type])
            || ($settings && !in_array($type, ['boolean', 'integer', 'decimal', 'enum', 'color'], true))
            || ($type === 'richText' && $depth !== 0)
            || (in_array($type, ['object', 'list'], true) && $depth >= 3)
        ) {
            throw new ComponentFailure('schema_type');
        }
        [$required, $optional] = self::TYPES[$type];
        self::shape(
            $field,
            ['type', ...($keyed ? ['key'] : []), ...$required],
            ['nullable', ...($keyed ? ['required', 'default', 'labelKey'] : []), ...$optional],
            'schema',
        );
        if (($keyed && (!is_string($field->key) || !preg_match('/\A[a-z][a-zA-Z0-9]{0,47}\z/D', $field->key)))
            || (property_exists($field, 'required') && !is_bool($field->required))
            || (property_exists($field, 'nullable') && !is_bool($field->nullable))
            || (property_exists($field, 'labelKey') && !ThemeTexts::validKey($field->labelKey))
        ) {
            throw new ComponentFailure('schema_descriptor');
        }
        $valid = match ($type) {
            'string', 'multiline' => self::bounds($field, 'minBytes', 'maxBytes', $type === 'string' ? 4096 : 98304),
            'list' => self::bounds($field, 'minItems', 'maxItems', 32),
            'integer', 'decimal' => self::range($field),
            'enum' => self::enum($field->values),
            default => true,
        };
        if (!$valid) {
            throw new ComponentFailure('schema_constraint');
        }
        if ($type === 'object') {
            self::fields($field->fields, $settings, $depth + 1);
        } elseif ($type === 'list') {
            self::descriptor($field->item, $settings, $depth + 1, false);
        }
        if (property_exists($field, 'default')) {
            $richNodes = 0;
            $field->default = self::value($field, $field->default, 'default', $richNodes);
        }
    }

    private static function bounds(stdClass $field, string $minKey, string $maxKey, int $limit): bool
    {
        $min = property_exists($field, $minKey) ? $field->{$minKey} : 0;
        $max = $field->{$maxKey};

        return is_int($min) && is_int($max) && $min >= 0 && $max >= 1 && $min <= $max && $max <= $limit;
    }

    private static function range(stdClass $field): bool
    {
        if ($field->type === 'decimal' && (!is_int($field->scale) || $field->scale < 1 || $field->scale > 6)) {
            return false;
        }
        if (!property_exists($field, 'min') && !property_exists($field, 'max')) {
            return true;
        }
        $min = self::number($field, $field->min ?? null);
        $max = self::number($field, $field->max ?? null);

        return $min !== null && $max !== null && $min <= $max;
    }

    private static function number(stdClass $field, mixed $value): ?int
    {
        if ($field->type === 'integer') {
            return is_int($value) && $value >= -2147483648 && $value <= 2147483647 ? $value : null;
        }
        if (!is_string($value) || strlen($value) > 14
            || !preg_match('/\A-?(?:0|[1-9][0-9]*)\.[0-9]{' . $field->scale . '}\z/D', $value)
        ) {
            return null;
        }
        $scaled = str_replace('.', '', $value);

        return strlen(ltrim($scaled, '-')) <= 12 && !(str_starts_with($scaled, '-') && (int) $scaled === 0)
            ? (int) $scaled : null;
    }

    private static function enum(mixed $values): bool
    {
        if (!is_array($values) || $values === [] || count($values) > 32) {
            return false;
        }
        $seen = [];
        foreach ($values as $value) {
            if ((is_string($values[0]) ? !self::text($value, 0, 120) : self::number((object) ['type' => 'integer'], $value) === null)
                || in_array($value, $seen, true)
            ) {
                return false;
            }
            $seen[] = $value;
        }

        return true;
    }

    /** @param list<stdClass> $fields */
    public static function object(array $fields, mixed $input, string $path, int &$richNodes): stdClass
    {
        if (!$input instanceof stdClass || array_diff(array_keys(get_object_vars($input)), array_column($fields, 'key'))) {
            throw new ComponentFailure('invalid_fields', $path);
        }
        $result = new stdClass();
        foreach ($fields as $field) {
            $key = $field->key;
            if (property_exists($input, $key)) {
                $result->{$key} = self::value($field, $input->{$key}, $path . '.' . $key, $richNodes);
            } elseif (($field->required ?? false) || property_exists($field, 'default')) {
                throw new ComponentFailure('field_required', $path . '.' . $key);
            }
        }

        return $result;
    }

    private static function value(stdClass $field, mixed $value, string $path, int &$richNodes): mixed
    {
        if ($value === null && ($field->nullable ?? false)) {
            return null;
        }
        if ($field->type === 'object') {
            return self::object($field->fields, $value, $path, $richNodes);
        }
        if ($field->type === 'list') {
            if (!is_array($value) || count($value) < ($field->minItems ?? 0) || count($value) > $field->maxItems) {
                throw new ComponentFailure('invalid_list', $path);
            }
            $items = [];
            foreach ($value as $i => $item) {
                $items[] = self::value($field->item, $item, $path . '.' . $i, $richNodes);
            }

            return $items;
        }
        if ($field->type === 'richText') {
            return RichText::validate($value, $path, $richNodes);
        }
        $valid = match ($field->type) {
            'string', 'multiline' => self::text($value, $field->minBytes ?? 0, $field->maxBytes, $field->type === 'multiline'),
            'boolean' => is_bool($value),
            'integer', 'decimal' => self::validNumber($field, $value),
            'enum' => in_array($value, $field->values, true),
            'url' => self::url($value),
            'color' => is_string($value) && preg_match('/\A#[0-9a-fA-F]{6}\z/D', $value) === 1,
            default => false,
        };
        if (!$valid) {
            throw new ComponentFailure('invalid_value', $path);
        }

        return $field->type === 'color' ? strtolower($value) : $value;
    }

    private static function validNumber(stdClass $field, mixed $value): bool
    {
        $number = self::number($field, $value);

        return $number !== null && (!isset($field->min)
            || ($number >= self::number($field, $field->min) && $number <= self::number($field, $field->max)));
    }

    public static function text(mixed $value, int $min, int $max, bool $multiline = false): bool
    {
        return is_string($value) && strlen($value) >= $min && strlen($value) <= $max && mb_check_encoding($value, 'UTF-8')
            && preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value) === 0;
    }

    public static function url(mixed $url): bool
    {
        if (!is_string($url)) {
            return false;
        }
        if ($url === '/' || (str_starts_with($url, '/pages/') && preg_match('/[\x00-\x20\x7f]/', $url) === 0
                && Page::validSlug(substr($url, 7)))
            || preg_match('/\A#[a-z][a-z0-9-]{0,95}\z/D', $url) === 1
        ) {
            return true;
        }

        return ThemeSettings::url($url, 'https')
            && preg_match('~\Ahttps://[A-Za-z0-9.-]+(?::443)?(?:[/?#]|\z)~D', $url) === 1;
    }
}
