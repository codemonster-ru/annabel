<?php

namespace Codemonster\Database\Migrations;

use Closure;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as StepAction;
use Codemonster\Database\ExecutableStepPhase as StepPhase;

class Migrator
{
    protected MigrationRepository $repository;

    protected ConnectionInterface $connection;

    protected MigrationPathResolver $paths;

    /** @var (Closure(StepAction, StepPhase, ConnectionInterface, string, string): void)|null */
    private ?Closure $guard = null;

    /** @param (callable(StepAction, StepPhase, ConnectionInterface, string, string): void)|null $guard */
    public function __construct(
        MigrationRepository $repository,
        ConnectionInterface $connection,
        MigrationPathResolver $paths,
        ?callable $guard = null,
    ) {
        $this->repository = $repository;
        $this->connection = $connection;
        $this->paths = $paths;
        $this->guard = $guard === null ? null : Closure::fromCallable($guard);
    }

    /**
     * Run all pending migrations.
     *
     * @return string[] List of executed migration names
     */
    public function migrate(): array
    {
        $this->repository->ensureTableExists();

        $files = $this->getMigrationFiles();
        // Compare by migration names only to avoid treating already-ran migrations as pending
        $ran = array_column($this->repository->getRan(), 'migration');

        $pending = array_diff(array_keys($files), $ran);

        sort($pending);

        if (empty($pending)) {
            return [];
        }

        $batch = $this->repository->getLastBatchNumber() + 1;
        $executed = [];
        $action = StepAction::Migrate;

        foreach ($pending as $name) {
            $path = $files[$name];
            $identity = (string) $name;
            $this->guard?->__invoke($action, StepPhase::BeforeLoad, $this->connection, $identity, $path);
            $instance = $this->resolveMigration($path);

            $this->connection->transaction(
                function (?ConnectionInterface $connection = null) use ($action, $instance, $identity, $name, $path, $batch, &$executed) {
                    $connection ??= $this->connection;
                    $this->guard?->__invoke($action, StepPhase::BeforeExecute, $connection, $identity, $path);
                    $instance->up();
                    $this->guard?->__invoke($action, StepPhase::AfterExecute, $connection, $identity, $path);
                    $this->guard?->__invoke(
                        $action,
                        StepPhase::BeforeHistoryWrite,
                        $this->repository->getConnection(),
                        $identity,
                        $path,
                    );
                    $this->repository->log($name, $batch);

                    $executed[] = $name;
                },
            );
        }

        return $executed;
    }

    /**
     * Rollback last batch (or part of it).
     *
     * @return string[] List of rolled back migration names
     */
    public function rollback(int $steps = 1): array
    {
        $lastBatch = $this->repository->getLastBatchNumber();

        if ($lastBatch === 0) {
            return [];
        }

        $migrations = $this->repository->getMigrationsByBatch($lastBatch);

        if ($steps > 0) {
            $migrations = array_slice($migrations, 0, $steps);
        }

        $files = $this->getMigrationFiles();
        $rolled = [];
        $action = StepAction::Rollback;

        foreach ($migrations as $migration) {
            if (!isset($files[$migration])) {
                continue;
            }

            $file = $files[$migration];
            $this->guard?->__invoke($action, StepPhase::BeforeLoad, $this->connection, $migration, $file);
            $instance = $this->resolveMigration($file);

            $this->guard?->__invoke($action, StepPhase::BeforeExecute, $this->connection, $migration, $file);
            $instance->down();
            $this->guard?->__invoke($action, StepPhase::AfterExecute, $this->connection, $migration, $file);
            $this->guard?->__invoke(
                $action,
                StepPhase::BeforeHistoryWrite,
                $this->repository->getConnection(),
                $migration,
                $file,
            );
            $this->repository->delete($migration);

            $rolled[] = $migration;
        }

        return $rolled;
    }

    /**
     * Get status of all migrations.
     *
     * @return array<int, array{migration:string,batch:?int}>
     */
    public function getStatus(): array
    {
        $files = $this->getMigrationFiles();
        $names = array_keys($files);

        return $this->repository->getStatus($names);
    }

    /**
     * @return array<string,string> [migrationName => filePath]
     */
    public function getMigrationFiles(): array
    {
        $files = [];

        foreach ($this->paths->getPaths() as $path) {
            foreach (glob($path . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                $name = basename($file, '.php');
                $files[$name] = $file;
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    /**
     * Load migration instance from file.
     */
    protected function resolveMigration(string $file): Migration
    {
        $migration = require $file;

        if (!$migration instanceof Migration) {
            throw new \RuntimeException("Migration file [$file] must return instance of " . Migration::class);
        }

        return $migration;
    }
}
