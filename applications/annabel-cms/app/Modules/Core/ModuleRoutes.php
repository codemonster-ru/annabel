<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Modules\Admin\Middleware\RequirePermission;
use Codemonster\Cms\Support\Installation\Middleware\RequireInstalled;
use Codemonster\Http\Request;
use Codemonster\Router\Router;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;

/** @internal Declarative routes share the Framework router and request pipeline. */
final readonly class ModuleRoutes
{
    public function __construct(private Router $router)
    {
    }

    /**
     * @param array<string, array<string, mixed>> $permissions
     * @return array<string, array<string, mixed>>
     */
    public static function read(mixed $value, string $id, string $root, string $namespace, array $permissions): array
    {
        if (!is_array($value) || count($value) > 32) {
            throw new RuntimeException('invalid_module_routes');
        }
        $routes = $paths = [];
        $stem = ModuleDefinition::permissionNamespace($id);
        foreach ($value as $item) {
            $surface = $item->surface ?? null;
            $keys = match ($surface) {
                'public' => ['class', 'action'],
                'admin' => ['permission'],
                'api' => ['class', 'action', 'permission'],
                default => throw new RuntimeException('invalid_module_route_surface'),
            };
            $route = ModuleManifestV2::shape($item, ['surface', 'method', 'path', 'name', ...$keys]);
            $path = $route['path'];
            $name = $route['name'];
            $method = $route['method'];
            if (!is_string($path) || !preg_match('~\A(?:/[a-z0-9][a-z0-9_-]*)*\z~D', $path)
                || !is_string($name) || !self::validName($name, $stem) || isset($routes[$name])
                || ($method !== 'GET' && ($surface !== 'api' || $method !== 'POST'))
                || isset($paths[$method . ' ' . $path])
                || ($surface === 'api' && !str_starts_with($path, '/api/'))
                || ($surface === 'admin' && $path !== '/admin')
                || ($surface === 'public' && preg_match('~\A/(?:admin|api)(?:/|\z)~D', $path))
                || (isset($route['permission']) && (!is_string($route['permission']) || !isset($permissions[$route['permission']])))
            ) {
                throw new RuntimeException('invalid_or_duplicate_module_route');
            }
            if (isset($route['class'])) {
                if (!is_string($route['action']) || !preg_match('/\A[a-z][A-Za-z0-9_]*\z/D', $route['action'])) {
                    throw new RuntimeException('invalid_module_action');
                }
                ModuleManifestV2::entry($root, $namespace, $route['class']);
            }
            $routes[$name] = $route;
            $paths[$method . ' ' . $path] = true;
        }

        return $routes;
    }

    public static function validName(string $name, string $stem): bool
    {
        return strlen($name) <= 120 && str_starts_with($name, $stem . '.')
            && preg_match('/\A[a-z][a-z0-9_.-]*\z/D', substr($name, strlen($stem) + 1)) === 1;
    }

    /** @param array<string, mixed> $route */
    public function conflictsWithSystem(ModuleDefinition $module, array $route): bool
    {
        $path = ModuleDefinition::routePrefix($module->name) . $route['path'];
        if ($this->router->dispatch($route['method'], $path) !== null) {
            return true;
        }
        foreach ($this->router->routes() as $existing) {
            if ($existing->getName() === $route['name']) {
                return true;
            }
        }

        return false;
    }

    public function register(ModuleDefinition $module): void
    {
        foreach ($module->metadata['server_routes'] ?? [] as $route) {
            $path = ModuleDefinition::routePrefix($module->name) . $route['path'];
            $handler = ($route['surface'] ?? null) === 'admin'
                ? [ModuleSettingsScreen::class, 'show'] : [$route['class'], $route['action']];
            if ($module->schemaVersion === 2 && isset($route['class'])) {
                $this->validateAction($route['class'], $route['action']);
            }
            $registered = $this->router->add($route['method'], $path, $handler)->name($route['name']);
            if ($module->schemaVersion === 2) {
                $registered->middleware(ModuleRequestScope::class, $module->name . ':' . $route['name']);
            }
            $registered->middleware(RequireInstalled::class);
            if (isset($route['permission'])) {
                $registered->middleware(RequirePermission::class, $route['permission']);
            }
            if (($route['surface'] ?? null) === 'api') {
                $registered->middleware(ModuleApi::class);
            }
        }
    }

    private function validateAction(string $class, string $action): void
    {
        if (!class_exists($class) || !method_exists($class, $action)) {
            throw new RuntimeException('invalid_module_action');
        }
        $method = new ReflectionMethod($class, $action);
        $parameters = $method->getParameters();
        $parameter = $parameters[0] ?? null;
        $type = $parameter?->getType();
        if (!$method->isPublic() || $method->isStatic() || !(new \ReflectionClass($class))->isInstantiable()
            || count($parameters) > 1 || ($parameters !== [] && (!$type instanceof ReflectionNamedType
                || $type->getName() !== Request::class || $parameter->isPassedByReference() || $parameter->isVariadic()))
        ) {
            throw new RuntimeException('invalid_module_action');
        }
    }
}
