<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemeTexts;
use stdClass;

final class ComponentManifest
{
    private const CAPABILITIES = ['ui.accordion' => 'core/pages:disclosure'];
    private const SHARED = [
        'ui/codemonster:tokens', 'ui/codemonster:styles', 'ui/codemonster:fonts',
        'ui/codemonster:utilities', 'core/pages:components',
    ];

    public static function prepare(string $root, string $id, string $cmsVersion, ?ModuleDefinition $owner): stdClass
    {
        $inventory = ArtifactIntegrity::inventory($root, 128, 8, 2097152);
        $manifest = StrictJson::read(ArtifactIntegrity::path($root, 'component.json'), 65536, 16);
        ComponentSchema::shape(
            $manifest,
            ['schemaVersion', 'id', 'name', 'version', 'compatibility', 'instanceSchemaVersion', 'dataSchema', 'settingsSchema', 'renderer'],
            ['description', 'category', 'assets', 'localization', 'preview'],
            'component',
        );
        if ($manifest->schemaVersion !== 1 || !ThemeMetadata::id($manifest->id) || $manifest->id !== $id
            || str_starts_with($id, 'annabel/') !== ($owner === null)
            || !ThemeMetadata::version($manifest->version) || !is_int($manifest->instanceSchemaVersion)
            || $manifest->instanceSchemaVersion < 1 || $manifest->instanceSchemaVersion > 2147483647
        ) {
            throw new ComponentFailure('component_manifest_identity', status: 503);
        }
        $manifest->name = self::label($manifest->name, 120);
        if (property_exists($manifest, 'description')) {
            $manifest->description = self::label($manifest->description, 512);
        }
        if (property_exists($manifest, 'category') && !ThemeMetadata::segment($manifest->category)) {
            throw new ComponentFailure('component_category');
        }
        if (property_exists($manifest, 'preview')) {
            ComponentSchema::shape($manifest->preview, ['summary'], [], 'preview');
            $manifest->preview->summary = self::label($manifest->preview->summary, 256);
        }
        $capabilities = self::compatibility($manifest->compatibility, $cmsVersion);
        $manifest->dataSchema = ComponentSchema::definition($manifest->dataSchema, false);
        $manifest->settingsSchema = ComponentSchema::definition($manifest->settingsSchema, true);
        $templates = self::templates($manifest->renderer, $inventory);
        ComponentLocator::inspect($root, $templates);
        $manifest->templates = $templates;
        $manifest->texts = property_exists($manifest, 'localization')
            ? ThemeTexts::load($root, $manifest->localization) : ['default' => 'en', 'catalogues' => []];
        foreach ($manifest->texts['catalogues'] as $catalogue) {
            foreach ($catalogue as $value) {
                self::label($value, 512);
            }
        }
        self::checkLabels($manifest->dataSchema->fields, $manifest->texts['catalogues'][$manifest->texts['default']] ?? []);
        self::checkLabels($manifest->settingsSchema->fields, $manifest->texts['catalogues'][$manifest->texts['default']] ?? []);
        $manifest->requirements = array_values(array_unique([
            ...self::assets($manifest, $owner),
            ...array_map(static fn (string $name): string => self::CAPABILITIES[$name], $capabilities),
        ]));
        $manifest->digest = hash('sha256', json_encode($inventory, JSON_THROW_ON_ERROR));
        $manifest->owner = $owner === null ? null : ['id' => $owner->name, 'version' => $owner->version, 'digest' => $owner->digest];

        return $manifest;
    }

    /** @return list<string> */
    private static function compatibility(mixed $data, string $version): array
    {
        ComponentSchema::shape($data, ['componentApi', 'uiRazor'], ['cms', 'capabilities'], 'compatibility');
        if ($data->componentApi !== 1 || $data->uiRazor !== ThemeMetadata::UI) {
            throw new ComponentFailure('component_compatibility', status: 503);
        }
        if (property_exists($data, 'cms')) {
            $cms = $data->cms;
            ComponentSchema::shape($cms, ['min', 'maxExclusive'], [], 'compatibility.cms');
            if (!ThemeMetadata::version($cms->min) || !ThemeMetadata::version($cms->maxExclusive)
                || !ThemeMetadata::version($version) || version_compare($cms->min, $cms->maxExclusive, '>=')
                || version_compare($version, $cms->min, '<') || version_compare($version, $cms->maxExclusive, '>=')
            ) {
                throw new ComponentFailure('component_cms_compatibility', status: 503);
            }
        }

        return self::allowedList(property_exists($data, 'capabilities') ? $data->capabilities : [], 8, array_keys(self::CAPABILITIES));
    }

    /**
     * @param array<string, string> $inventory
     * @return array<string, array{path:string,digest:string}>
     */
    private static function templates(mixed $data, array $inventory): array
    {
        ComponentSchema::shape($data, ['entry', 'views'], [], 'renderer');
        if ($data->entry !== 'component.main' || !$data->views instanceof stdClass
            || !isset($data->views->{'component.main'}) || count(get_object_vars($data->views)) > 8
        ) {
            throw new ComponentFailure('component_renderer');
        }
        $result = [];
        $used = [];
        foreach (get_object_vars($data->views) as $name => $path) {
            if (($name !== 'component.main' && !preg_match('/\Apartials(?:\.[a-z][a-z0-9-]*)+\z/D', $name))
                || !ThemeMetadata::path($path) || !str_starts_with($path, 'views/') || !str_ends_with($path, '.razor.php')
                || isset($used[$path]) || !AssetRules::validDigest($inventory[$path] ?? null)
            ) {
                throw new ComponentFailure('component_template');
            }
            $used[$path] = true;
            $result[$name] = ['path' => $path, 'digest' => $inventory[$path]];
        }

        return $result;
    }

    /** @return list<string> */
    private static function assets(stdClass $manifest, ?ModuleDefinition $owner): array
    {
        if (!property_exists($manifest, 'assets')) {
            return [];
        }
        ComponentSchema::shape($manifest->assets, ['required'], [], 'assets');

        return self::allowedList($manifest->assets->required, 16, self::SHARED, $owner === null ? null : 'module/' . $owner->name . ':');
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    private static function allowedList(mixed $list, int $limit, array $allowed, ?string $prefix = null): array
    {
        if (!is_array($list) || count($list) > $limit) {
            throw new ComponentFailure('component_requirements');
        }
        $seen = [];
        foreach ($list as $value) {
            if (!is_string($value) || isset($seen[$value]) || (!in_array($value, $allowed, true)
                    && ($prefix === null || !str_starts_with($value, $prefix) || !AssetRules::validId($value)))) {
                throw new ComponentFailure('component_requirement');
            }
            $seen[$value] = true;
        }

        return $list;
    }

    /**
     * @param list<stdClass> $fields
     * @param array<string,string> $catalogue
     */
    private static function checkLabels(array $fields, array $catalogue): void
    {
        foreach ($fields as $field) {
            if (isset($field->labelKey) && !isset($catalogue[$field->labelKey])) {
                throw new ComponentFailure('component_label_missing');
            }
            if ($field->type === 'object') {
                self::checkLabels($field->fields, $catalogue);
            } elseif ($field->type === 'list') {
                self::checkLabels([$field->item], $catalogue);
            }
        }
    }

    private static function label(mixed $value, int $limit): string
    {
        if (!is_string($value) || strlen($value) > $limit) {
            throw new ComponentFailure('component_text');
        }

        return ThemeMetadata::text($value, $limit);
    }
}
