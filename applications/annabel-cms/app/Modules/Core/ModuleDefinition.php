<?php

namespace Codemonster\Cms\Modules\Core;

final class ModuleDefinition
{
    /**
     * @param array<int, string> $dependencies
     * @param array<string, mixed> $assets
     * @param array<string, mixed> $metadata
     * @param array<string, string> $constraints
     * @param array{name: string, url?: string}|null $author
     * @param list<string> $tables
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly string $path,
        public readonly array $dependencies = [],
        public readonly ?string $provider = null,
        public readonly ?string $routes = null,
        public readonly ?string $views = null,
        public readonly ?string $migrations = null,
        public readonly ?string $seeds = null,
        public readonly array $assets = [],
        public readonly array $metadata = [],
        public readonly ?array $author = null,
        public readonly bool $system = false,
        public readonly ?string $digest = null,
        public readonly ?string $namespace = null,
        public readonly ?string $source = null,
        public readonly array $constraints = [],
        public readonly string $compatibility = '*',
        public readonly int $schemaVersion = 1,
        public readonly ?int $moduleApi = null,
        public readonly ?string $frameworkCompatibility = null,
        public readonly ?string $phpCompatibility = null,
        public readonly array $tables = [],
    ) {
    }

    public static function permissionNamespace(string $name): string
    {
        return str_replace('/', '--', strtolower($name));
    }

    public static function routePrefix(string $name): string
    {
        return '/extensions/' . strtolower($name);
    }

    public static function tableStem(string $name): string
    {
        return str_replace(['/', '-'], '_', $name);
    }

    public function resolve(?string $relativePath): ?string
    {
        if ($relativePath === null || $relativePath === '') {
            return null;
        }

        $relativePath = str_replace('\\', '/', $relativePath);

        if (str_starts_with($relativePath, '/') || preg_match('#(^|/)\.\.(/|$)#', $relativePath)) {
            throw new \RuntimeException("Module path must stay inside module [{$this->name}]: {$relativePath}");
        }

        return $this->path . '/' . ltrim($relativePath, '/');
    }
}
