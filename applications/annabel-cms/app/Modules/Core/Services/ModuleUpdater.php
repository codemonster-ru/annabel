<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;

class ModuleUpdater
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ModuleSchemaTransition $schema,
    ) {
    }

    public function update(string $name, \Closure $authorize): void
    {
        $module = $this->modules->verified($name);
        if ($module === null || !$this->canUpdate($module, $this->installations->snapshot())) {
            throw new \RuntimeException('module_update_unavailable');
        }

        $this->schema->run($module, 'update', $authorize);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function canUpdate(ModuleDefinition $module, array $records): bool
    {
        $record = $records[$module->name] ?? [];

        return !$module->system && $module->digest !== null
            && ($record['artifact_digest'] ?? null) !== null && ($record['pending_operation'] ?? null) === null
            && is_string($record['installed_version'] ?? null) && version_compare($module->version, $record['installed_version'], '>')
            && !$this->modules->hasInstalledDependent($module->name, $records, enabledOnly: true)
            && isset($this->modules->schemaPlan($module, $records)->modules[$module->name]);
    }
}
