<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleAutoload;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Lifecycle\ExecutableSchemaGuard;
use Codemonster\Cms\Support\Lifecycle\SchemaLock;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as Action;
use Codemonster\Database\ExecutableStepPhase as Phase;
use Codemonster\Database\Migrations\MigrationRepository;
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

    /**
     * @param \Closure(ModuleDefinition,ConnectionInterface,\Closure():void):void $authorize
     * @param \Closure(string,string|null):void|null $checkpoint
     */
    public function run(ModuleDefinition $target, string $operation, \Closure $authorize, ?\Closure $checkpoint = null): void
    {
        $fencedFor = $this->modules->writersClosedFor();
        if (!$this->modules->hasExclusiveLock()
            || (config('cms.module_schema_maintenance') !== true && ($checkpoint === null || $fencedFor === null))
        ) {
            throw new RuntimeException('module_maintenance_required');
        }
        $plan = $this->modules->schemaPlan($target, $this->installations->snapshot());
        if (!isset($plan->modules[$target->name]) || $target->digest === null) {
            throw new RuntimeException('module_schema_plan_unavailable');
        }
        $inventory = ArtifactIntegrity::moduleInventory($target->path, $target->schemaVersion);
        if (!hash_equals($target->digest, hash('sha256', json_encode($inventory, JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('module_schema_plan_unavailable');
        }
        $installation = config('database.installation_id');

        SchemaLock::run($this->connection, function (\Closure $assertHeld) use ($target, $operation, $authorize, $plan, $checkpoint, $inventory, $fencedFor, $installation): void {
            $assertAuthority = function (ConnectionInterface $actual) use ($assertHeld, $fencedFor, $installation): void {
                $assertHeld($actual);
                $record = $installation === null ? null : InstallationJournal::read($actual);
                if (!$this->modules->hasExclusiveLock() || $this->modules->writersClosedFor() !== $fencedFor
                    || config('database.installation_id') !== $installation
                    || ($installation !== null && (($record['installation_id'] ?? null) !== $installation || ($record['phase'] ?? null) !== 'complete'))
                ) {
                    throw new RuntimeException('module_schema_authority_changed');
                }
            };
            $assertAuthority($this->connection);
            $migrations = $this->migrationPlan($target);
            foreach ($migrations->files as $step) {
                $relative = substr($step['path'], strlen($target->path) + 1);
                if (($inventory[$relative] ?? null) !== $step['digest']) {
                    throw new RuntimeException('module_migration_bytes_changed');
                }
            }
            $tables = new ModuleTableClaims($this->connection);
            $tableClaims = $tables->preflight($target);
            $prepared = false;
            $authorize($target, $this->connection, function () use ($assertAuthority, $target, $operation, $migrations, $tables, $tableClaims, &$prepared): void {
                $assertAuthority($this->connection);
                if ($prepared || !$this->connection->getPdo()->inTransaction()) {
                    throw new RuntimeException('module_schema_preparation_transaction_required');
                }
                ParticipationContext::module(base_path(), $target);
                $this->installations->beginTransition($target->name, $target->digest, $operation);
                $tables->record($target, $tableClaims);
                $this->recordClaims($target, $migrations->claims);
                $prepared = true;
            });
            if (!$prepared || $this->connection->getPdo()->inTransaction()) {
                throw new RuntimeException('module_schema_preparation_not_committed');
            }

            $loader = ModuleAutoload::register($plan->modules);
            try {
                if ($migrations->files !== []) {
                    $assertAuthority($this->connection);
                    $guard = new ExecutableSchemaGuard(Action::Migrate, $target->path, $migrations->files, $assertAuthority);
                    $migrator = new CheckedModuleMigrator(
                        $this->repository(),
                        $this->connection,
                        $migrations,
                        static function (Action $action, Phase $phase, ConnectionInterface $actual, string $name, string $file) use ($guard, $migrations, $checkpoint, $assertAuthority): void {
                            $guard($action, $phase, $actual, $name, $file);
                            if ($phase === Phase::BeforeLoad && $checkpoint !== null) {
                                $checkpoint('migration_intent', hash('sha256', $name . ':' . $migrations->files[$name]['digest']));
                                $assertAuthority($actual);
                            }
                        },
                    );
                    $migrator->migrate();
                    $assertAuthority($this->connection);
                    $this->migrationPlan($target);
                }
                $tables->assertPhysical($target);
                if ($operation === 'install') {
                    $assertAuthority($this->connection);
                    if ($target->seeds !== null) {
                        $checkpoint?->__invoke('seed_intent', $target->digest);
                    }
                    $this->seed($target, $inventory, $assertAuthority);
                }
            } finally {
                spl_autoload_unregister($loader);
            }
            $assertAuthority($this->connection);
            $this->installations->finishTransition($target->name, $target->version, $target->digest);
            $checkpoint?->__invoke('schema_installed_disabled', $target->digest);
        });
    }

    /** @return array{migrations:array<string,string>, tables:list<string>, seeds:bool} */
    public function preview(ModuleDefinition $target): array
    {
        $plan = $this->migrationPlan($target);
        (new ModuleTableClaims($this->connection))->preflight($target);

        return ['migrations' => array_map(static fn (array $file): string => $file['digest'], $plan->files),
            'tables' => $target->tables, 'seeds' => $target->seeds !== null];
    }

    private function migrationPlan(ModuleDefinition $module, bool $adoptLegacy = false): ModuleMigrationPlan
    {
        BundledSchemaPlan::files($this->modules->migrationPaths(), 'migrations');

        return ModuleMigrationPlan::read(
            $module,
            $this->modules->migrationPaths(),
            ModuleInstallationRegistry::readMigrationHistory($this->connection),
            $this->connection->table('module_migration_owners')->get(),
            $adoptLegacy,
        );
    }

    /** @param array<string,string> $claims */
    private function recordClaims(ModuleDefinition $module, array $claims): void
    {
        foreach ($claims as $name => $digest) {
            if (!$this->connection->table('module_migration_owners')->insert([
                'migration' => $name, 'module' => $module->name, 'digest' => $digest,
            ])) {
                throw new RuntimeException('module_migration_claim_failed');
            }
        }
    }

    /**
     * @param array<string,string> $inventory
     * @param \Closure(ConnectionInterface):void $assertAuthority
     */
    private function seed(ModuleDefinition $module, array $inventory, \Closure $assertAuthority): void
    {
        $path = $module->resolve($module->seeds);
        if ($path !== null) {
            $paths = new SeedPathResolver();
            $paths->addPath($path);
            $directory = substr($path, strlen($module->path) + 1);
            $steps = [];
            foreach ($inventory as $relative => $digest) {
                if ($digest !== 'dir' && dirname($relative) === $directory && str_ends_with($relative, '.php')) {
                    $steps[basename($relative, '.php')] = ['path' => $module->path . '/' . $relative, 'digest' => $digest];
                }
            }
            $guard = new ExecutableSchemaGuard(Action::Seed, $module->path, $steps, $assertAuthority);
            (new SeederRunner($this->connection, $paths, $guard))->seed();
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

        SchemaLock::run($this->connection, function (\Closure $assertHeld) use ($module, $record): void {
            $claims = $this->migrationPlan($module, adoptLegacy: true)->claims;
            $assertHeld();
            $this->connection->transaction(function () use ($module, $record, $claims): void {
                ParticipationContext::module(base_path(), $module);
                $this->recordClaims($module, $claims);
                $this->installations->adoptLegacy($module->name, $module->version, $module->digest, $record['is_enabled']);
            });
        });
    }
}
