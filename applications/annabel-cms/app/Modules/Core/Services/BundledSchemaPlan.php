<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Database\Contracts\ConnectionInterface;

final class BundledSchemaPlan
{
    /**
     * @param list<string> $paths
     * @param 'migrations'|'seeds' $kind
     * @return array<string,string>
     */
    public static function files(array $paths, string $kind): array
    {
        return array_map(static fn (array $file): string => $file['path'], self::steps($paths, $kind));
    }

    /**
     * @param list<string> $paths
     * @param 'migrations'|'seeds' $kind
     * @return array<string,array{path:string,digest:string}>
     */
    public static function steps(array $paths, string $kind): array
    {
        $manifest = StrictJson::read(ArtifactIntegrity::path(base_path(), 'config/bundled-schema-manifest.json'), 32_768, 6, associative: true);
        $expected = $manifest[$kind] ?? null;
        if (($manifest['version'] ?? null) !== 1 || !is_array($expected)) {
            throw new ModuleBootFailure('bundled_schema_manifest_invalid');
        }
        $files = $seen = [];
        foreach ($paths as $directory) {
            foreach (glob($directory . '/*.php') ?: [] as $candidate) {
                $filename = basename($candidate);
                $name = basename($filename, '.php');
                $key = strtolower($name);
                if (isset($seen[$key])) {
                    throw new ModuleBootFailure('bundled_schema_name_collision');
                }
                $seen[$key] = true;
                $files[$name] = ArtifactIntegrity::path($directory, $filename);
            }
        }
        ksort($files, SORT_STRING);
        if (array_keys($files) !== array_keys($expected)) {
            throw new ModuleBootFailure('bundled_schema_bytes_changed');
        }

        $steps = [];
        foreach ($files as $name => $file) {
            $digest = $expected[$name];
            if (!is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1 || hash_file('sha256', $file) !== $digest) {
                throw new ModuleBootFailure('bundled_schema_bytes_changed');
            }
            $steps[$name] = ['path' => $file, 'digest' => $digest];
        }

        return $steps;
    }

    /**
     * A historical optional migration can remain in the journal. Only the
     * owned bundled names are resolved by the bundled runner.
     *
     * @param array<string,string> $files
     */
    public static function verifyHistory(ConnectionInterface $db, array $files): void
    {
        $known = [];
        foreach (array_keys($files) as $name) {
            $known[strtolower($name)] = $name;
        }
        $tables = array_column($db->select("SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('migrations', 'module_migration_owners')"), 'TABLE_NAME');
        if (in_array('migrations', $tables, true)) {
            $seen = [];
            foreach ($db->select('SELECT migration FROM migrations ORDER BY id') as $row) {
                $name = $row['migration'];
                if (!is_string($name)) {
                    throw new ModuleBootFailure('bundled_schema_history_conflict');
                }
                $key = strtolower($name);
                if (isset($seen[$key]) || (isset($known[$key]) && $known[$key] !== $name)) {
                    throw new ModuleBootFailure('bundled_schema_history_conflict');
                }
                $seen[$key] = true;
            }
        }
        if (in_array('module_migration_owners', $tables, true)) {
            foreach ($db->table('module_migration_owners')->select(['migration'])->get() as $row) {
                if (isset($known[strtolower($row['migration'])])) {
                    throw new ModuleBootFailure('bundled_schema_owner_conflict');
                }
            }
        }
    }
}
