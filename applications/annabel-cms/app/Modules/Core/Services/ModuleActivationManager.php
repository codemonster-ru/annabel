<?php

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Components\ComponentOwnerGuard;

use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Lifecycle\TransitionAttempt;

class ModuleActivationManager
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
    ) {
    }

    public function enable(string $name, ?TransitionAttempt $recovery = null): void
    {
        $records = $this->installations->snapshot();
        if (!$this->modules->hasExclusiveLock() || !$this->canEnable($name, $records)) {
            throw new \RuntimeException('module_activation_unavailable');
        }
        $digest = $records[$name]['artifact_digest'] ?? null;
        $module = is_string($digest) ? $this->modules->verified($name, $digest) : null;
        if ($module === null) {
            throw new \RuntimeException('module_activation_unavailable');
        }

        if ($recovery === null) {
            ParticipationContext::module(base_path(), $module, 'activate');
        } else {
            $pins = $recovery->manifest->description();
            if ($recovery->checkpoint !== 'theme_reconciled' || $pins['module'] !== $name
                || $pins['target']['owner']['digest'] !== $digest || $pins['target']['owner']['version'] !== $module->version
                || $this->modules->writersClosedFor() !== $recovery->row['operation_id']
            ) {
                throw new \RuntimeException('extension_transition_checkpoint_conflict');
            }
            ParticipationContext::checkWithdrawal(base_path(), 'module', $name, $module->version, $digest);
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
