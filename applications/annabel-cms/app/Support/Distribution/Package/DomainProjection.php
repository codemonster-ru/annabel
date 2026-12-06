<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Support\Components\ComponentManifest;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use RuntimeException;
use stdClass;

/**
 * @phpstan-import-type Inventory from PackageTree
 * @phpstan-type Projection array{treeSha256: string, extension: stdClass, owner: stdClass|null, compatibility: stdClass, requires: stdClass}
 */
final class DomainProjection
{
    /**
     * @param Inventory $inventory
     * @return Projection
     */
    public static function inspect(string $root, PackageKind $kind, ?string $subtree, array $inventory): array
    {
        return self::project($root, $kind, $subtree, $inventory);
    }

    /**
     * The extractor supplies the inventory from the locked scan of the sealed candidate.
     * @internal
     * @param Inventory $inventory
     */
    public static function checkExtracted(string $root, PackageTarget $target, array $inventory): void
    {
        $inventoryDigest = null;
        if ($target->kind !== PackageKind::Theme) {
            $paths = array_map(static fn (array $entry): string => $entry['sha256'] ?? 'dir', $inventory);
            $inventoryDigest = hash('sha256', json_encode($paths, JSON_THROW_ON_ERROR));
        }

        $target->checkProjection(self::project($root, $target->kind, $target->subtree, $inventory, $inventoryDigest));
    }

    /**
     * @param Inventory $inventory
     * @return Projection
     */
    private static function project(string $root, PackageKind $kind, ?string $subtree, array $inventory, ?string $inventoryDigest = null): array
    {
        try {
            return $kind === PackageKind::Theme
                ? self::theme($root, $inventory)
                : self::module($root, $kind, $subtree, $inventory, $inventoryDigest);
        } catch (PackageError $error) {
            throw $error;
        } catch (RuntimeException $error) {
            throw new PackageError('package_manifest_invalid', previous: $error);
        }
    }

    /**
     * @param Inventory $inventory
     * @return Projection
     */
    private static function theme(string $root, array $inventory): array
    {
        $validated = ThemeArtifact::prepare($root);
        $manifest = StrictJson::read($root . '/theme.json', 65536, 16);
        $data = $validated['compatibility'];
        if ($data['cmsThemeApi'] !== ThemeMetadata::API) {
            throw new PackageError('package_manifest_identity');
        }

        $files = ['theme.json', ...self::locales($manifest)];
        foreach ($validated['views'] as $view) {
            $files[] = $view['path'];
        }
        if (isset($manifest->settings)) {
            $files[] = self::jsonPath($manifest->settings->schema);
        }
        if ($validated['preview'] !== null) {
            $files[] = $validated['preview']['path'];
        }

        $folders = [$manifest->templates->root];
        $resources = [];
        if (isset($manifest->assets)) {
            $descriptor = self::jsonPath($manifest->assets->manifest);
            $assets = PackageAssets::read($root, $descriptor, 'theme/' . $validated['id'], $validated['version'], $validated['digest']);
            $files = [...$files, ...$assets['files']];
            $folders[] = dirname($descriptor);
            $resources = $assets['resources'];
        }

        self::layout($inventory, $files, $folders);
        $compatibility = (object) [
            'module' => null, 'theme' => (object) ['cmsVersion' => ($data['cmsVersion'] ?? null) === null ? null : (object) $data['cmsVersion'], 'uiRazor' => $data['uiRazor']],
            'component' => null,
        ];

        return [
            'treeSha256' => $validated['digest'],
            'extension' => self::extension(PackageKind::Theme, $validated['id'], $validated['version']),
            'owner' => null, 'compatibility' => $compatibility,
            'requires' => self::requirements([], $validated['requires'], $resources),
        ];
    }

    /**
     * @param Inventory $inventory
     * @return Projection
     */
    private static function module(string $root, PackageKind $kind, ?string $subtree, array $inventory, ?string $inventoryDigest): array
    {
        $digest = $inventoryDigest ?? ModuleManifest::digest($root);
        $module = ModuleManifest::read($root, digest: $digest, verifyDigest: true);
        if ($module->schemaVersion !== 2 && $kind !== PackageKind::Component) {
            throw new PackageError('package_legacy_carrier_only');
        }
        $manifest = StrictJson::read($root . '/module.json', 131072, 19);
        $files = ['module.json', ...self::locales($manifest)];
        if (isset($manifest->admin->settings)) {
            $files[] = self::jsonPath($manifest->admin->settings->schema);
        }
        $sections = self::moduleSections($module);
        $folders = array_keys($sections);
        $resources = [];
        $provided = [];
        if (isset($module->assets['manifest'])) {
            $descriptor = self::jsonPath($module->assets['manifest']);
            $assets = PackageAssets::read($root, $descriptor, 'module/' . $module->name, $module->version, $digest);
            $files = [...$files, ...$assets['files']];
            $folders[] = dirname($descriptor);
            $resources = $assets['resources'];
            $provided = $assets['provides'];
        }

        $extension = self::extension(PackageKind::Module, $module->name, $module->version);
        $owner = null;
        $capabilities = [];
        $component = null;
        if ($subtree !== null) {
            $componentRoot = ArtifactIntegrity::path($root, $subtree, directory: true);
            $raw = StrictJson::read(ArtifactIntegrity::path($componentRoot, 'component.json'), 65536, 16);
            $minimum = $raw->compatibility->cms->min ?? '0.0.0';
            if (!is_string($raw->id ?? null) || !is_string($minimum)
                || ($module->schemaVersion === 2 && !str_starts_with($raw->id, explode('/', $module->name)[0] . '/'))
            ) {
                throw new PackageError('package_component_owner');
            }
            $componentData = ComponentManifest::prepare($componentRoot, $raw->id, $minimum, $module);
            $componentFiles = ['component.json', ...self::locales($raw)];
            foreach ($componentData->templates as $view) {
                $componentFiles[] = $view['path'];
            }
            foreach (['README.md', 'LICENSE', 'LICENSE.txt'] as $doc) {
                if (isset($inventory[$subtree . '/' . $doc])) {
                    $componentFiles[] = $doc;
                }
            }

            foreach ($componentFiles as $path) {
                $files[] = $subtree . '/' . $path;
            }
            $extension = self::extension(PackageKind::Component, $componentData->id, $componentData->version, $componentData->instanceSchemaVersion);
            $owner = (object) [
                'id' => $module->name, 'version' => $module->version, 'manifestSchema' => $module->schemaVersion,
                'treeSha256' => $digest, 'subtreePath' => $subtree, 'subtreeSha256' => $componentData->digest,
            ];
            $component = (object) ['cms' => $raw->compatibility->cms ?? null, 'uiRazor' => $raw->compatibility->uiRazor];
            foreach ($componentData->requirements as $resource) {
                if (str_starts_with($resource, 'module/' . $module->name . ':') && !in_array($resource, $provided, true)) {
                    throw new PackageError('package_asset_dependency');
                }
            }
            $resources = [...$resources, ...$componentData->requirements];
            $capabilities = $raw->compatibility->capabilities ?? [];
        }

        self::layout($inventory, $files, $folders, $sections);

        $compatibility = (object) [
            'module' => (object) ['cms' => $module->compatibility, 'framework' => $module->frameworkCompatibility, 'php' => $module->phpCompatibility],
            'theme' => null, 'component' => $component,
        ];

        return [
            'treeSha256' => $digest, 'extension' => $extension, 'owner' => $owner, 'compatibility' => $compatibility,
            'requires' => self::requirements($module->constraints, $capabilities, $resources),
        ];
    }

    /**
     * @param Inventory $inventory
     * @param list<string> $files
     * @param list<string> $folders
     * @param array<string, string> $sections
     */
    private static function layout(array $inventory, array $files, array $folders, array $sections = []): void
    {
        $allowed = array_fill_keys([...$files, 'README.md', 'LICENSE', 'LICENSE.txt'], true);
        $parents = [];
        foreach ([...$files, ...$folders] as $path) {
            while (($path = dirname($path)) !== '.') {
                $parents[$path] = true;
            }
        }

        foreach ($inventory as $path => $entry) {
            $path = (string) $path;
            if ($entry['sha256'] === null) {
                if (!isset($parents[$path]) && !self::inside($path, $folders)) {
                    throw new PackageError('package_unexpected_entry');
                }
            } elseif (!isset($allowed[$path]) && !self::sectionFile($path, $entry['bytes'], $sections)) {
                throw new PackageError('package_unexpected_entry');
            }
        }
        foreach ($files as $path) {
            if (($inventory[$path]['sha256'] ?? null) === null) {
                throw new PackageError('package_manifest_file_missing');
            }
        }
    }

    /** @param list<string> $folders */
    private static function inside(string $path, array $folders): bool
    {
        foreach ($folders as $folder) {
            if ($path === $folder || str_starts_with($path, $folder . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private static function moduleSections(ModuleDefinition $module): array
    {
        $sections = [];
        if ($module->source !== null) {
            $sections[$module->source] = '/\.php\z/D';
        }
        if ($module->views !== null) {
            $sections[$module->views] = '/\.razor\.php\z/D';
        }
        if ($module->migrations !== null) {
            $stem = preg_quote(ModuleDefinition::tableStem($module->name), '/');
            $sections[$module->migrations] = '/\A[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_' . $stem . '_[a-z][a-z0-9_]*\.php\z/D';
        }
        if ($module->seeds !== null) {
            $sections[$module->seeds] = '/\A[A-Za-z0-9][A-Za-z0-9_.-]*\.php\z/D';
        }

        return $sections;
    }

    /** @param array<string, string> $sections */
    private static function sectionFile(string $file, int $bytes, array $sections): bool
    {
        foreach ($sections as $section => $pattern) {
            if (str_starts_with($file, $section . '/')) {
                $relative = substr($file, strlen($section) + 1);

                return ($bytes === 0 && basename($relative) === '.gitkeep') || preg_match($pattern, $relative) === 1;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function locales(stdClass $document): array
    {
        $catalogues = $document->localization->catalogues ?? null;

        return $catalogues instanceof stdClass ? array_values(array_map(self::jsonPath(...), get_object_vars($catalogues))) : [];
    }

    private static function jsonPath(mixed $path): string
    {
        if (!is_string($path) || !str_ends_with($path, '.json')) {
            throw new PackageError('package_manifest_file_invalid');
        }
        PackageLayout::path($path);

        return $path;
    }

    private static function extension(PackageKind $kind, string $id, string $version, ?int $schema = null): stdClass
    {
        return (object) [
            'kind' => $kind->value, 'id' => $id, 'version' => $version, 'authorApi' => 1,
            'manifestSchema' => $kind === PackageKind::Module ? 2 : 1, 'dataSchema' => $schema,
        ];
    }

    /**
     * @param array<string, string> $modules
     * @param list<string> $capabilities
     * @param list<string> $resources
     */
    private static function requirements(array $modules, array $capabilities, array $resources): stdClass
    {
        $resources = array_values(array_unique($resources));
        if (count($modules) > ReferenceProfile::MODULE_DEPENDENCIES || count($capabilities) > ReferenceProfile::CAPABILITIES
            || count($resources) > ReferenceProfile::RESOURCE_REFS
        ) {
            throw new PackageError('package_projection_limit');
        }
        sort($capabilities, SORT_STRING);
        sort($resources, SORT_STRING);

        return (object) ['modules' => (object) $modules, 'capabilities' => $capabilities, 'resources' => $resources];
    }
}
