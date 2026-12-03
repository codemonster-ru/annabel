<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Lifecycle\DeploymentTransition;

class ModuleUpdater
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ModuleSchemaTransition $schema,
    ) {
    }

    public function update(
        string $name,
        \Closure $authorize,
        ?string $digest = null,
        ?\Closure $checkpoint = null,
        ?DeploymentTransition $transition = null,
    ): void {
        $module = $this->modules->verified($name, $digest);
        $staged = $transition?->description();
        $stagedOwner = $checkpoint !== null && $this->modules->writersClosedFor() !== null
            && ($staged['module'] ?? null) === $name && ($staged['action'] ?? null) === 'update'
            && ($staged['target']['owner'] ?? null) == ['version' => $module?->version, 'digest' => $digest, 'enabled' => true];
        if ($module === null || !$this->canUpdate($module, $this->installations->snapshot(), $stagedOwner)) {
            throw new \RuntimeException('module_update_unavailable');
        }

        $this->schema->run($module, 'update', $authorize, $checkpoint);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function canUpdate(ModuleDefinition $module, array $records, bool $stagedOwnerEnabled = false): bool
    {
        $record = $records[$module->name] ?? [];
        $dependents = $this->modules->installedDependents($module->name, $records, enabledOnly: true);

        return !$module->system && $module->digest !== null
            && ($record['artifact_digest'] ?? null) !== null && ($record['pending_operation'] ?? null) === null
            && is_string($record['installed_version'] ?? null) && version_compare($module->version, $record['installed_version'], '>')
            && ($dependents === [] || ($stagedOwnerEnabled && array_diff(
                $dependents,
                array_keys($this->modules->eligible($records, stagedOwner: $module)->modules),
            ) === []))
            && isset($this->modules->schemaPlan($module, $records)->modules[$module->name]);
    }
}
