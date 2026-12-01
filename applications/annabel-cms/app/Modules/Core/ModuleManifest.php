<?php

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Modules\Auth\Services\PermissionRegistry;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;
use Composer\InstalledVersions;
use RuntimeException;
use stdClass;

final class ModuleManifest
{
    public const MODULE_API = 1;

    private const VERSION = '(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})';
    private const SEGMENT = '[A-Za-z][A-Za-z0-9_]*(?:-[A-Za-z0-9_]+)*';

    public static function validId(string $id): bool
    {
        return strlen($id) <= 100 && preg_match('#\A' . self::SEGMENT . '(?:/' . self::SEGMENT . ')?\z#D', $id) === 1;
    }

    public static function validVersion(string $version): bool
    {
        return preg_match('/\A' . self::VERSION . '\z/D', $version) === 1;
    }

    public static function supports(string $version, string $constraint): bool
    {
        if ($constraint === '*') {
            return true;
        }
        foreach (explode(' ', $constraint) as $part) {
            if (!preg_match('/\A(>=|<=|>|<|=)?(' . self::VERSION . ')\z/D', $part, $match)
                || !version_compare($version, $match[2], $match[1] ?: '=')
            ) {
                return false;
            }
        }

        return true;
    }

    public static function read(
        string $root,
        bool $system = false,
        ?string $digest = null,
        bool $verifyDigest = false,
    ): ModuleDefinition {
        $manifest = self::object($root);
        $schema = $manifest->schema_version ?? null;
        if ($schema !== 1 && ($schema !== 2 || $system)) {
            throw new RuntimeException('invalid_module_metadata');
        }
        if ($verifyDigest && ($digest === null || !hash_equals($digest, ArtifactIntegrity::moduleDigest($root, $schema)))) {
            throw new RuntimeException('artifact_digest_mismatch');
        }
        if ($schema === 2) {
            if (!$verifyDigest) {
                ArtifactIntegrity::inventory($root, 512, 12, 16 * 1024 * 1024, moduleProfile: true, hashFiles: false);
            }

            return ModuleManifestV2::read($root, $manifest, $digest);
        }

        return self::readLegacy($root, self::legacyArray($manifest), $system, $digest);
    }

    public static function digest(string $root): string
    {
        $schema = self::object($root)->schema_version ?? null;
        if ($schema !== 1 && $schema !== 2) {
            throw new RuntimeException('invalid_module_metadata');
        }

        return ArtifactIntegrity::moduleDigest($root, $schema);
    }

    public static function compatibilityIssue(
        ModuleDefinition $module,
        string $cms,
        ?string $framework = null,
        ?string $php = null,
        int $moduleApi = self::MODULE_API,
    ): ?string {
        if ($module->schemaVersion === 1) {
            return self::supports($cms, $module->compatibility) ? null : 'incompatible_cms';
        }
        if ($module->moduleApi !== $moduleApi) {
            return 'incompatible_module_api';
        }
        if (!self::validVersion($cms) || !self::supports($cms, $module->compatibility)) {
            return 'incompatible_cms';
        }
        $framework ??= InstalledVersions::isInstalled('codemonster-ru/annabel')
            ? InstalledVersions::getPrettyVersion('codemonster-ru/annabel') : null;
        $framework = ltrim($framework ?? '', 'v');
        if (!self::validVersion($framework) || !self::supports($framework, $module->frameworkCompatibility ?? '')) {
            return 'incompatible_framework';
        }
        $php ??= PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

        return self::validVersion($php) && self::supports($php, $module->phpCompatibility ?? '') ? null : 'incompatible_php';
    }

    private static function object(string $root): stdClass
    {
        return StrictJson::read(ArtifactIntegrity::path($root, 'module.json'), 131072, 19);
    }

    /**
     * @param array<mixed>|stdClass $value
     * @return array<mixed>
     */
    private static function legacyArray(array|stdClass $value): array
    {
        return array_map(
            static fn (mixed $item): mixed => is_array($item) || $item instanceof stdClass ? self::legacyArray($item) : $item,
            (array) $value,
        );
    }

    /** @param array<mixed> $data */
    private static function readLegacy(string $root, array $data, bool $system, ?string $digest): ModuleDefinition
    {
        $required = ['schema_version', 'type', 'id', 'version', 'requires'];
        $allowed = [...$required, 'compatibility', 'provider', 'routes', 'views', 'migrations', 'seeds', 'assets',
            'author', 'permissions', 'admin', 'namespace', 'source', 'server_routes'];
        if (array_diff($required, array_keys($data)) || array_diff(array_keys($data), $allowed)
            || $data['schema_version'] !== 1 || $data['type'] !== 'cms-module'
            || !is_string($data['id']) || !self::validId($data['id'])
            || !is_string($data['version']) || !self::validVersion($data['version'])
            || !is_array($data['requires'])
            || (!$system && str_contains($data['id'], '/') && $data['id'] !== strtolower($data['id']))
        ) {
            throw new RuntimeException('invalid_module_metadata');
        }
        foreach ($data['requires'] as $name => $constraint) {
            if (!is_string($name) || !self::validId($name)) {
                throw new RuntimeException('invalid_module_dependency');
            }
            self::constraint($constraint);
        }
        self::constraint($data['compatibility'] ?? ($system ? '*' : null));

        foreach (['views', 'migrations', 'seeds', 'routes', 'source'] as $field) {
            if (array_key_exists($field, $data)) {
                if (!is_string($data[$field])) {
                    throw new RuntimeException('invalid_module_entry');
                }
                ArtifactIntegrity::path($root, $data[$field], $field !== 'routes');
            }
        }
        foreach (['assets', 'author', 'permissions', 'admin', 'server_routes'] as $field) {
            if (array_key_exists($field, $data) && !is_array($data[$field])) {
                throw new RuntimeException('invalid_module_metadata');
            }
        }
        $author = $data['author'] ?? null;
        if ($author !== null && (array_diff(array_keys($author), ['name', 'url']) || !is_string($author['name'] ?? null)
            || (isset($author['url']) && (!is_string($author['url'])
                || !preg_match('#\Ahttps?://#i', $author['url']) || filter_var($author['url'], FILTER_VALIDATE_URL) === false)))) {
            throw new RuntimeException('invalid_module_author');
        }
        $name = $data['id'];
        $namespace = $data['namespace'] ?? null;
        if ($system) {
            if ((isset($data['source']) || isset($data['namespace'])) || isset($data['server_routes'])) {
                throw new RuntimeException('invalid_release_module_metadata');
            }
            $namespace = 'Codemonster\\Cms\\Modules\\' . $name;
        } elseif (!is_string($namespace) || !self::className($namespace) || !str_contains($namespace, '\\')
            || !str_starts_with($namespace, 'AnnabelExtension\\')
            || !isset($data['source']) || isset($data['routes'])
        ) {
            throw new RuntimeException('unsupported_optional_module_entry');
        }
        $assets = $data['assets'] ?? [];
        if (!$system && $assets !== []) {
            $descriptor = $assets['manifest'] ?? null;
            if (array_diff(array_keys($assets), ['schema_version', 'manifest'])
                || ($assets['schema_version'] ?? null) !== 1 || !is_string($descriptor)
                || !preg_match('~\Aassets/[a-zA-Z0-9][A-Za-z0-9_.-]*\.json\z~D', $descriptor)
                || !AssetRules::validId('module/' . strtolower($name) . ':asset')) {
                throw new RuntimeException('invalid_optional_asset_descriptor');
            }
            ArtifactIntegrity::path($root, $descriptor);
        }
        $provider = $data['provider'] ?? null;
        if ($provider !== null) {
            self::entry($root, $namespace, $data['source'] ?? '', $provider);
        }
        $permissions = $data['permissions'] ?? [];
        if (!array_is_list($permissions)) {
            throw new RuntimeException('invalid_module_permissions');
        }
        $codes = [];
        foreach ($permissions as $permission) {
            $parsed = PermissionRegistry::validateDeclaration($permission, $name, $system);
            if (isset($codes[$parsed['code']])) {
                throw new RuntimeException('duplicate_module_permission');
            }
            $codes[$parsed['code']] = true;
        }
        if (!$system) {
            self::serverRoutes($data['server_routes'] ?? [], $root, $namespace, $data['source'], $codes, $name);
            self::navigation($data['admin'] ?? [], $name, $codes, $data['server_routes'] ?? []);
        }

        return new ModuleDefinition(
            name: $name,
            version: $data['version'],
            path: $root,
            dependencies: array_keys($data['requires']),
            provider: $provider,
            routes: $data['routes'] ?? null,
            views: $data['views'] ?? null,
            migrations: $data['migrations'] ?? null,
            seeds: $data['seeds'] ?? null,
            assets: $assets,
            metadata: array_intersect_key($data, array_flip(['permissions', 'admin', 'server_routes'])),
            author: $author,
            system: $system,
            digest: $digest,
            namespace: $namespace,
            source: $data['source'] ?? null,
            constraints: $data['requires'],
            compatibility: $data['compatibility'] ?? '*',
        );
    }

    /** @return array<string, mixed> */
    public static function json(string $path): array
    {
        return StrictJson::read($path, 131072, 19, associative: true);
    }

    public static function className(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/D', $name) === 1;
    }

    private static function constraint(mixed $constraint): void
    {
        $part = '(?:>=|<=|>|<|=)?' . self::VERSION;
        if (!is_string($constraint) || ($constraint !== '*' && !preg_match('/\A' . $part . '(?: ' . $part . '){0,3}\z/D', $constraint))) {
            throw new RuntimeException('invalid_module_constraint');
        }
    }

    private static function entry(string $root, string $namespace, string $source, mixed $class): void
    {
        if (!is_string($class) || !self::className($class) || !str_starts_with($class, $namespace . '\\')) {
            throw new RuntimeException('invalid_module_class');
        }
        ArtifactIntegrity::path($root, ($source === '' ? '' : $source . '/')
            . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php');
    }

    /**
     * @param array<mixed> $routes
     * @param array<string, true> $codes
     */
    private static function serverRoutes(array $routes, string $root, string $namespace, string $source, array $codes, string $id): void
    {
        if (!array_is_list($routes)) {
            throw new RuntimeException('invalid_module_routes');
        }
        $names = $paths = [];
        foreach ($routes as $route) {
            if (!is_array($route) || array_diff(array_keys($route), ['method', 'path', 'name', 'class', 'action', 'permission'])
                || !in_array($route['method'] ?? null, ['GET', 'POST'], true)
                || !is_string($route['path'] ?? null) || !preg_match('#\A(?:/[a-z0-9][a-z0-9_-]*)*\z#D', $route['path'])
                || !is_string($route['name'] ?? null) || !preg_match('/\A[a-z][a-z0-9_.-]*\z/D', $route['name'])
                || !str_starts_with($route['name'], ModuleDefinition::permissionNamespace($id) . '.')
                || !is_string($route['action'] ?? null) || !preg_match('/\A[a-z][A-Za-z0-9_]*\z/D', $route['action'])
                || (isset($route['permission']) && (!is_string($route['permission']) || !isset($codes[$route['permission']])))
                || ($route['method'] !== 'GET' && !isset($route['permission']))
                || isset($names[$route['name']]) || isset($paths[$route['method'] . $route['path']])
            ) {
                throw new RuntimeException('invalid_or_duplicate_module_route');
            }
            self::entry($root, $namespace, $source, $route['class'] ?? null);
            $names[$route['name']] = $paths[$route['method'] . $route['path']] = true;
        }
    }

    /**
     * @param array<string, mixed> $admin
     * @param array<string, true> $codes
     * @param array<mixed> $routes
     */
    private static function navigation(array $admin, string $name, array $codes, array $routes): void
    {
        $navigation = $admin['navigation'] ?? [];
        if (array_diff(array_keys($admin), ['navigation']) || !is_array($navigation) || !array_is_list($navigation)) {
            throw new RuntimeException('invalid_module_navigation');
        }
        $links = [];
        foreach ($routes as $route) {
            if ($route['method'] === 'GET' && isset($route['permission'])) {
                $links[ModuleDefinition::routePrefix($name) . $route['path']] = $route['permission'];
            }
        }
        $ids = $hrefs = [];
        foreach ($navigation as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['id', 'parent', 'label', 'href', 'permission', 'order'])
                || !is_string($item['id'] ?? null) || !preg_match('/\A[a-z][a-z0-9_.-]*\z/D', $item['id'])
                || !str_starts_with($item['id'], ModuleDefinition::permissionNamespace($name) . '.')
                || !is_string($item['label'] ?? null) || trim($item['label']) === ''
                || !is_string($item['href'] ?? null) || !isset($links[$item['href']])
                || !is_string($item['permission'] ?? null) || !isset($codes[$item['permission']])
                || $links[$item['href']] !== $item['permission'] || ($item['parent'] ?? 'settings') !== 'settings'
                || (isset($item['order']) && !is_int($item['order']))
                || isset($ids[$item['id']]) || isset($hrefs[$item['href']])
            ) {
                throw new RuntimeException('invalid_or_duplicate_module_navigation');
            }
            $ids[$item['id']] = $hrefs[$item['href']] = true;
        }
    }
}
