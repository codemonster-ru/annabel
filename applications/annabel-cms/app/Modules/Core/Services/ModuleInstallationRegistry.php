<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Database\Contracts\ConnectionInterface;

class ModuleInstallationRegistry
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {
    }

    /**
     * @return array<string, true>
     */
    public function installedNames(): array
    {
        $installed = [];

        foreach ($this->records() ?? [] as $name => $record) {
            $installed[$name] = true;
        }

        return $installed;
    }

    /** @return array<string, array<string, mixed>>|null */
    public function records(): ?array
    {
        try {
            return $this->snapshot(allowPending: true);
        } catch (ModuleBootFailure) {
            return null;
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function snapshot(bool $allowPending = false): array
    {
        $columns = ['name', 'is_enabled', 'installed_version', 'artifact_digest', 'installed_at', 'updated_at',
            'pending_digest', 'pending_operation', 'previous_enabled'];
        try {
            $rows = $this->connection->table('module_installations')->select($columns)->get();
        } catch (\Throwable $error) {
            $cause = $error;
            while ($cause->getPrevious() !== null) {
                $cause = $cause->getPrevious();
            }
            $code = match ((string) $cause->getCode()) {
                '42S02' => 'module_registry_missing',
                '42S22' => 'module_registry_upgrade_required',
                default => 'module_registry_unavailable',
            };
            throw new ModuleBootFailure($code, previous: $error);
        }

        $records = $seen = [];
        foreach ($rows as $row) {
            $id = $row['name'] ?? null;
            $enabled = $row['is_enabled'] ?? null;
            $version = $row['installed_version'] ?? null;
            $digest = $row['artifact_digest'] ?? null;
            $pendingDigest = $row['pending_digest'] ?? null;
            $operation = $row['pending_operation'] ?? null;
            $previous = $row['previous_enabled'] ?? null;
            if (!is_string($id) || !ModuleManifest::validId($id) || isset($seen[strtolower($id)])
                || !in_array($enabled, [0, 1, '0', '1', false, true], true)
                || ($version !== null && (!is_string($version) || !ModuleManifest::validVersion($version)))
                || ($digest !== null && (!$this->validDigest($digest) || $version === null))
                || ($operation === null && ($pendingDigest !== null || $previous !== null))
                || ($operation !== null && (!in_array($operation, ['install', 'update'], true)
                    || !$this->validDigest($pendingDigest) || (bool) $enabled
                    || !in_array($previous, [0, 1, '0', '1', false, true], true)
                    || ($operation === 'install' && ($version !== null || $digest !== null || (bool) $previous))
                    || ($operation === 'update' && $version === null)))
            ) {
                throw new ModuleBootFailure('module_registry_corrupt');
            }
            if ($operation !== null && !$allowPending) {
                throw new ModuleBootFailure('module_schema_recovery_required');
            }
            $seen[strtolower($id)] = true;
            unset($row['name']);
            $row['is_enabled'] = (bool) $enabled;
            $records[$id] = $row;
        }

        return $records;
    }

    public function assertReleaseSchema(): void
    {
        try {
            foreach (['2026_11_29_000002_add_module_admission_state', '2026_11_29_000003_create_cms_auth_throttle_table',
                '2026_11_29_000004_expire_remember_credentials', '2026_11_29_000005_create_password_reset_delivery',
                '2026_11_29_000006_add_page_revision', '2026_11_29_000007_add_site_setting_revision',
                '2026_11_29_000008_create_account_email_state',
                '2026_12_11_000002_add_reservation_token_to_password_reset_jobs'] as $migration) {
                if (!$this->connection->table((string) config('database.migrations.table', 'migrations'))
                    ->where('migration', $migration)->exists()) {
                    throw new ModuleBootFailure('module_registry_upgrade_required');
                }
            }
        } catch (\Exception $error) {
            throw new ModuleBootFailure('module_registry_upgrade_required', previous: $error);
        }
    }

    /**
     * Read the existing history without initializing it.
     *
     * @internal
     * @return list<array{migration:string,batch:int}>
     */
    public static function readMigrationHistory(ConnectionInterface $connection): array
    {
        $rows = $connection->table((string) config('database.migrations.table', 'migrations'))
            ->select(['migration', 'batch'])
            ->orderBy('batch')
            ->orderBy('id')
            ->get();

        $history = [];
        foreach ($rows as $row) {
            $migration = $row['migration'] ?? null;
            $batch = $row['batch'] ?? null;
            if (is_string($batch) && preg_match('/\A-?\d+\z/', $batch) === 1) {
                $batch = (int) $batch;
            }
            if (!is_string($migration) || !is_int($batch)) {
                throw new \RuntimeException('module_migration_identity_conflict');
            }
            $history[] = ['migration' => $migration, 'batch' => $batch];
        }

        return $history;
    }

    /**
     * @param array<string, ModuleDefinition> $modules
     * @return array<string, string>
     */
    public function schemaIssues(array $modules): array
    {
        $optional = array_filter($modules, static fn (ModuleDefinition $module): bool => !$module->system && $module->migrations !== null);
        if ($optional === []) {
            return [];
        }

        try {
            $ran = [];
            foreach (self::readMigrationHistory($this->connection) as ['migration' => $migration]) {
                $key = strtolower($migration);
                // A repeated folded name marks an ambiguous history entry.
                $ran[$key] = array_key_exists($key, $ran) ? null : $migration;
            }
            $owners = array_column($this->connection->table('module_migration_owners')->get(), null, 'migration');
            $tableOwners = array_filter($optional, static fn (ModuleDefinition $module): bool => $module->tables !== [])
                ? (new ModuleTableClaims($this->connection))->owners() : [];
        } catch (\Exception $error) {
            throw new ModuleBootFailure('module_schema_history_unavailable', previous: $error);
        }

        $issues = [];
        foreach ($optional as $name => $module) {
            foreach ($module->tables as $table) {
                if (($tableOwners[$table] ?? null) !== $name) {
                    $issues[$name] = 'installed_table_owner_mismatch';
                    continue 2;
                }
            }
            foreach (glob($module->path . '/' . $module->migrations . '/*.php') ?: [] as $file) {
                $migration = basename($file, '.php');
                $key = strtolower($migration);
                $owner = $owners[$key] ?? null;
                if (($ran[$key] ?? null) !== $migration || ($owner['module'] ?? null) !== $name
                    || ($owner['digest'] ?? null) !== hash_file('sha256', $file)
                ) {
                    $issues[$name] = 'installed_schema_mismatch';
                    break;
                }
            }
        }

        return $issues;
    }

    private function validDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    /**
     * @return array<string, bool>|null Null means the installation registry is not available yet.
     */
    public function states(): ?array
    {
        $records = $this->records();

        if ($records === null) {
            return null;
        }

        $states = [];

        foreach ($records as $name => $record) {
            $states[$name] = $record['is_enabled'];
        }

        return $states;
    }

    public function enable(string $name): void
    {
        $this->connection->table('module_installations')
            ->where('name', $name)
            ->update(['is_enabled' => 1]);
    }

    public function disable(string $name): void
    {
        $this->connection->table('module_installations')
            ->where('name', $name)
            ->update(['is_enabled' => 0]);
    }

    public function beginTransition(string $name, string $digest, string $operation): void
    {
        $record = $this->snapshot()[$name] ?? null;
        $pending = [
            'is_enabled' => 0,
            'pending_digest' => $digest,
            'pending_operation' => $operation,
            'previous_enabled' => (int) ($record['is_enabled'] ?? false),
        ];
        if ($operation === 'install' && $record === null) {
            $this->connection->table('module_installations')->insert([
                'name' => $name, 'installed_at' => gmdate('Y-m-d H:i:s'),
            ] + $pending);

            return;
        }
        if ($operation !== 'update' || $record === null || $record['installed_version'] === null) {
            throw new ModuleBootFailure('module_schema_state_conflict');
        }
        $this->connection->table('module_installations')->where('name', $name)->update($pending);
    }

    public function finishTransition(string $name, string $version, string $digest): void
    {
        $changed = $this->connection->table('module_installations')->where('name', $name)->where('pending_digest', $digest)
            ->update([
                'installed_version' => $version,
                'artifact_digest' => $digest,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'pending_operation' => null,
                'pending_digest' => null,
                'previous_enabled' => null,
                'is_enabled' => 0,
            ]);
        if ($changed !== 1) {
            throw new ModuleBootFailure('module_schema_state_conflict');
        }
    }

    public function adoptLegacy(string $name, string $version, string $digest, bool $previouslyEnabled): void
    {
        $changed = $this->connection->table('module_installations')->where('name', $name)
            ->where('installed_version', $version)->whereNull('artifact_digest')
            ->update([
                'artifact_digest' => $digest,
                'is_enabled' => 0,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        if ($changed !== 1) {
            throw new ModuleBootFailure('legacy_adoption_state_conflict');
        }
        $this->connection->table('access_audit')->insert([
            'actor' => 'operator',
            'action' => 'module.adopt_legacy',
            'target' => 'module:' . $name,
            'changes' => json_encode(['previous_enabled' => $previouslyEnabled, 'digest' => $digest], JSON_THROW_ON_ERROR),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function uninstall(string $name): void
    {
        $this->connection->table('module_installations')
            ->where('name', $name)
            ->delete();
    }
}
