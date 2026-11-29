<?php

namespace Codemonster\Cms\Modules\Core;

final class ModuleAutoload
{
    /** @param array<string, ModuleDefinition> $modules */
    public static function register(array $modules): \Closure
    {
        $loader = static function (string $class) use ($modules): void {
            if (!ModuleManifest::className($class)) {
                return;
            }
            foreach ($modules as $module) {
                if ($module->system || $module->namespace === null || $module->source === null
                    || !str_starts_with($class, $module->namespace . '\\')
                ) {
                    continue;
                }
                $file = $module->source . '/' . str_replace('\\', '/', substr($class, strlen($module->namespace) + 1)) . '.php';
                if (is_file($module->path . '/' . $file)) {
                    require ArtifactIntegrity::path($module->path, $file);
                }

                return;
            }
        };
        spl_autoload_register($loader, prepend: true);

        return $loader;
    }
}
