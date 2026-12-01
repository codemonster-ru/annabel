<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Components\ComponentOwnerGuard;

class ModuleActivationManager
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
    ) {
    }

    public function enable(string $name): void
    {
        if (!$this->canEnable($name, $this->installations->snapshot())) {
            throw new \RuntimeException('module_activation_unavailable');
        }

        $this->installations->enable($name);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function canEnable(string $name, array $records): bool
    {
        return !$this->modules->isReleaseModule($name) && ($records[$name]['is_enabled'] ?? null) === false
            && isset($this->modules->eligible($records, $name)->modules[$name]);
    }

    public function disable(string $name): void
    {
        if (!$this->canDisable($name, $this->installations->snapshot())) {
            throw new \RuntimeException('module_deactivation_unavailable');
        }

        ComponentOwnerGuard::beforeRemoval($this->modules, $name);
        $this->installations->disable($name);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function canDisable(string $name, array $records): bool
    {
        return !$this->modules->isReleaseModule($name) && ($records[$name]['is_enabled'] ?? null) === true
            && !$this->modules->hasInstalledDependent($name, $records, enabledOnly: true);
    }
}
