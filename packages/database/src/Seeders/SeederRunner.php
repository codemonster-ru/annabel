<?php

namespace Codemonster\Database\Seeders;

use Closure;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as StepAction;
use Codemonster\Database\ExecutableStepPhase as StepPhase;

class SeederRunner
{
    protected ConnectionInterface $connection;

    protected SeedPathResolver $paths;

    /** @var (Closure(StepAction, StepPhase, ConnectionInterface, string, string): void)|null */
    private ?Closure $guard = null;

    /** @param (callable(StepAction, StepPhase, ConnectionInterface, string, string): void)|null $guard */
    public function __construct(
        ConnectionInterface $connection,
        SeedPathResolver $paths,
        ?callable $guard = null,
    ) {
        $this->connection = $connection;
        $this->paths = $paths;
        $this->guard = $guard === null ? null : Closure::fromCallable($guard);
    }

    /**
     * Run all seeders.
     *
     * @return string[] List of executed seeder names
     */
    public function seed(): array
    {
        $files = $this->getSeedFiles();

        if (empty($files)) {
            return [];
        }

        $executed = [];
        $action = StepAction::Seed;

        foreach ($files as $name => $file) {
            $identity = (string) $name;
            $this->guard?->__invoke($action, StepPhase::BeforeLoad, $this->connection, $identity, $file);
            $instance = $this->resolveSeeder($file);

            $this->connection->transaction(
                function (?ConnectionInterface $connection = null) use ($action, $instance, $identity, $name, $file, &$executed) {
                    $connection ??= $this->connection;
                    $this->guard?->__invoke($action, StepPhase::BeforeExecute, $connection, $identity, $file);
                    $instance->run();
                    $this->guard?->__invoke($action, StepPhase::AfterExecute, $connection, $identity, $file);
                    $executed[] = $name;
                },
            );
        }

        return $executed;
    }

    /**
     * @return array<string,string> [seederName => filePath]
     */
    public function getSeedFiles(): array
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

    /**
     * Load seeder instance from file.
     */
    protected function resolveSeeder(string $file): Seeder
    {
        $seeder = require $file;

        if (!$seeder instanceof Seeder) {
            throw new \RuntimeException("Seeder file [$file] must return instance of " . Seeder::class);
        }

        return $seeder;
    }
}
