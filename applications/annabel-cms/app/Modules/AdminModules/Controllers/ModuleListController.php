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
use Codemonster\Cms\Modules\Core\Services\ModuleUpdater;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

class ModuleListController
{
    private const DEFAULT_PER_PAGE = 10;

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
            throw new HttpException(503, 'The module registry is unavailable.');
        }
        $inventory = $this->modules->availableDefinitions();
        $issues = $this->modules->issues();
        $manageable = $this->users->current()?->superadministrator === true;
        $pending = array_filter($records, static fn (array $record): bool => ($record['pending_operation'] ?? null) !== null);
        $mutable = $manageable && $pending === [];
        $schemaWindow = $mutable && config('cms.module_schema_maintenance') === true;

        foreach (array_keys($inventory + $records + $issues) as $name) {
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
                'can_install' => $schemaWindow && $canInstall,
                'can_uninstall' => $mutable && $this->installer->canUninstall($name, $records),
                'can_update' => $schemaWindow && $admitted && $this->updater->canUpdate($module, $records),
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
        ]);
    }

    public function enable(Request $request, string $name): Response
    {
        return $this->changeState($name, true, $request->input('restore_permissions') === '1');
    }

    public function disable(string $name): Response
    {
        return $this->changeState($name, false);
    }

    public function install(Request $request, string $name): Response
    {
        return $this->changeInstallation($name, true, $request);
    }

    public function uninstall(string $name): Response
    {
        return $this->changeInstallation($name, false);
    }

    public function update(Request $request, string $name): Response
    {
        $this->assertManagementRequest($name, schema: true);
        $this->assertArtifactTarget($request, $name);
        try {
            $this->updater->update($name, fn () => $this->access->authorizeModuleSchemaChange($this->actor(), $name, 'update'));
        } catch (\RuntimeException $exception) {
            if ($exception instanceof HttpException) {
                throw $exception;
            }

            return $this->operationFailure($exception);
        }

        return Response::json(['message' => 'Module updated successfully.']);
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
        if ($request !== null) {
            $this->assertArtifactTarget($request, $name);
        }
        try {
            if ($installed) {
                $this->installer->install($name, fn () => $this->access->authorizeModuleSchemaChange($this->actor(), $name, 'install'));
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

    private function assertArtifactTarget(Request $request, string $name): void
    {
        $candidate = $this->modules->verified($name);
        if ($candidate?->schemaVersion === 2 && $request->input('artifact_digest') !== $candidate->digest) {
            throw new HttpException(409, 'Reload the module inventory before applying this version.', [
                'X-Annabel-Error-Code' => 'module_artifact_changed',
            ]);
        }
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
