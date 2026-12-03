<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Lifecycle\ExecutableSchemaGuard;
use Codemonster\Cms\Support\Lifecycle\SchemaLock;
use Codemonster\Database\Console\Commands\MigrateCommand;
use Codemonster\Database\Console\Commands\RollbackCommand;
use Codemonster\Database\Console\Commands\SeedCommand;
use Codemonster\Database\Console\Commands\StatusCommand;
use Codemonster\Database\Console\DatabaseConsoleKernel;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as Action;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Migrations\Migrator;
use Codemonster\Database\Seeders\SeederRunner;

final class NativeSchemaCommands
{
    public static function register(Application $app, ?Action $action, ?ModuleOperationLock $fence): void
    {
        $kernel = $app->make(DatabaseConsoleKernel::class);
        $repository = $app->make(MigrationRepository::class);
        $db = $app->make(ConnectionInterface::class);
        $paths = $kernel->getPathResolver();
        $registry = $kernel->getRegistry();
        if ($fence === null || !$fence->exclusive) {
            throw new ModuleBootFailure('bundled_schema_writer_unavailable');
        }
        $migrationSteps = BundledSchemaPlan::steps($paths->getPaths(), 'migrations');
        $seedPaths = $kernel->getSeedPathResolver();
        $seedSteps = BundledSchemaPlan::steps($seedPaths->getPaths(), 'seeds');
        [$assertHeld, $release] = SchemaLock::guard($db);
        register_shutdown_function($release);

        $state = $app->make(InstallationState::class);
        $initial = $state->data();
        $authorize = static function (ConnectionInterface $actual) use ($assertHeld, $fence, $state, $initial): void {
            $fence->requireWritersOpen();
            $assertHeld($actual);
            if ($initial === null || ($initial['phase'] ?? null) !== 'installed' || $state->data() !== $initial) {
                throw new ModuleBootFailure('bundled_schema_installation_changed');
            }
            $valid = ($initial['legacy'] ?? false) === true
                ? (config('database.installation_id') === null
                    && ($actual->selectOne('SELECT DATABASE() AS name')['name'] ?? null) === config('database.connections.mysql.database')
                    && $actual->selectOne("SELECT TABLE_NAME FROM information_schema.TABLES
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'annabel_installation'") === null)
                : InstallationJournal::matchesRuntime($initial, $actual);
            if (!$valid) {
                throw new ModuleBootFailure('bundled_schema_installation_changed');
            }
        };

        $authorize($db);
        $history = $repository->getConnection();
        $authorize($history);
        BundledSchemaPlan::verifyHistory($history, array_map(static fn (array $file): string => $file['path'], $migrationSteps));
        $authorize($history);
        if ($action !== Action::Seed) {
            $repository->ensureTableExists();
            $authorize($history);
        }

        if ($action === null) {
            $registry->register(new StatusCommand(new Migrator($repository, $db, $paths)));

            return;
        }

        $guard = new ExecutableSchemaGuard($action, base_path(), $action === Action::Seed ? $seedSteps : $migrationSteps, $authorize);
        $migrator = new Migrator($repository, $db, $paths, $guard);
        $registry->register(new MigrateCommand($migrator));
        $registry->register(new RollbackCommand($migrator));
        $registry->register(new StatusCommand($migrator));
        $registry->register(new SeedCommand(new SeederRunner($db, $seedPaths, $guard)));
    }
}
