<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Support\StrictJson;

final class ThemeSettings
{
    /** @return list<array<string, mixed>> */
    public static function schema(?string $path): array
    {
        if ($path === null) {
            return [];
        }
        $data = ThemeMetadata::object(StrictJson::read($path, 32768, 16), ['schemaVersion', 'fields']);
        if ($data['schemaVersion'] !== 1 || !is_array($data['fields']) || count($data['fields']) > 32) {
            throw new ThemeFailure('theme_settings_schema_invalid');
        }
        $fields = [];
        foreach ($data['fields'] as $field) {
            $fields[] = self::field($field);
        }
        $keys = array_column($fields, 'key');
        if (count(array_unique($keys)) !== count($keys)) {
            throw new ThemeFailure('theme_settings_key_duplicate');
        }
        self::values($fields, []);

        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $schema
     * @param array<string, mixed> $values
     * @return array<string, bool|int|string>
     */
    public static function values(array $schema, array $values): array
    {
        if (array_diff(array_keys($values), array_column($schema, 'key'))) {
            throw new ThemeFailure('theme_settings_key_unknown');
        }
        $result = [];
        foreach ($schema as $field) {
            $key = $field['key'];
            $result[$key] = self::value($field, array_key_exists($key, $values) ? $values[$key] : $field['default']);
        }
        if (strlen(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 16384) {
            throw new ThemeFailure('theme_settings_snapshot_limit');
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private static function field(mixed $field): array
    {
        $types = [
            'string' => [['maxLength'], ['multiline']],
            'boolean' => [[], []],
            'integer' => [['min', 'max'], []],
            'enum' => [['values'], []],
            'color' => [[], []],
            'url' => [['allowed'], []],
        ];
        $type = is_object($field) ? ($field->type ?? null) : null;
        if (!is_string($type) || !isset($types[$type])) {
            throw new ThemeFailure('theme_settings_type_invalid');
        }
        [$required, $optional] = $types[$type];
        $field = ThemeMetadata::object($field, ['key', 'type', 'label', 'default', ...$required], ['labelKey', ...$optional]);
        if (!is_string($field['key']) || !preg_match('/\A[a-z][a-zA-Z0-9]{0,47}\z/D', $field['key'])
            || (array_key_exists('labelKey', $field) && !ThemeTexts::validKey($field['labelKey']))
        ) {
            throw new ThemeFailure('theme_settings_field_invalid');
        }
        $field['label'] = ThemeMetadata::text($field['label'], 80);
        $valid = match ($type) {
            'string' => is_int($field['maxLength']) && $field['maxLength'] >= 1 && $field['maxLength'] <= 512
                && (!array_key_exists('multiline', $field) || is_bool($field['multiline'])),
            'integer' => is_int($field['min']) && is_int($field['max']) && $field['min'] >= -2147483648
                && $field['max'] <= 2147483647 && $field['min'] <= $field['max'],
            'enum' => is_array($field['values']) && count($field['values']) >= 1 && count($field['values']) <= 16
                && count(array_filter($field['values'], ThemeMetadata::segment(...))) === count($field['values'])
                && count(array_unique($field['values'])) === count($field['values']),
            'url' => in_array($field['allowed'], ['same-origin', 'https'], true),
            default => true,
        };
        if (!$valid) {
            throw new ThemeFailure('theme_settings_constraint_invalid');
        }
        $field['default'] = self::value($field, $field['default']);

        return $field;
    }

    /** @param array<string, mixed> $field */
    private static function value(array $field, mixed $value): bool|int|string
    {
        if ($field['type'] === 'string') {
            return ThemeMetadata::text($value, $field['maxLength'], $field['multiline'] ?? false, required: false);
        }
        $valid = match ($field['type']) {
            'boolean' => is_bool($value),
            'integer' => is_int($value) && $value >= $field['min'] && $value <= $field['max'],
            'enum' => in_array($value, $field['values'], true),
            'color' => is_string($value) && preg_match('/\A#[0-9a-fA-F]{6}\z/D', $value) === 1,
            'url' => is_string($value) && self::url($value, $field['allowed']),
            default => false,
        };
        if (!$valid) {
            throw new ThemeFailure('theme_settings_value_invalid');
        }

        return $field['type'] === 'color' ? strtolower($value) : $value;
    }

    private static function url(string $value, string $policy): bool
    {
        if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value) || str_contains($value, '\\')
            || preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i', $value)
        ) {
            return false;
        }
        if ($policy === 'same-origin') {
            return preg_match('~\A/(?:pages/[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,118}[a-zA-Z0-9])?)?\z~D', $value) === 1;
        }
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $url = parse_url($value);

        return ($url['scheme'] ?? null) === 'https' && isset($url['host'])
            && !isset($url['user']) && !isset($url['pass'])
            && filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
