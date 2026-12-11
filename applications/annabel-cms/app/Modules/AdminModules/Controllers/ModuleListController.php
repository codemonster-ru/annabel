<?php

namespace Codemonster\Cms\Modules\AdminModules\Controllers;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessAdministration;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\Services\ModuleActivationManager;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Modules\Core\Services\ModuleInstaller;
use Codemonster\Cms\Modules\Core\Services\ModuleTableClaims;
use Codemonster\Cms\Modules\Core\Services\ModuleUpdater;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Lifecycle\ExtensionLifecycleCoordinator;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

class ModuleListController
{
    private const DEFAULT_PER_PAGE = 10;
    private const NO_STORE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    /** @var list<int> */
    private const PER_PAGE_OPTIONS = [10, 25, 50];

    public function __construct(
        private AdminScreenRendererInterface $admin,
        private ModuleManager $modules,
        private ModuleInstallationRegistry $installations,
        private ModuleActivationManager $activation,
        private ModuleInstaller $installer,
        private ModuleUpdater $updater,
        private UserSessionInterface $users,
        private AccessAdministration $access,
    ) {
    }

    public function index(): Response
    {
        return $this->admin->renderAuthenticated('admin.settings.modules');
    }

    public function data(Request $request): Response
    {
        $modules = [];
        $records = $this->installations->records();
        if ($records === null) {
            throw new PublicHttpException(503, 'The module registry is unavailable.');
        }
        $inventory = $this->modules->availableDefinitions();
        $issues = $this->modules->issues();
        $actor = $this->users->current();
        $manageable = $actor?->superadministrator === true;
        $lifecycle = ExtensionLifecycleCoordinator::configured();
        $active = $lifecycle && $actor !== null ? app(ExtensionLifecycleCoordinator::class)->activeSummary($actor) : null;
        $retained = $lifecycle && $manageable ? array_count_values(app(ModuleTableClaims::class)->owners()) : [];
        $pending = array_filter($records, static fn (array $record): bool => ($record['pending_operation'] ?? null) !== null);
        $mutable = $manageable && $pending === [] && $active === null;
        $schemaWindow = $mutable && ($lifecycle || config('cms.module_schema_maintenance') === true);

        foreach (array_keys($inventory + $records + $issues + $retained) as $name) {
            if ($this->modules->isReleaseModule($name)) {
                continue;
            }
            $module = $inventory[$name] ?? null;
            $record = $records[$name] ?? null;
            $installed = $record['installed_version'] ?? null;
            $digest = $record['artifact_digest'] ?? null;
            $admitted = $module?->digest !== null;
            $installedUnavailable = $digest !== null && $this->modules->verified($name, $digest) === null;
            $issue = $issues[$name] ?? ($installedUnavailable ? 'installed_artifact_mismatch' : null);
            $canInstall = $admitted && $this->installer->canInstall($module, $records);
            if ($issue === null && $admitted && $record === null && !$canInstall) {
                $issue = 'unavailable_dependency';
            }
            $targets = [];
            if ($lifecycle && $schemaWindow) {
                foreach ($this->modules->admittedVersions($name) as $candidate) {
                    if ($this->installer->canInstall($candidate, $records) || $this->updater->canUpdate($candidate, $records, stagedOwnerEnabled: true)) {
                        $targets[] = ['version' => $candidate->version, 'digest' => $candidate->digest];
                    }
                }
            }
            $modules[] = [
                'name' => $name,
                'version' => $module?->version,
                'admitted_digest' => $module?->schemaVersion === 2 ? $module->digest : null,
                'installed_version' => $installed,
                'dependencies' => $module->dependencies ?? [],
                'author' => $module?->author,
                'admission' => match (true) {
                    ($record['pending_operation'] ?? null) !== null => 'recovery_required',
                    $issue !== null && (!$admitted || $installedUnavailable) => 'blocked',
                    $record !== null && $digest === null => 'legacy',
                    $admitted => 'admitted',
                    default => 'discovered',
                },
                'diagnostic' => $issue,
                'is_installed' => $installed !== null,
                'is_enabled' => $record['is_enabled'] ?? false,
                'can_enable' => $mutable && $this->activation->canEnable($name, $records),
                'can_disable' => $mutable && $this->activation->canDisable($name, $records),
                'can_install' => $schemaWindow && ($lifecycle ? $record === null && $targets !== [] : $canInstall),
                'can_uninstall' => $mutable && $this->installer->canUninstall($name, $records),
                'can_update' => $schemaWindow && ($lifecycle ? $record !== null && $targets !== [] : $admitted && $this->updater->canUpdate($module, $records)),
                'targets' => $targets,
                'retained_data' => $record === null && isset($retained[$name]),
            ];
        }

        usort(
            $modules,
            static fn (array $left, array $right): int => strnatcasecmp($left['name'], $right['name']),
        );

        $page = $this->positiveInteger($request->query('page'), 1);
        $perPage = $this->positiveInteger($request->query('per_page'), self::DEFAULT_PER_PAGE);

        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $total = count($modules);

        return Response::json([
            'data' => array_slice($modules, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'current_page' => $page,
            'per_page' => $perPage,
            'csrf_token' => csrf_token(),
            'lifecycle' => $lifecycle,
            'operation' => $active,
        ], 200, self::NO_STORE);
    }

    public function operationPreview(Request $request, string $name): Response
    {
        $action = $request->query('action');
        $digest = $request->query('artifact_digest');
        $transition = $request->query('transition');
        if (!is_string($action) || ($digest !== null && !is_string($digest))
            || ($transition !== null && !AssetRules::validDigest($transition))
        ) {
            throw new HttpException(422, 'Invalid extension operation.', self::NO_STORE);
        }

        return Response::json(
            app(ExtensionLifecycleCoordinator::class)->previewModule($this->actor(), $name, $action, $digest, $transition),
            200,
            self::NO_STORE,
        );
    }

    public function operationStatus(string $operation): Response
    {
        return Response::json(
            app(ExtensionLifecycleCoordinator::class)->status($this->actor(), $operation, includeHistory: true),
            200,
            self::NO_STORE,
        );
    }

    public function enable(Request $request, string $name): Response
    {
        $restore = $request->input('restore_permissions') === '1';

        return ExtensionLifecycleCoordinator::configured() ? $this->applyShort($request, $name, 'enable', $restore)
            : $this->changeState($name, true, $restore);
    }

    public function enableTransition(Request $request, string $name): Response
    {
        $this->assertManagementRequest($name);
        $operation = $request->input('operation_id');
        $revision = $request->input('revision');
        if (!is_string($operation) || !preg_match('/\A[a-f0-9]{32}\z/D', $operation)
            || !is_string($revision) || !preg_match('/\A[1-9][0-9]{0,8}\z/D', $revision)
        ) {
            throw new HttpException(422, 'Invalid extension operation.', self::NO_STORE);
        }

        return Response::json(
            app(ExtensionLifecycleCoordinator::class)->enableTransition(
                $this->actor(),
                $name,
                $operation,
                (int) $revision,
                $request->input('restore_permissions') === '1',
            ),
            200,
            self::NO_STORE,
        );
    }

    public function disable(Request $request, string $name): Response
    {
        return ExtensionLifecycleCoordinator::configured() ? $this->applyShort($request, $name, 'disable')
            : $this->changeState($name, false);
    }

    public function install(Request $request, string $name): Response
    {
        if (ExtensionLifecycleCoordinator::configured()) {
            return $this->applySchema($request, $name, 'install');
        }

        return $this->changeInstallation($name, true, $request);
    }

    public function uninstall(Request $request, string $name): Response
    {
        return ExtensionLifecycleCoordinator::configured() ? $this->applyShort($request, $name, 'uninstall')
            : $this->changeInstallation($name, false);
    }

    public function update(Request $request, string $name): Response
    {
        if (ExtensionLifecycleCoordinator::configured()) {
            return $this->applySchema($request, $name, 'update');
        }
        $this->assertManagementRequest($name, schema: true);
        $digest = $this->artifactTarget($request, $name);
        try {
            $this->updater->update($name, fn ($target, $connection, $prepare) => $this->access
                ->authorizeModuleSchemaChange($this->actor(), $target, 'update', $connection, $prepare), $digest);
        } catch (\RuntimeException $exception) {
            if ($exception instanceof HttpException) {
                throw $exception;
            }

            return $this->operationFailure($exception);
        }

        return Response::json(['message' => 'Module updated successfully.']);
    }

    private function applyShort(Request $request, string $name, string $action, bool $restore = false): Response
    {
        $this->assertManagementRequest($name);
        $token = $request->input('confirmation');
        if (!is_string($token)) {
            throw new HttpException(409, 'Confirm the operation preview before continuing.', self::NO_STORE + [
                'X-Annabel-Error-Code' => 'extension_plan_required',
            ]);
        }

        return Response::json(
            app(ExtensionLifecycleCoordinator::class)->applyModule($this->actor(), $name, $action, $restore, $token),
            200,
            self::NO_STORE,
        );
    }

    private function applySchema(Request $request, string $name, string $action): Response
    {
        $this->assertManagementRequest($name);
        $confirmation = $request->input('confirmation');
        $digest = $request->input('artifact_digest');
        if (!is_string($confirmation) || !is_string($digest)) {
            throw new HttpException(409, 'Confirm the operation preview before continuing.', self::NO_STORE + [
                'X-Annabel-Error-Code' => 'extension_plan_required',
            ]);
        }

        return Response::json(
            app(ExtensionLifecycleCoordinator::class)->applySchema($this->actor(), $name, $action, $digest, $confirmation),
            202,
            self::NO_STORE,
        );
    }

    private function changeState(string $name, bool $enabled, bool $restoreGrants = false): Response
    {
        $this->assertManagementRequest($name);
        try {
            $this->access->changeModuleState(
                $this->actor(),
                $name,
                $enabled ? 'enable' : 'disable',
                $restoreGrants,
                $enabled ? fn () => $this->activation->enable($name) : fn () => $this->activation->disable($name),
            );
        } catch (\RuntimeException $exception) {
            if ($exception instanceof HttpException) {
                throw $exception;
            }

            return $this->operationFailure($exception);
        }

        return Response::json([
            'message' => sprintf('Module %s successfully.', $enabled ? 'enabled' : 'disabled'),
        ]);
    }

    private function changeInstallation(string $name, bool $installed, ?Request $request = null): Response
    {
        $this->assertManagementRequest($name, schema: $installed);
        $digest = $request === null ? null : $this->artifactTarget($request, $name);
        try {
            if ($installed) {
                $this->installer->install($name, fn ($target, $connection, $prepare) => $this->access
                    ->authorizeModuleSchemaChange($this->actor(), $target, 'install', $connection, $prepare), $digest);
            } else {
                $this->access->changeModuleState(
                    $this->actor(),
                    $name,
                    'uninstall',
                    false,
                    fn () => $this->installer->uninstall($name),
                );
            }
        } catch (\RuntimeException $exception) {
            if ($exception instanceof HttpException) {
                throw $exception;
            }

            return $this->operationFailure($exception);
        }

        return Response::json([
            'message' => sprintf('Module %s successfully.', $installed ? 'installed' : 'uninstalled'),
        ]);
    }

    private function operationFailure(\RuntimeException $error): Response
    {
        $code = $error->getMessage();
        if (preg_match('/\A[a-z_]+\z/D', $code) === 1) {
            return Response::json(['message' => 'The module operation could not complete.', 'code' => $code], 422);
        }

        return Response::json(['message' => 'The module operation requires operator review.'], 503);
    }

    private function assertManagementRequest(string $name, bool $schema = false): void
    {
        if (!ModuleManifest::validId($name) || $this->modules->isReleaseModule($name)) {
            throw new HttpException(422, 'The optional module ID is invalid.');
        }
        if (($schema && config('cms.module_schema_maintenance') !== true) || !$this->modules->hasExclusiveLock()) {
            throw new HttpException(409, 'A module management operation is unavailable.', [
                'X-Annabel-Error-Code' => 'module_operation_unavailable',
            ]);
        }
    }

    private function artifactTarget(Request $request, string $name): ?string
    {
        $digest = $request->input('artifact_digest');
        $candidate = $digest === null ? $this->modules->verified($name)
            : (is_string($digest) ? $this->modules->verified($name, $digest) : null);
        if ($candidate === null || ($digest === null && $candidate->schemaVersion === 2)) {
            throw new HttpException(409, 'Reload the module inventory before applying this version.', [
                'X-Annabel-Error-Code' => 'module_artifact_changed',
            ]);
        }

        return $candidate->digest;
    }

    private function actor(): AuthenticatedUser
    {
        return $this->users->current(true) ?? throw new HttpException(401);
    }

    private function positiveInteger(mixed $value, int $default): int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return is_int($value) ? $value : $default;
    }
}
