<?php

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Annabel\Application;
use Codemonster\Annabel\Contracts\ServiceProviderInterface;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Lifecycle\DeploymentTransition;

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
    /** @var (\Closure():void)|null */
    private ?\Closure $managementInventory = null;
    /** @var array<string, array{id:string, version:string, digest:string}>|null */
    private ?array $managementAdmissions = null;
    private ?AdmissionCatalog $managementCatalogue = null;
    private int $planningNanoseconds = 0;
    private int $artifactVerificationNanoseconds = 0;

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
        if ($profile !== ModuleProfile::Recovery) {
            $this->registerSystemRoutes(array_diff_key($selected, array_fill_keys($exclude, true)));
        }

        if ($profile === ModuleProfile::Runtime || $profile === ModuleProfile::Management) {
            $registry = $this->app->make(ModuleInstallationRegistry::class);
            $records = $registry->snapshot($profile === ModuleProfile::Management);
            $registry->assertReleaseSchema();
            $catalog = new AdmissionCatalog($base);
            $entries = $catalog->entries();
            if ($profile === ModuleProfile::Management) {
                $this->managementAdmissions = $entries;
                $this->managementCatalogue = $catalog;
                $this->managementInventory = function () use ($catalog, $entries, $records): void {
                    $this->verifyAdmitted($catalog, $entries);
                    $this->discoverManagementInventory($catalog);
                    $this->issues += $this->eligible($records)->issues;
                };
            } else {
                if (config('cms.module_schema_maintenance') === true) {
                    throw new ModuleBootFailure('module_maintenance');
                }
                $wanted = [];
                foreach ($records as $id => $record) {
                    if ($record['is_enabled'] && !isset($this->system[$id]) && $record['artifact_digest'] !== null) {
                        $wanted[$record['artifact_digest']] = true;
                    }
                }
                $this->verifyAdmitted($catalog, array_intersect_key($entries, $wanted));
                $eligible = $this->eligible($records);
                $this->issues += $eligible->issues;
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

    public function artifactVerificationNanoseconds(): int
    {
        return $this->artifactVerificationNanoseconds;
    }

    /** @return array<string, string> */
    public function issues(): array
    {
        $this->loadManagementInventory();

        return $this->issues + ($this->plan->issues ?? []);
    }

    public function verified(string $name, ?string $digest = null): ?ModuleDefinition
    {
        $this->loadManagementInventory();
        if ($digest !== null) {
            $module = $this->verified[$digest] ?? null;

            return $module?->name === $name ? $module : null;
        }
        $module = $this->availableModules[$name] ?? null;

        return $module?->digest !== null ? $module : null;
    }

    /** @internal Exact management lookup against the same snapshot the full verification uses. */
    public function verifiedAdmission(string $name, string $digest): ?ModuleDefinition
    {
        if ($this->managementAdmissions !== null && ($this->managementAdmissions[$digest]['id'] ?? null) !== $name) {
            return null;
        }

        return $this->verified($name, $digest);
    }

    /**
     * @internal Distribution read model only. Preview and lifecycle mutations use the full inventory.
     * @param array<string,true> $owners
     */
    public function distributionInventory(array $owners): self
    {
        $catalog = $this->managementCatalogue;
        if ($catalog === null || $this->managementAdmissions === null || $this->operationLock?->hasInstallationFence() !== true) {
            return $this;
        }
        $entries = $catalog->ownership()->scope($this->managementAdmissions, $owners);
        if ($entries === null) {
            return $this;
        }

        $view = clone $this;
        $view->managementAdmissions = null;
        $view->managementCatalogue = null;
        $view->managementInventory = null;
        $view->verifyAdmitted($catalog, $entries);

        return $view;
    }

    /** @return list<ModuleDefinition> */
    public function admittedVersions(string $name): array
    {
        $this->loadManagementInventory();
        $versions = array_values(array_filter($this->verified, static fn (ModuleDefinition $module): bool => $module->name === $name));
        usort($versions, static fn (ModuleDefinition $left, ModuleDefinition $right): int => version_compare($right->version, $left->version));

        return $versions;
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
        return $this->installedDependents($name, $records, $enabledOnly) !== [];
    }

    /**
     * @param array<string,array<string,mixed>> $records
     * @return list<string>
     */
    public function installedDependents(string $name, array $records, bool $enabledOnly = false): array
    {
        $blocked = [];
        foreach ($records as $id => $record) {
            $digest = $record['artifact_digest'] ?? null;
            if ($id === $name || $this->isReleaseModule($id) || ($enabledOnly && !$record['is_enabled'])) {
                continue;
            }
            $module = is_string($digest) ? $this->verified($id, $digest) : null;
            if ($module === null || $module->version !== ($record['installed_version'] ?? null)
                || in_array($name, $module->dependencies, true)) {
                $blocked[] = $id;
            }
        }
        sort($blocked, SORT_STRING);

        return $blocked;
    }

    public function writersClosedFor(): ?string
    {
        return $this->operationLock?->writersClosedFor();
    }

    /** @return array{plan:string,checkpoint:string,backup:string}|null */
    public function recoveryReceipt(string $operationId): ?array
    {
        return $this->operationLock?->recovery($operationId);
    }

    public function stagedTransition(string $digest): ?DeploymentTransition
    {
        return $this->operationLock?->stagedTransition($digest);
    }

    public function boundTransition(string $id, string $plan): ?DeploymentTransition
    {
        return $this->operationLock?->boundTransition($id, $plan);
    }

    /**
     * The staged owner is a projection for a protected deployment transition.
     * Its physical schema is checked after installation.
     *
     * @param array<string, array<string, mixed>> $records
     */
    public function eligible(array $records, ?string $enable = null, ?ModuleDefinition $stagedOwner = null): ModuleLoadPlan
    {
        $this->loadManagementInventory();
        $selected = array_diff_key($this->system, ['Setup' => true]);
        $issues = [];
        foreach ($records as $id => $record) {
            if (isset($this->system[$id]) || $id === $stagedOwner?->name || (!$record['is_enabled'] && $id !== $enable)) {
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
        if ($stagedOwner !== null) {
            $selected[$stagedOwner->name] = $stagedOwner;
        }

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

    private function loadManagementInventory(): void
    {
        $load = $this->managementInventory;
        if ($load === null) {
            return;
        }
        // The loader computes initial eligibility using the inventory it just verified.
        $this->managementAdmissions = null;
        $this->managementCatalogue = null;
        $this->managementInventory = null;
        try {
            $load();
        } catch (\Throwable $error) {
            $failure = $error instanceof ModuleBootFailure
                ? $error : new ModuleBootFailure('module_inventory_unavailable', previous: $error);
            $this->managementInventory = static function () use ($failure): void {
                throw $failure;
            };
            throw $failure;
        }
    }

    /** @param array<string, array{id:string, version:string, digest:string}> $entries */
    private function verifyAdmitted(AdmissionCatalog $catalog, array $entries): void
    {
        if ($entries !== []) {
            $verificationStarted = hrtime(true);
            $this->verified = $catalog->verify($entries, $this->issues);
            $this->artifactVerificationNanoseconds = hrtime(true) - $verificationStarted;
        }
        $this->checkOwnership(new ModuleRoutes(router()));
    }

    private function discoverManagementInventory(AdmissionCatalog $catalog): void
    {
        foreach ($catalog->discover($this->issues) as $candidate) {
            $issue = ModuleManifest::compatibilityIssue($candidate, (string) config('cms.version'));
            if ($issue !== null) {
                $this->issues[$candidate->name] = $issue;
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

    private function checkOwnership(ModuleRoutes $http): void
    {
        $invalid = [];
        $namespaces = [];
        $stems = [];
        $tablePrefixes = [];
        $routes = [];
        foreach ($this->verified as $digest => $module) {
            $issue = ModuleManifest::compatibilityIssue($module, (string) config('cms.version'));
            if ($issue !== null) {
                $this->issues[$module->name] = $issue;
                unset($this->verified[$digest]);
                continue;
            }
            foreach ($this->system as $id => $system) {
                if (strcasecmp($id, $module->name) === 0) {
                    $invalid[$module->name] = 'release_module_id_reserved';
                }
            }
            $namespace = strtolower((string) $module->namespace) . '\\';
            foreach ($namespaces as [$other, $owner]) {
                if ((str_starts_with($namespace, $other) || str_starts_with($other, $namespace))
                    && ($owner !== $module->name || $namespace !== $other)) {
                    $invalid[$module->name] = $invalid[$owner] = 'module_namespace_collision';
                }
            }
            $namespaces[] = [$namespace, $module->name];
            $stem = ModuleDefinition::permissionNamespace($module->name);
            if (isset($stems[$stem]) && $stems[$stem] !== $module->name) {
                $invalid[$module->name] = $invalid[$stems[$stem]] = 'module_permission_or_view_namespace_collision';
            }
            $stems[$stem] = $module->name;
            if ($module->tables !== []) {
                $prefix = 'm_' . ModuleDefinition::tableStem($module->name) . '_';
                foreach ($tablePrefixes as [$other, $owner]) {
                    if ($owner !== $module->name && (str_starts_with($prefix, $other) || str_starts_with($other, $prefix))) {
                        $invalid[$module->name] = $invalid[$owner] = 'module_table_prefix_collision';
                    }
                }
                $tablePrefixes[] = [$prefix, $module->name];
            }
            foreach ($module->metadata['server_routes'] ?? [] as $route) {
                if ($module->schemaVersion === 2 && $http->conflictsWithSystem($module, $route)) {
                    $invalid[$module->name] = 'module_system_route_collision';
                }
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
        $this->loadManagementInventory();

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
            $this->runProvider($module, $provider->register(...));
            $this->app->addProvider($provider);
            $this->providers[$name] = $provider;
        }
    }

    /** @param array<string, ModuleDefinition> $modules */
    private function registerSystemRoutes(array $modules): void
    {
        foreach ($modules as $module) {
            $routesPath = $module->resolve($module->routes);

            if ($module->system && $routesPath !== null) {
                require $routesPath;
            }
        }
    }

    private function registerOptionalRoutes(): void
    {
        $routes = new ModuleRoutes(router());
        foreach ($this->modules as $module) {
            $routes->register($module);
        }
    }

    private function bootProviders(): void
    {
        foreach ($this->providers as $name => $provider) {
            $this->runProvider($this->modules[$name], $provider->boot(...));
        }
    }

    private function runProvider(ModuleDefinition $module, \Closure $run): void
    {
        if ($module->schemaVersion === 1) {
            $run();

            return;
        }
        $container = $this->app->getContainer();
        $bindings = $container->getBindings();
        $instances = $container->getInstances();
        $routes = router()->routes();
        $run();
        $prefix = $module->namespace . '\\';
        foreach ($container->getBindings() as $key => $binding) {
            if (($bindings[$key] ?? null) !== $binding && !str_starts_with((string) $key, $prefix)) {
                throw new ModuleBootFailure('module_foreign_binding');
            }
        }
        foreach ($instances as $key => $instance) {
            if (($container->getInstances()[$key] ?? null) !== $instance && !str_starts_with((string) $key, $prefix)) {
                throw new ModuleBootFailure('module_foreign_instance');
            }
        }
        if (router()->routes() !== $routes) {
            throw new ModuleBootFailure('module_provider_route');
        }
    }
}
