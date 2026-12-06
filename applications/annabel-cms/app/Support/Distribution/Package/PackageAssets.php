<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Assets\AssetEntry;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\StrictJson;
use stdClass;

/** Data-only projection of an ANN-003 author asset manifest in its Public scope. */
final class PackageAssets
{
    private const SHARED = ['ui/codemonster:tokens', 'ui/codemonster:styles', 'ui/codemonster:fonts', 'ui/codemonster:utilities'];

    /**
     * @return array{files: list<string>, resources: list<string>, provides: list<string>}
     */
    public static function read(string $root, string $descriptor, string $owner, string $version, string $digest): array
    {
        $manifest = StrictJson::read(ArtifactIntegrity::path($root, $descriptor), 131072, 16);
        if (array_diff(array_keys(get_object_vars($manifest)), ['schema_version', 'files', 'entries'])
            || ($manifest->schema_version ?? null) !== 1 || !($manifest->files ?? null) instanceof stdClass
            || !is_array($manifest->entries ?? null) || count($manifest->entries) > 128
        ) {
            throw new PackageError('package_asset_descriptor');
        }
        $records = get_object_vars($manifest->files);
        if ($records === [] || count($records) > 512 || dirname($descriptor) === '.') {
            throw new PackageError('package_asset_descriptor');
        }

        $paths = [$descriptor];
        $directory = dirname($descriptor);
        $files = [];
        foreach ($records as $path => $record) {
            if (!is_string($path) || !$record instanceof stdClass || count(get_object_vars($record)) !== 2
                || !is_string($record->mime ?? null) || !AssetRules::validDigest($record->sha256 ?? null)
            ) {
                throw new PackageError('package_asset_descriptor');
            }

            PackageLayout::path($directory . '/' . $path);
            $actual = AssetRules::inspect($root . '/' . $directory, $path);
            if ($actual['sha256'] !== $record->sha256 || $actual['mime'] !== $record->mime) {
                throw new PackageError('package_asset_digest');
            }

            $paths[] = $directory . '/' . $path;
            $files[$path] = $actual;
        }

        $entries = [];
        $external = [];
        $theme = str_starts_with($owner, 'theme/');
        foreach ($manifest->entries as $raw) {
            if (!$raw instanceof stdClass || array_diff(array_keys(get_object_vars($raw)), ['name', 'file', 'kind', 'requires', 'versions', 'media'])
                || !is_string($raw->name ?? null) || !is_string($raw->file ?? null) || !isset($files[$raw->file])
                || (property_exists($raw, 'versions') && !$raw->versions instanceof stdClass)
            ) {
                throw new PackageError('package_asset_descriptor');
            }
            $id = $owner . ':' . $raw->name;
            if (isset($entries[$id])) {
                throw new PackageError('package_asset_descriptor');
            }
            $record = $files[$raw->file] + [
                'id' => $id, 'owner' => $owner, 'version' => $version, 'artifact' => $digest, 'scope' => AssetScope::Public->value,
                'path' => $directory . '/' . $raw->file, 'kind' => $raw->kind ?? null,
                'requires' => $raw->requires ?? null, 'versions' => isset($raw->versions) ? get_object_vars($raw->versions) : [],
                'media' => $raw->media ?? null, 'cohort' => $theme ? AssetRules::UI_COHORT : null,
            ];
            $entry = AssetEntry::read($record, AssetScope::Public);
            foreach ($entry->requires as $dependency) {
                if (str_starts_with($dependency, $owner . ':')) {
                    continue;
                }
                if (!in_array($dependency, self::SHARED, true)) {
                    throw new PackageError('package_asset_dependency');
                }
                $external[$dependency] = true;
            }
            $entries[$id] = $entry;
        }

        $checked = [];
        foreach (array_keys($entries) as $id) {
            self::checkGraph($id, $entries, $external, [], $checked);
        }
        $resources = array_keys($external);
        sort($resources, SORT_STRING);

        return ['files' => $paths, 'resources' => $resources, 'provides' => array_keys($entries)];
    }

    /**
     * @param array<string, AssetEntry> $entries
     * @param array<string, true> $external
     * @param array<string, true> $visiting
     * @param array<string, true> $checked
     */
    private static function checkGraph(string $id, array $entries, array $external, array $visiting, array &$checked): void
    {
        if (isset($checked[$id])) {
            return;
        }
        if (isset($visiting[$id])) {
            throw new PackageError('package_asset_dependency');
        }
        $visiting[$id] = true;
        $entry = $entries[$id];
        foreach ($entry->requires as $dependency) {
            if (isset($external[$dependency])) {
                continue;
            }
            $child = $entries[$dependency] ?? null;
            if ($child === null || (!$entry->isScript() && $child->isScript())
                || (isset($entry->versions[$dependency]) && $entry->versions[$dependency] !== $child->version)
            ) {
                throw new PackageError('package_asset_dependency');
            }
            self::checkGraph($dependency, $entries, $external, $visiting, $checked);
        }

        $checked[$id] = true;
    }
}
