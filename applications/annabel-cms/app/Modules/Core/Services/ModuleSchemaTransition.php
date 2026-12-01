<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleAutoload;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\Migrations\MigrationPathResolver;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Migrations\Migrator;
use Codemonster\Database\Seeders\SeederRunner;
use Codemonster\Database\Seeders\SeedPathResolver;
use RuntimeException;

final class ModuleSchemaTransition
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ConnectionInterface $connection,
    ) {
    }

    public function run(ModuleDefinition $target, string $operation, \Closure $authorize): void
    {
        if (config('cms.module_schema_maintenance') !== true || !$this->modules->hasExclusiveLock()) {
            throw new RuntimeException('module_maintenance_required');
        }
        $plan = $this->modules->schemaPlan($target, $this->installations->snapshot());
        if (!isset($plan->modules[$target->name]) || $target->digest === null
            || !hash_equals($target->digest, ArtifactIntegrity::moduleDigest($target->path, $target->schemaVersion))
        ) {
            throw new RuntimeException('module_schema_plan_unavailable');
        }

        $database = $this->connection->selectOne('SELECT DATABASE() AS name')['name'] ?? null;
        if (!is_string($database) || $database === '') {
            throw new RuntimeException('module_schema_database_required');
        }
        $lock = 'annabel.setup.' . substr(hash('sha256', strtolower($database)), 0, 50);
        if ((int) ($this->connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('module_schema_busy');
        }
        try {
            $claims = $this->migrationClaims($target);
            $tables = new ModuleTableClaims($this->connection);
            $tableClaims = $tables->preflight($target);
            $authorize();
            $this->connection->transaction(function () use ($target, $operation, $claims, $tables, $tableClaims): void {
                $this->installations->beginTransition($target->name, $target->digest, $operation);
                $tables->record($target, $tableClaims);
                foreach ($claims as $name => $digest) {
                    $this->connection->table('module_migration_owners')->insert([
                        'migration' => $name, 'module' => $target->name, 'digest' => $digest,
                    ]);
                }
            });
            $loader = ModuleAutoload::register($plan->modules);
            try {
                $this->migrate($target);
                $tables->assertPhysical($target);
                if ($operation === 'install') {
                    $this->seed($target);
                }
            } finally {
                spl_autoload_unregister($loader);
            }
            $this->installations->finishTransition($target->name, $target->version, $target->digest);
        } finally {
            $this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    /** @return array<string, string> Previously unclaimed basenames. */
    private function migrationClaims(ModuleDefinition $module): array
    {
        $path = $module->resolve($module->migrations);
        $system = [];
        foreach ($this->modules->migrationPaths() as $directory) {
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                $system[strtolower(basename($file, '.php'))] = true;
            }
        }
        $owners = array_column($this->connection->table('module_migration_owners')->get(), null, 'migration');
        $ran = array_count_values(array_column($this->repository()->getRan(), 'migration'));
        $taken = array_change_key_case($ran, CASE_LOWER);
        $owners = array_change_key_case($owners, CASE_LOWER);
        $claims = $seen = [];
        foreach ($path !== null ? (glob($path . '/*.php') ?: []) : [] as $file) {
            $name = basename($file, '.php');
            $key = strtolower($name);
            $hash = hash_file('sha256', $file);
            $owner = $owners[$key] ?? null;
            $validNewName = $module->schemaVersion !== 2 || $owner !== null || preg_match(
                '/\A[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_' . ModuleDefinition::tableStem($module->name) . '_[a-z][a-z0-9_]*\z/D',
                $name,
            ) === 1;
            if (!$validNewName || $hash === false || strlen($name) > 255 || isset($system[$key]) || isset($seen[$key])
                || ($owner === null && isset($taken[$key]))
                || ($owner !== null && ($owner['module'] !== $module->name || $owner['digest'] !== $hash || ($ran[$name] ?? 0) !== 1))
            ) {
                throw new RuntimeException('module_migration_identity_conflict');
            }
            $seen[$key] = true;
            if ($owner === null) {
                $claims[$key] = $hash;
            }
        }
        foreach ($owners as $name => $owner) {
            if ($owner['module'] === $module->name && !isset($seen[$name])) {
                throw new RuntimeException('module_migration_history_missing');
            }
        }

        return $claims;
    }

    private function migrate(ModuleDefinition $module): void
    {
        $path = $module->resolve($module->migrations);
        if ($path !== null) {
            $paths = new MigrationPathResolver();
            $paths->addPath($path);
            (new Migrator($this->repository(), $this->connection, $paths))->migrate();
        }
    }

    private function seed(ModuleDefinition $module): void
    {
        $path = $module->resolve($module->seeds);
        if ($path !== null) {
            $paths = new SeedPathResolver();
            $paths->addPath($path);
            (new SeederRunner($this->connection, $paths))->seed();
        }
    }

    private function repository(): MigrationRepository
    {
        return new MigrationRepository($this->connection, (string) config('database.migrations.table', 'migrations'));
    }

    /** @param array<string, mixed> $record */
    public function adoptLegacy(ModuleDefinition $module, array $record): void
    {
        if (config('cms.module_schema_maintenance') !== true || !$this->modules->hasExclusiveLock()
            || !isset($this->modules->schemaPlan($module, $this->installations->snapshot())->modules[$module->name])
            || $record['artifact_digest'] !== null || $record['installed_version'] !== $module->version
            || $module->schemaVersion !== 1
            || $module->digest === null || !hash_equals($module->digest, ArtifactIntegrity::moduleDigest($module->path, $module->schemaVersion))
        ) {
            throw new RuntimeException('legacy_adoption_preflight_failed');
        }

        $ran = array_count_values(array_column($this->repository()->getRan(), 'migration'));
        $owners = array_change_key_case(
            array_column($this->connection->table('module_migration_owners')->get(), null, 'migration'),
            CASE_LOWER,
        );
        $system = [];
        foreach ($this->modules->migrationPaths() as $directory) {
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                $system[strtolower(basename($file, '.php'))] = true;
            }
        }
        $path = $module->resolve($module->migrations);
        $claims = [];
        foreach ($path !== null ? (glob($path . '/*.php') ?: []) : [] as $file) {
            $name = basename($file, '.php');
            $key = strtolower($name);
            $hash = hash_file('sha256', $file);
            if ($hash === false || strlen($name) > 255 || ($ran[$name] ?? 0) !== 1
                || isset($owners[$key]) || isset($claims[$key]) || isset($system[$key])
            ) {
                throw new RuntimeException('legacy_migration_history_uncertain');
            }
            $claims[$key] = $hash;
        }
        $this->connection->transaction(function () use ($module, $record, $claims): void {
            foreach ($claims as $name => $digest) {
                $this->connection->table('module_migration_owners')->insert([
                    'migration' => $name, 'module' => $module->name, 'digest' => $digest,
                ]);
            }
            $this->installations->adoptLegacy($module->name, $module->version, $module->digest, $record['is_enabled']);
        });
    }
}
