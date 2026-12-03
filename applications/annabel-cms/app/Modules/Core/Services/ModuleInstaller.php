<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Components\ComponentOwnerGuard;

class ModuleInstaller
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ModuleSchemaTransition $schema,
    ) {
    }

    public function install(string $name, \Closure $authorize, ?string $digest = null, ?\Closure $checkpoint = null): void
    {
        $module = $this->modules->verified($name, $digest);
        if ($module === null || !$this->canInstall($module, $this->installations->snapshot())) {
            throw new \RuntimeException('module_install_unavailable');
        }

        $this->schema->run($module, 'install', $authorize, $checkpoint);
    }

    public function uninstall(string $name): void
    {
        $records = $this->installations->snapshot();
        if (!$this->canUninstall($name, $records)) {
            throw new \RuntimeException('module_uninstall_unavailable');
        }

        ComponentOwnerGuard::beforeRemoval($this->modules, $name);
        $this->installations->uninstall($name);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function canInstall(ModuleDefinition $module, array $records): bool
    {
        return !$module->system && $module->digest !== null && !isset($records[$module->name])
            && isset($this->modules->schemaPlan($module, $records)->modules[$module->name]);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function canUninstall(string $name, array $records): bool
    {
        if ($this->modules->isReleaseModule($name) || ($records[$name]['is_enabled'] ?? null) !== false
            || ($records[$name]['pending_operation'] ?? null) !== null
        ) {
            return false;
        }

        return !$this->modules->hasInstalledDependent($name, $records);
    }
}
