<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use RuntimeException;

final class ModuleMigrationPlan
{
    /**
     * @param array<string,array{path:string,digest:string}> $files
     * @param array<string,string> $claims
     */
    private function __construct(public readonly array $files, public readonly array $claims)
    {
    }

    /**
     * @param list<string> $bundledPaths
     * @param list<array<string,mixed>> $history
     * @param list<array<string,mixed>> $owners
     */
    public static function read(
        ModuleDefinition $module,
        array $bundledPaths,
        array $history,
        array $owners,
        bool $adoptLegacy = false,
    ): self {
        $system = self::inventory($bundledPaths);
        $ran = self::index($history);
        $claimed = self::index($owners);
        $directory = $module->migrations === null ? null : ArtifactIntegrity::path($module->path, $module->migrations, directory: true);
        $files = self::inventory($directory === null ? [] : [$directory]);
        $claims = $ordered = [];
        foreach ($files as $key => $file) {
            $name = $file['name'];
            $owner = $claimed[$key] ?? null;
            $existing = $ran[$key]['migration'] ?? null;
            $newName = $module->schemaVersion !== 2 || preg_match(
                '/\A[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_' . ModuleDefinition::tableStem($module->name) . '_[a-z][a-z0-9_]*\z/D',
                $name,
            ) === 1;
            if (isset($system[$key])
                || ($adoptLegacy && ($owner !== null || $existing !== $name))
                || (!$adoptLegacy && $owner === null && (!$newName || $existing !== null))
                || ($owner !== null && ($owner['module'] !== $module->name || $owner['digest'] !== $file['digest'] || $existing !== $name))
            ) {
                throw new RuntimeException('module_migration_identity_conflict');
            }
            if ($owner === null) {
                $claims[$key] = $file['digest'];
            }
            $ordered[$name] = ['path' => $file['path'], 'digest' => $file['digest']];
        }
        foreach ($claimed as $name => $owner) {
            if ($owner['module'] === $module->name && !isset($files[$name])) {
                throw new RuntimeException('module_migration_history_missing');
            }
        }

        ksort($ordered, SORT_STRING);

        return new self($ordered, $claims);
    }

    /**
     * @param list<string> $paths
     * @return array<string,array{name:string,path:string,digest:string}>
     */
    private static function inventory(array $paths): array
    {
        $files = [];
        foreach ($paths as $directory) {
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                $filename = basename($file);
                $name = basename($filename, '.php');
                $key = strtolower($name);
                if (isset($files[$key]) || strlen($name) > 255) {
                    throw new RuntimeException('module_migration_identity_conflict');
                }
                $path = ArtifactIntegrity::path($directory, $filename);
                $digest = hash_file('sha256', $path);
                if ($digest === false) {
                    throw new RuntimeException('module_migration_bytes_unavailable');
                }
                $files[$key] = compact('name', 'path', 'digest');
            }
        }

        return $files;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,array<string,mixed>>
     */
    private static function index(array $rows): array
    {
        $index = [];
        foreach ($rows as $record) {
            $key = strtolower($record['migration']);
            if (isset($index[$key])) {
                throw new RuntimeException('module_migration_identity_conflict');
            }
            $index[$key] = $record;
        }

        return $index;
    }
}
