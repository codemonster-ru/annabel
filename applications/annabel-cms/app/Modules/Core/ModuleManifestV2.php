<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Modules\Auth\Services\PermissionRegistry;
use RuntimeException;
use stdClass;

/** @internal The optional artifact reader for Module Author API 1. */
final class ModuleManifestV2
{
    private const SEGMENT = '[a-z][a-z0-9]*(?:-[a-z0-9]+)*';
    private const VERSION_MAX = 999_999_999;

    public static function read(string $root, stdClass $data, ?string $digest): ModuleDefinition
    {
        self::shape(
            $data,
            ['schema_version', 'type', 'id', 'version', 'module_api', 'compatibility', 'requires', 'namespace', 'source'],
            ['author', 'assets', 'provider', 'views', 'migrations', 'seeds', 'tables', 'permissions', 'server_routes', 'admin', 'localization'],
        );
        if ($data->type !== 'cms-module' || !is_string($data->id) || !self::validId($data->id)
            || !is_string($data->version) || !ModuleManifest::validVersion($data->version)
            || $data->module_api !== ModuleManifest::MODULE_API
            || $data->namespace !== self::namespace($data->id) || $data->source !== 'src'
        ) {
            throw new RuntimeException('invalid_module_metadata');
        }
        $id = $data->id;
        $namespace = self::namespace($id);
        $compatibility = self::shape($data->compatibility, ['cms', 'framework', 'php']);
        foreach ($compatibility as $platform => $constraint) {
            self::range($constraint, $platform === 'php');
        }
        if (!$data->requires instanceof stdClass) {
            throw new RuntimeException('invalid_module_dependency');
        }
        $constraints = get_object_vars($data->requires);
        foreach ($constraints as $dependency => $constraint) {
            if (!is_string($dependency) || $dependency === $id || (!self::validId($dependency)
                && (!in_array($dependency, ReleaseCatalog::MODULES, true) || $dependency === 'Setup'))
            ) {
                throw new RuntimeException('invalid_module_dependency');
            }
            self::range($constraint);
        }
        ksort($constraints, SORT_STRING);
        foreach (['source' => 'src', 'views' => 'views', 'migrations' => 'database/migrations', 'seeds' => 'database/seeds'] as $name => $path) {
            if (isset($data->{$name})) {
                if ($data->{$name} !== $path) {
                    throw new RuntimeException('invalid_module_entry');
                }
                ArtifactIntegrity::path($root, $path, true);
            }
        }
        if (isset($data->provider)) {
            self::entry($root, $namespace, $data->provider);
        }

        $author = null;
        if (isset($data->author)) {
            $author = self::shape($data->author, ['name'], ['url']);
            if (!self::label($author['name'], 120) || (isset($author['url']) && (!is_string($author['url'])
                || !preg_match('#\Ahttps?://#i', $author['url']) || filter_var($author['url'], FILTER_VALIDATE_URL) === false))
            ) {
                throw new RuntimeException('invalid_module_author');
            }
        }
        $assets = [];
        if (isset($data->assets)) {
            $assets = self::shape($data->assets, ['schema_version', 'manifest']);
            if ($assets['schema_version'] !== 1 || $assets['manifest'] !== 'assets/manifest.json') {
                throw new RuntimeException('invalid_optional_asset_descriptor');
            }
            ArtifactIntegrity::path($root, 'assets/manifest.json');
        }
        $tables = $data->tables ?? [];
        if (!is_array($tables) || (isset($data->migrations) !== ($tables !== [])) || (isset($data->seeds) && $tables === [])) {
            throw new RuntimeException('invalid_module_table_declaration');
        }
        $tablePrefix = 'm_' . ModuleDefinition::tableStem($id) . '_';
        foreach ($tables as $table) {
            if (!is_string($table) || strlen($table) > 64 || !str_starts_with($table, $tablePrefix)
                || !preg_match('/\A[a-z][a-z0-9_]*\z/D', substr($table, strlen($tablePrefix)))
            ) {
                throw new RuntimeException('invalid_module_table_declaration');
            }
        }
        if (count(array_unique($tables)) !== count($tables)) {
            throw new RuntimeException('invalid_module_table_declaration');
        }
        $permissionRows = $data->permissions ?? [];
        if (!is_array($permissionRows) || count($permissionRows) > 32) {
            throw new RuntimeException('invalid_module_permissions');
        }
        $permissions = [];
        foreach ($permissionRows as $row) {
            $fields = self::shape($row, ['code', 'name', 'category'], ['sort_order', 'delegation']);
            if (!self::label($fields['name'], 120) || !self::label($fields['category'], 120)) {
                throw new RuntimeException('invalid_module_permissions');
            }
            $parsed = PermissionRegistry::validateDeclaration($fields, $id, false);
            if (isset($permissions[$parsed['code']])) {
                throw new RuntimeException('duplicate_module_permission');
            }
            $permissions[$parsed['code']] = $parsed;
        }

        $routes = ModuleRoutes::read($data->server_routes ?? [], $id, $root, $namespace, $permissions);
        $localization = isset($data->localization) ? ModuleTranslations::read($root, $data->localization) : [];
        $admin = self::admin($data->admin ?? null, $root, $id, $routes, $localization['en'] ?? []);

        return new ModuleDefinition(
            name: $id,
            version: $data->version,
            path: $root,
            dependencies: array_keys($constraints),
            provider: $data->provider ?? null,
            views: $data->views ?? null,
            migrations: $data->migrations ?? null,
            seeds: $data->seeds ?? null,
            assets: $assets,
            metadata: $admin + [
                'permissions' => array_values($permissions),
                'server_routes' => $routes,
                'localization' => $localization,
            ],
            author: $author,
            digest: $digest,
            namespace: $namespace,
            source: 'src',
            constraints: $constraints,
            compatibility: $compatibility['cms'],
            schemaVersion: 2,
            moduleApi: $data->module_api,
            frameworkCompatibility: $compatibility['framework'],
            phpCompatibility: $compatibility['php'],
            tables: $tables,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $routes
     * @param array<string, string> $labels
     * @return array<string, mixed>
     */
    private static function admin(mixed $value, string $root, string $id, array $routes, array $labels): array
    {
        $screens = array_filter($routes, static fn (array $route): bool => $route['surface'] === 'admin');
        if ($value === null && $screens === []) {
            return [];
        }
        $admin = self::shape($value, ['navigation', 'settings']);
        $settings = self::shape($admin['settings'], ['page', 'read', 'write', 'title_key', 'schema']);
        foreach (['page', 'read', 'write', 'schema'] as $name) {
            if (!is_string($settings[$name])) {
                throw new RuntimeException('invalid_module_settings_route');
            }
        }
        $page = $screens[$settings['page']] ?? null;
        $read = $routes[$settings['read']] ?? null;
        $write = $routes[$settings['write']] ?? null;
        if (count($screens) !== 1 || $page === null || ($read['surface'] ?? null) !== 'api'
            || $read['method'] !== 'GET' || ($write['surface'] ?? null) !== 'api' || $write['method'] !== 'POST'
            || $page['permission'] !== $read['permission'] || $page['permission'] === $write['permission']
        ) {
            throw new RuntimeException('invalid_module_settings_route');
        }
        if (!is_array($admin['navigation']) || count($admin['navigation']) !== 1) {
            throw new RuntimeException('invalid_module_navigation');
        }
        $nav = self::shape($admin['navigation'][0], ['id', 'parent', 'label_key', 'href', 'permission'], ['order']);
        if (!is_string($nav['id']) || !ModuleRoutes::validName($nav['id'], ModuleDefinition::permissionNamespace($id))
            || $nav['parent'] !== 'settings' || $nav['href'] !== ModuleDefinition::routePrefix($id) . $page['path']
            || $nav['permission'] !== $page['permission'] || (isset($nav['order']) && !is_int($nav['order']))
        ) {
            throw new RuntimeException('invalid_module_navigation');
        }
        $titleKey = ModuleSettingsSchema::label($settings['title_key'], $labels);
        $navigationKey = ModuleSettingsSchema::label($nav['label_key'], $labels);
        unset($nav['label_key']);
        $nav['label'] = $labels[$navigationKey];

        return [
            'admin' => ['navigation' => [$nav]],
            'settings' => [
                'navigation' => $nav['id'], 'navigation_key' => $navigationKey, 'title_key' => $titleKey,
                'read' => $settings['read'], 'write' => $settings['write'],
            ],
            'settings_schema' => ModuleSettingsSchema::read($root, $settings['schema'], $labels),
        ];
    }

    public static function validId(string $id): bool
    {
        return strlen($id) <= 100 && preg_match('~\A' . self::SEGMENT . '/' . self::SEGMENT . '\z~D', $id) === 1
            && !in_array(explode('/', $id, 2)[0], ['annabel', 'core', 'system', 'ui'], true);
    }

    private static function namespace(string $id): string
    {
        return 'AnnabelExtension\\' . implode('\\', array_map(
            static fn (string $segment): string => str_replace(' ', '', ucwords(str_replace('-', ' ', $segment))),
            explode('/', $id),
        ));
    }

    public static function entry(string $root, string $namespace, mixed $class): void
    {
        if (!is_string($class) || !ModuleManifest::className($class) || !str_starts_with($class, $namespace . '\\')) {
            throw new RuntimeException('invalid_module_class');
        }
        ArtifactIntegrity::path($root, 'src/' . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php');
    }

    public static function label(mixed $value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $limit
            && preg_match('/[\x00-\x1f\x7f<>]/', $value) === 0;
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, mixed>
     */
    public static function shape(mixed $value, array $required, array $optional = []): array
    {
        if (!$value instanceof stdClass) {
            throw new RuntimeException('invalid_module_metadata');
        }
        $fields = get_object_vars($value);
        if (array_diff($required, array_keys($fields)) || array_diff(array_keys($fields), [...$required, ...$optional])
            || in_array(null, $fields, true)
        ) {
            throw new RuntimeException('invalid_module_metadata');
        }

        return $fields;
    }

    private static function range(mixed $range, bool $php = false): void
    {
        if ($range === '*' && !$php) {
            return;
        }
        if (!is_string($range)) {
            throw new RuntimeException('invalid_module_constraint');
        }
        $terms = explode(' ', $range);
        if (count($terms) > 4) {
            throw new RuntimeException('invalid_module_constraint');
        }
        $low = [0, 0, 0];
        $high = array_fill(0, 3, self::VERSION_MAX);
        foreach ($terms as $term) {
            if (!preg_match('/\A(>=|<=|>|<|=)?([0-9.]+)\z/D', $term, $match) || !ModuleManifest::validVersion($match[2])) {
                throw new RuntimeException('invalid_module_constraint');
            }
            $version = array_map('intval', explode('.', $match[2]));
            $op = $match[1] ?: '=';
            if (in_array($op, ['=', '>=', '>'], true)) {
                $low = max($low, $op === '>' ? self::adjacent($version, 1) : $version);
            }
            if (in_array($op, ['=', '<=', '<'], true)) {
                $high = min($high, $op === '<' ? self::adjacent($version, -1) : $version);
            }
        }
        if ($low > $high || ($php && $low < [8, 2, 0])) {
            throw new RuntimeException('invalid_module_constraint');
        }
    }

    /**
     * @param list<int> $version
     * @return list<int>
     */
    private static function adjacent(array $version, int $increment): array
    {
        for ($index = 2; $index >= 0; --$index) {
            $version[$index] += $increment;
            if ($version[$index] >= 0 && $version[$index] <= self::VERSION_MAX) {
                return $version;
            }
            $version[$index] = $increment > 0 ? 0 : self::VERSION_MAX;
        }

        throw new RuntimeException('invalid_module_constraint');
    }
}
