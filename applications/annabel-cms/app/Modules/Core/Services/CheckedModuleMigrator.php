<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Services;

use Closure;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\Migrations\MigrationPathResolver;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Migrations\Migrator;

final class CheckedModuleMigrator extends Migrator
{
    /** @param Closure(\Codemonster\Database\ExecutableStepAction,\Codemonster\Database\ExecutableStepPhase,ConnectionInterface,string,string):void $guard */
    public function __construct(
        MigrationRepository $repository,
        ConnectionInterface $connection,
        private readonly ModuleMigrationPlan $plan,
        Closure $guard,
    ) {
        parent::__construct($repository, $connection, new MigrationPathResolver(), $guard);
    }

    /** @return array<string,string> */
    public function getMigrationFiles(): array
    {
        return array_map(
            static fn (array $file): string => $file['path'],
            $this->plan->files,
        );
    }

}
