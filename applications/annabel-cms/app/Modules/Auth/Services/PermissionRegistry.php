<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;

final class PermissionRegistry
{
    private const OWNERS = [
        'admin' => 'Admin',
        'users' => 'AdminUsers',
        'roles' => 'AdminUsers',
        'modules' => 'AdminModules',
        'system_updates' => 'AdminModules',
        'settings' => 'AdminSettings',
        'themes' => 'AdminSettings',
        'pages' => 'AdminPages',
    ];

    /** @var array<string, array{code: string, name: string, category: string, sort_order: int, delegation: 'delegable'|'restricted'}>|null */
    private ?array $permissions = null;

    public function __construct(
        private ModuleManager $modules,
        private ModuleInstallationRegistry $installations,
    ) {
    }

    /** @return list<array{code: string, name: string, category: string, sort_order: int}> */
    public function all(): array
    {
        return array_values(array_map(
            static fn (array $permission): array => [
                'code' => $permission['code'],
                'name' => $permission['name'],
                'category' => $permission['category'],
                'sort_order' => $permission['sort_order'],
            ],
            $this->catalog(),
        ));
    }

    /** @return array<string, array{code: string, name: string, category: string, sort_order: int, delegation: 'delegable'|'restricted'}> */
    private function catalog(): array
    {
        if ($this->permissions !== null) {
            return $this->permissions;
        }

        $permissions = [];
        foreach ($this->modules->definitions() as $module) {
            $declared = $module->metadata['permissions'] ?? [];

            if (!is_array($declared)) {
                throw new \RuntimeException("Module permissions must be an array: {$module->name}");
            }

            foreach ($declared as $permission) {
                $permission = self::validateDeclaration($permission, $module->name, $module->system);

                if (isset($permissions[$permission['code']])) {
                    throw new \RuntimeException("Duplicate permission code: {$permission['code']}");
                }

                $permissions[$permission['code']] = $permission;
            }
        }

        uasort($permissions, static fn (array $left, array $right): int => [
            $left['sort_order'],
            $left['code'],
        ] <=> [
            $right['sort_order'],
            $right['code'],
        ]);

        $this->permissions = $permissions;

        return $permissions;
    }

    public function refresh(): void
    {
        $this->permissions = null;
    }

    /** @return list<string> */
    public function declaredModuleCodes(string $name, bool $installed = true, ?string $digest = null): array
    {
        $digest = $installed ? ($this->installations->records()[$name]['artifact_digest'] ?? null) : $digest;
        $module = $installed && $digest === null ? null : $this->modules->verified($name, $digest);
        $declarations = $module?->metadata['permissions'] ?? [];
        if ($module === null || $module->system || !is_array($declarations)) {
            throw new HttpException(422, 'The optional module definition is unavailable.');
        }

        $codes = [];
        foreach ($declarations as $permission) {
            $code = self::validateDeclaration($permission, $module->name, false)['code'];
            if (in_array($code, $codes, true)) {
                throw new \RuntimeException("Duplicate permission code: {$code}");
            }
            $codes[] = $code;
        }

        return $codes;
    }

    public function hasReservedNamespace(string $namespace): bool
    {
        return isset(self::OWNERS[$namespace]);
    }

    public function hasAdmittedVersion(string $name): bool
    {
        $record = $this->installations->records()[$name] ?? null;
        $digest = $record['artifact_digest'] ?? null;
        $module = $digest === null ? null : $this->modules->verified($name, $digest);

        return $module !== null && $record['installed_version'] === $module->version && $record['pending_operation'] === null;
    }

    public function has(string $code): bool
    {
        return isset($this->catalog()[$code]);
    }

    public function isDelegable(string $code): bool
    {
        return ($this->catalog()[$code]['delegation'] ?? null) === 'delegable';
    }

    /** @return array{code: string, name: string, category: string, sort_order: int, delegation: 'delegable'|'restricted'} */
    public static function validateDeclaration(mixed $permission, string $module, bool $system): array
    {
        if (!is_array($permission)) {
            throw new \RuntimeException("Permission declaration must be an array: {$module}");
        }

        $code = $permission['code'] ?? null;
        $name = $permission['name'] ?? null;
        $category = $permission['category'] ?? null;
        $sortOrder = $permission['sort_order'] ?? 0;
        $delegation = $permission['delegation'] ?? 'restricted';

        if (!is_string($code) || strlen($code) > 120 || preg_match('/\A[a-z][a-z0-9_.-]*\z/', $code) !== 1) {
            throw new \RuntimeException("Invalid permission code in module: {$module}");
        }
        if (!is_string($name) || $name === '' || !is_string($category) || $category === '') {
            throw new \RuntimeException("Permission requires name and category: {$module}");
        }
        if (!is_int($sortOrder)) {
            throw new \RuntimeException("Permission sort order must be an integer: {$module}");
        }

        if ($delegation !== 'delegable' && $delegation !== 'restricted') {
            throw new \RuntimeException("Invalid permission delegation in module: {$module}");
        }
        $prefix = explode('.', $code, 2)[0];
        if ((isset(self::OWNERS[$prefix]) && self::OWNERS[$prefix] !== $module)
            || (!$system && !str_starts_with($code, ModuleDefinition::permissionNamespace($module) . '.'))
        ) {
            throw new \RuntimeException("Reserved permission namespace: {$prefix}");
        }

        return ['code' => $code, 'name' => $name, 'category' => $category, 'sort_order' => $sortOrder, 'delegation' => $delegation];
    }
}
