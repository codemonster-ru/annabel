<?php

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Annabel\Application;
use Codemonster\Annabel\Contracts\ServiceProviderInterface;
use Codemonster\Cms\Modules\Admin\Middleware\RequirePermission;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Installation\Middleware\RequireInstalled;

class ModuleManager
{
    /** @var array<string, ModuleDefinition> */
    private array $modules = [];

    /** @var array<string, ModuleDefinition> */
    private array $availableModules = [];

    /** @var array<string, ServiceProviderInterface> */
    private array $providers = [];

    private bool $started = false;

    /** @var array<string, ModuleDefinition> */
    private array $system = [];
    /** @var array<string, ModuleDefinition> */
    private array $verified = [];
    /** @var array<string, string> */
    private array $issues = [];
    private ?ModuleLoadPlan $plan = null;
    private ?\Closure $autoload = null;
    private int $planningNanoseconds = 0;

    public function __construct(
        private Application $app,
        private readonly ?ModuleOperationLock $operationLock = null,
    ) {
    }

    /**
     * @param array<int, string> $exclude
     */
    public function bootAll(array $exclude = [], bool $systemOnly = false, ?ModuleProfile $profile = null): void
    {
        if ($this->started) {
            throw new ModuleBootFailure('module_boot_already_started');
        }
        $this->started = true;
        $planningStarted = hrtime(true);
        $profile ??= $systemOnly ? ModuleProfile::Setup : ModuleProfile::Maintenance;
        $base = $this->app->getBasePath();
        $this->system = ModuleLoadPlan::resolve(ReleaseCatalog::definitions($base))->modules;
        $this->availableModules = $this->system;
        $selected = match ($profile) {
            ModuleProfile::Setup, ModuleProfile::Recovery => array_intersect_key($this->system, array_flip(['Core', 'Auth', 'Setup'])),
            ModuleProfile::Runtime, ModuleProfile::Management => array_diff_key($this->system, ['Setup' => true]),
            ModuleProfile::Maintenance => $this->system,
        };

        if ($profile === ModuleProfile::Runtime || $profile === ModuleProfile::Management) {
            $registry = $this->app->make(ModuleInstallationRegistry::class);
            $records = $registry->snapshot($profile === ModuleProfile::Management);
            $registry->assertReleaseSchema();
            $catalog = new AdmissionCatalog($base);
            $entries = $catalog->entries();
            $wanted = [];
            if ($profile === ModuleProfile::Runtime && config('cms.module_schema_maintenance') === true) {
                throw new ModuleBootFailure('module_maintenance');
            }
            if ($profile === ModuleProfile::Runtime) {
                foreach ($records as $id => $record) {
                    if ($record['is_enabled'] && !isset($this->system[$id]) && $record['artifact_digest'] !== null) {
                        $wanted[$record['artifact_digest']] = true;
                    }
                }
                $entries = array_intersect_key($entries, $wanted);
            }
            $this->verified = $catalog->verify($entries, $this->issues);
            $this->checkOwnership();
            if ($profile === ModuleProfile::Management) {
                $candidates = $catalog->discover($this->issues);
                foreach ($candidates as $candidate) {
                    if (!ModuleManifest::supports((string) config('cms.version'), $candidate->compatibility)) {
                        $this->issues[$candidate->name] = 'incompatible_cms';
                    }
                    if ($this->isReleaseModule($candidate->name)) {
                        $this->issues['candidate:' . $candidate->name] = 'release_module_id_reserved';
                        continue;
                    }
                    $this->availableModules[$candidate->name] ??= $candidate;
                }
                foreach ($this->verified as $module) {
                    $current = $this->availableModules[$module->name] ?? null;
                    if ($current === null || (!$current->system && ($current->digest === null
                        || version_compare($module->version, $current->version, '>')))) {
                        $this->availableModules[$module->name] = $module;
                    }
                }
            }

            $eligible = $this->eligible($records);
            $this->issues += $eligible->issues;
            if ($profile === ModuleProfile::Runtime) {
                $selected += $eligible->modules;
                unset($selected['Setup']);
            }
        }

        $plan = ModuleLoadPlan::resolve(array_diff_key($selected, array_fill_keys($exclude, true)), $this->issuesFor($selected));
        $this->planningNanoseconds = hrtime(true) - $planningStarted;
        $this->modules = $plan->modules;
        try {
            $this->registerDatabasePaths();
            if ($profile !== ModuleProfile::Recovery) {
                $this->registerViews();
                $this->registerSystemRoutes();
            }
            if (array_filter($this->modules, static fn (ModuleDefinition $module): bool => !$module->system) !== []) {
                $this->autoload = ModuleAutoload::register($this->modules);
            }
            $this->registerProviders();
            $this->registerOptionalRoutes();
            $this->bootProviders();
            $this->plan = $plan;
        } catch (\Throwable $error) {
            if ($this->autoload !== null) {
                spl_autoload_unregister($this->autoload);
            }
            $this->modules = [];
            throw new ModuleBootFailure('module_registration_failed', previous: $error);
        }
    }

    public function planningNanoseconds(): int
    {
        return $this->planningNanoseconds;
    }

    /** @return array<string, string> */
    public function issues(): array
    {
        return $this->issues + ($this->plan->issues ?? []);
    }

    public function verified(string $name, ?string $digest = null): ?ModuleDefinition
    {
        if ($digest !== null) {
            $module = $this->verified[$digest] ?? null;

            return $module?->name === $name ? $module : null;
        }
        $module = $this->availableModules[$name] ?? null;

        return $module?->digest !== null ? $module : null;
    }

    public function hasExclusiveLock(): bool
    {
        return $this->operationLock?->exclusive === true;
    }

    public function isReleaseModule(string $name): bool
    {
        return in_array(strtolower($name), array_map('strtolower', ReleaseCatalog::MODULES), true);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function hasInstalledDependent(string $name, array $records, bool $enabledOnly = false): bool
    {
        foreach ($records as $id => $record) {
            $digest = $record['artifact_digest'] ?? null;
            if ($digest === null || ($enabledOnly && !$record['is_enabled'])) {
                continue;
            }
            $module = $this->verified($id, $digest);
            if ($module !== null && in_array($name, $module->dependencies, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, array<string, mixed>> $records */
    public function eligible(array $records, ?string $enable = null): ModuleLoadPlan
    {
        $selected = array_diff_key($this->system, ['Setup' => true]);
        $issues = [];
        foreach ($records as $id => $record) {
            if (isset($this->system[$id]) || (!$record['is_enabled'] && $id !== $enable)) {
                continue;
            }
            $digest = $record['artifact_digest'] ?? null;
            $module = $digest === null ? null : $this->verified($id, $digest);
            if ($module === null || $module->version !== $record['installed_version'] || ($record['pending_operation'] ?? null) !== null) {
                $issues[$id] = $this->issues[$id] ?? ($digest === null ? 'legacy_admission_required' : 'installed_artifact_mismatch');
                continue;
            }
            $selected[$id] = $module;
        }

        $issues += $this->app->make(ModuleInstallationRegistry::class)->schemaIssues($selected);

        return ModuleLoadPlan::resolve($selected, $issues);
    }

    /** @param array<string, array<string, mixed>> $records */
    public function schemaPlan(ModuleDefinition $target, array $records): ModuleLoadPlan
    {
        $available = array_diff_key($this->system, ['Setup' => true]);
        foreach ($records as $id => $record) {
            $digest = $record['artifact_digest'] ?? null;
            $module = $digest === null ? null : $this->verified($id, $digest);
            if ($module !== null && $module->version === $record['installed_version'] && ($record['pending_operation'] ?? null) === null) {
                $available[$id] = $module;
            }
        }
        $available[$target->name] = $target;
        $needed = [];
        $collect = static function (string $id) use (&$collect, &$needed, $available): void {
            if (isset($needed[$id]) || !isset($available[$id])) {
                return;
            }
            $needed[$id] = $available[$id];
            foreach ($available[$id]->dependencies as $dependency) {
                $collect($dependency);
            }
        };
        $collect($target->name);

        $issues = $this->app->make(ModuleInstallationRegistry::class)->schemaIssues(array_diff_key($needed, [$target->name => true]));

        return ModuleLoadPlan::resolve($needed, $issues);
    }

    private function checkOwnership(): void
    {
        $invalid = [];
        $namespaces = [];
        $routes = [];
        foreach ($this->verified as $digest => $module) {
            if (!ModuleManifest::supports((string) config('cms.version'), $module->compatibility)) {
                $this->issues[$module->name] = 'incompatible_cms';
                unset($this->verified[$digest]);
                continue;
            }
            foreach ($this->system as $id => $system) {
                if (strcasecmp($id, $module->name) === 0) {
                    $invalid[$module->name] = 'release_module_id_reserved';
                }
            }
            $namespace = strtolower((string) $module->namespace) . '\\';
            foreach ($namespaces as $other => $owner) {
                if ((str_starts_with($namespace, $other) || str_starts_with($other, $namespace))
                    && ($owner !== $module->name || $namespace !== $other)) {
                    $invalid[$module->name] = $invalid[$owner] = 'module_namespace_collision';
                }
            }
            $namespaces[$namespace] = $module->name;
            foreach ($module->metadata['server_routes'] ?? [] as $route) {
                $path = $route['method'] . ' ' . ModuleDefinition::routePrefix($module->name) . $route['path'];
                foreach (['path:' . $path, 'name:' . $route['name']] as $key) {
                    if (isset($routes[$key]) && $routes[$key] !== $module->name) {
                        $invalid[$module->name] = $invalid[$routes[$key]] = 'module_route_collision';
                    }
                    $routes[$key] = $module->name;
                }
            }
        }
        foreach ($this->verified as $digest => $module) {
            if (isset($invalid[$module->name])) {
                unset($this->verified[$digest]);
            }
        }
        $this->issues = $invalid + $this->issues;
    }

    /**
     * @param array<string, ModuleDefinition> $selected
     * @return array<string, string>
     */
    private function issuesFor(array $selected): array
    {
        // The diagnostic inventory may also contain rejected, inactive versions.
        return array_diff_key($this->issues, $selected);
    }

    /**
     * @return array<string, array{name: string, version: string, dependencies: array<int, string>, assets: array<string, mixed>, author: array{name: string, url?: string}|null, system: bool}>
     */
    public function all(): array
    {
        $result = [];

        foreach ($this->modules as $name => $module) {
            $result[$name] = [
                'name' => $module->name,
                'version' => $module->version,
                'dependencies' => $module->dependencies,
                'assets' => $module->assets,
                'author' => $module->author,
                'system' => $module->system,
            ];
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    public function listAll(): array
    {
        $result = [];

        foreach ($this->modules as $name => $module) {
            $result[$name] = $module->version;
        }

        return $result;
    }

    /**
     * @return array<string, ModuleDefinition>
     */
    public function definitions(): array
    {
        return $this->modules;
    }

    /**
     * @return array<string, ModuleDefinition>
     */
    public function availableDefinitions(): array
    {
        return $this->availableModules;
    }

    /**
     * @return array<int, string>
     */
    public function migrationPaths(): array
    {
        return $this->modulePaths('migrations');
    }

    /**
     * @return array<int, string>
     */
    public function seedPaths(): array
    {
        return $this->modulePaths('seeds');
    }

    private function registerDatabasePaths(): void
    {
        config([
            'database.migrations.paths' => $this->migrationPaths(),
            'database.seeds.paths' => $this->seedPaths(),
        ]);
    }

    /**
     * @param 'migrations'|'seeds' $property
     * @return array<int, string>
     */
    private function modulePaths(string $property): array
    {
        $paths = [];

        foreach ($this->system as $module) {
            $path = $module->resolve($module->{$property});

            if ($path !== null && is_dir($path)) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }

    private function registerViews(): void
    {
        foreach ($this->modules as $module) {
            if ($module->views !== null) {
                $this->app->getView()->addNamespace(
                    ModuleDefinition::permissionNamespace($module->name),
                    ArtifactIntegrity::path($module->path, $module->views, directory: true),
                );
            }
        }
    }

    private function registerProviders(): void
    {
        foreach ($this->modules as $name => $module) {
            if ($module->provider === null) {
                continue;
            }

            if (!is_subclass_of($module->provider, ServiceProviderInterface::class)) {
                throw new \RuntimeException('invalid_module_provider');
            }
            $provider = new $module->provider($this->app);
            $provider->register();
            $this->app->addProvider($provider);
            $this->providers[$name] = $provider;
        }
    }

    private function registerSystemRoutes(): void
    {
        foreach ($this->modules as $module) {
            $routesPath = $module->resolve($module->routes);

            if ($module->system && $routesPath !== null) {
                require $routesPath;
            }
        }
    }

    private function registerOptionalRoutes(): void
    {
        foreach ($this->modules as $module) {
            foreach ($module->metadata['server_routes'] ?? [] as $route) {
                $registered = router()->add($route['method'], ModuleDefinition::routePrefix($module->name) . $route['path'], [
                    $route['class'], $route['action'],
                ]);
                $registered->name($route['name'])->middleware(RequireInstalled::class);
                if (isset($route['permission'])) {
                    $registered->middleware(RequirePermission::class, $route['permission']);
                }
            }
        }
    }

    private function bootProviders(): void
    {
        foreach ($this->providers as $provider) {
            $provider->boot();
        }
    }
}
