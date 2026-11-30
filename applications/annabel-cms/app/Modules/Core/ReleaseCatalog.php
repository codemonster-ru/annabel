<?php

namespace Codemonster\Cms\Modules\Core;

final class ReleaseCatalog
{
    public const MODULES = [
        'Admin', 'AdminModules', 'AdminPages', 'AdminSettings', 'AdminUsers',
        'Auth', 'Core', 'Pages', 'Settings', 'Setup',
    ];

    /** @return array<string, ModuleDefinition> */
    public static function definitions(string $base): array
    {
        $root = ArtifactIntegrity::path($base, 'app/Modules', true);
        $modules = [];
        foreach (self::MODULES as $id) {
            $module = ModuleManifest::read(ArtifactIntegrity::path($root, $id, true), system: true);
            if ($module->name !== $id) {
                throw new \RuntimeException('invalid_release_module_identity');
            }
            $modules[$id] = $module;
        }

        return $modules;
    }
}
