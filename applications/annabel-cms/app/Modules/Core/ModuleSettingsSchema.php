<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Support\Components\ComponentSchema;
use Codemonster\Cms\Support\StrictJson;
use RuntimeException;
use stdClass;

/** @internal Validation shared by admission, Admin presentation and JSON endpoints. */
final readonly class ModuleSettingsSchema
{
    private const MAX_INTEGER = 2_147_483_647;

    /** @param array<string, array<string, mixed>> $fields */
    private function __construct(public int $version, private array $fields)
    {
    }

    /** @param array<string, string> $labels */
    public static function read(string $root, string $path, array $labels): self
    {
        if ($path !== 'config/settings.json') {
            throw new RuntimeException('invalid_module_settings_schema');
        }
        $schema = ModuleManifestV2::shape(
            StrictJson::read(ArtifactIntegrity::path($root, $path), 16_384, 8),
            ['settings_schema_version', 'fields'],
        );
        if (!self::revision($schema['settings_schema_version']) || !is_array($schema['fields'])
            || $schema['fields'] === [] || count($schema['fields']) > 16
        ) {
            throw new RuntimeException('invalid_module_settings_schema');
        }
        $fields = [];
        foreach ($schema['fields'] as $item) {
            $specific = match ($item->type ?? null) {
                'text', 'multiline' => ['max_bytes'],
                'boolean' => [],
                'integer' => ['min', 'max'],
                'enum' => ['options'],
                default => throw new RuntimeException('invalid_module_settings_type'),
            };
            $field = ModuleManifestV2::shape($item, ['key', 'type', 'label_key', 'default', ...$specific]);
            $key = $field['key'];
            if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_]{0,47}\z/D', $key) || isset($fields[$key])) {
                throw new RuntimeException('invalid_module_settings_field');
            }
            self::label($field['label_key'], $labels);
            if (isset($field['max_bytes']) && (!is_int($field['max_bytes']) || $field['max_bytes'] < 1
                || $field['max_bytes'] > ($field['type'] === 'multiline' ? 4096 : 1024))
            ) {
                throw new RuntimeException('invalid_module_settings_bounds');
            }
            if ($field['type'] === 'integer' && (!is_int($field['min']) || !is_int($field['max'])
                || $field['min'] < -2_147_483_648 || $field['max'] > self::MAX_INTEGER || $field['min'] > $field['max'])
            ) {
                throw new RuntimeException('invalid_module_settings_bounds');
            }
            if ($field['type'] === 'enum') {
                $field['options'] = self::options($field['options'], $labels);
            }
            if (!self::value($field, $field['default'])) {
                throw new RuntimeException('invalid_module_settings_default');
            }
            $fields[$key] = $field;
        }

        return new self($schema['settings_schema_version'], $fields);
    }

    /** @param array<string, string> $labels */
    public static function label(mixed $key, array $labels): string
    {
        if (!ModuleTranslations::validKey($key) || !isset($labels[$key])) {
            throw new RuntimeException('module_settings_label_missing');
        }

        return $key;
    }

    /**
     * @param array<string, string> $labels
     * @return list<array<string, string>>
     */
    private static function options(mixed $value, array $labels): array
    {
        if (!is_array($value) || $value === [] || count($value) > 16) {
            throw new RuntimeException('invalid_module_settings_enum');
        }
        $options = [];
        foreach ($value as $item) {
            $option = ModuleManifestV2::shape($item, ['value', 'label_key']);
            if (!is_string($option['value']) || !preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/D', $option['value'])
                || isset($options[$option['value']])
            ) {
                throw new RuntimeException('invalid_module_settings_enum');
            }
            self::label($option['label_key'], $labels);
            $options[$option['value']] = $option;
        }

        return array_values($options);
    }

    /** @return list<array<string, mixed>> */
    public function fields(ModuleDefinition $module, string $locale): array
    {
        $fields = [];
        foreach ($this->fields as $field) {
            $field['label'] = ModuleTranslations::get($module, $locale, $field['label_key']);
            unset($field['label_key']);
            if (isset($field['options'])) {
                $field['options'] = array_map(static fn (array $option): array => [
                    'value' => $option['value'], 'label' => ModuleTranslations::get($module, $locale, $option['label_key']),
                ], $field['options']);
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * @return array{revision: int, values: array<string, mixed>}
     */
    public function envelope(stdClass $payload, bool $write): array
    {
        $revision = $write ? 'expected_revision' : 'revision';
        $payload = ModuleManifestV2::shape($payload, [$revision, 'values']);
        if (!self::revision($payload[$revision]) || !$payload['values'] instanceof stdClass) {
            throw new RuntimeException('invalid_module_settings_revision');
        }
        $values = get_object_vars($payload['values']);
        if (array_diff_key($values, $this->fields) || array_diff_key($this->fields, $values)) {
            throw new RuntimeException('invalid_module_settings_values');
        }

        return ['revision' => $payload[$revision], 'values' => $values];
    }

    /**
     * @param array<string, mixed> $values
     * @return list<string>
     */
    public function invalidFields(array $values): array
    {
        $invalid = [];
        foreach ($this->fields as $key => $field) {
            if (!self::value($field, $values[$key] ?? null)) {
                $invalid[] = $key;
            }
        }

        return $invalid;
    }

    private static function revision(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= self::MAX_INTEGER;
    }

    /** @param array<string, mixed> $field */
    private static function value(array $field, mixed $value): bool
    {
        return match ($field['type']) {
            'text', 'multiline' => ComponentSchema::text($value, 0, $field['max_bytes'], $field['type'] === 'multiline'),
            'boolean' => is_bool($value),
            'integer' => is_int($value) && $value >= $field['min'] && $value <= $field['max'],
            'enum' => is_string($value) && in_array($value, array_column($field['options'], 'value'), true),
            default => false,
        };
    }
}
