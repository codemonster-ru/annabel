<?php

namespace Codemonster\Cms\Modules\Core;

final class ModuleLoadPlan
{
    /**
     * @param array<string, ModuleDefinition> $modules
     * @param array<string, string> $issues
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $issues,
    ) {
    }

    /**
     * @param array<string, ModuleDefinition> $modules
     * @param array<string, string> $issues
     */
    public static function resolve(array $modules, array $issues = []): self
    {
        $sorted = [];
        $visiting = [];
        $visit = static function (string $id) use (&$visit, &$visiting, &$sorted, &$issues, $modules): bool {
            if (isset($sorted[$id])) {
                return true;
            }
            if (isset($visiting[$id])) {
                $issues[$id] = 'cyclic_dependency';

                return false;
            }
            if (!isset($modules[$id]) || isset($issues[$id])) {
                return false;
            }

            $module = $modules[$id];
            $visiting[$id] = true;
            $dependencies = $module->dependencies;
            if ($module->schemaVersion === 2) {
                sort($dependencies, SORT_STRING);
            }
            foreach ($dependencies as $dependency) {
                $required = $modules[$dependency] ?? null;
                if ($required === null || ($module->system && !$required->system)
                    || !ModuleManifest::supports($required->version, $module->constraints[$dependency] ?? '*')
                    || !$visit($dependency)
                ) {
                    $issues[$id] ??= 'unavailable_dependency';
                    unset($visiting[$id]);

                    return false;
                }
            }
            unset($visiting[$id]);
            $sorted[$id] = $module;

            return true;
        };

        ksort($modules, SORT_STRING);
        foreach ($modules as $id => $module) {
            if (!$visit($id) && $module->system) {
                throw new \RuntimeException('invalid_release_dependency');
            }
        }

        return new self($sorted, $issues);
    }
}
