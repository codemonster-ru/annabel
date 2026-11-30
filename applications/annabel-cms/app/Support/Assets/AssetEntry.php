<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

final readonly class AssetEntry
{
    private const TYPES = [
        'stylesheet' => ['text/css'],
        'classic-script' => ['text/javascript'],
        'module-script' => ['text/javascript'],
        'icon' => ['image/svg+xml', 'image/png', 'image/x-icon'],
        'image' => ['image/svg+xml', 'image/png', 'image/gif', 'image/jpeg', 'image/webp'],
        'font' => ['font/woff2'],
        'modulepreload' => ['text/javascript'],
        'preload' => ['text/css', 'text/javascript', 'font/woff2', 'image/svg+xml', 'image/png', 'image/gif', 'image/jpeg', 'image/webp'],
    ];

    /**
     * @param list<string> $requires
     * @param array<string, string> $versions
     */
    private function __construct(
        public string $id,
        public string $owner,
        public string $version,
        public string $artifact,
        public string $path,
        public string $mime,
        public string $sha256,
        public string $kind,
        public AssetScope $scope,
        public array $requires,
        public array $versions,
        public ?string $media,
        public bool $independent,
        public ?string $cohort,
    ) {
    }

    public function isScript(): bool
    {
        return $this->kind === 'module-script' || $this->kind === 'classic-script';
    }

    /** @param array<string, mixed> $record */
    public static function read(array $record, AssetScope $scope): self
    {
        $id = $record['id'] ?? null;
        $owner = $record['owner'] ?? null;
        $version = $record['version'] ?? null;
        $artifact = $record['artifact'] ?? null;
        $path = $record['path'] ?? null;
        $sha256 = $record['sha256'] ?? null;
        $kind = $record['kind'] ?? null;
        $requires = $record['requires'] ?? null;
        $versions = $record['versions'] ?? [];
        $media = $record['media'] ?? null;
        $independent = $record['independent'] ?? false;
        $cohort = $record['cohort'] ?? null;
        if (!is_string($id) || !AssetRules::validId($id) || !is_string($owner)
            || $owner !== strstr($id, ':', true) || !is_string($version)
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.+-]{0,79}\z/D', $version) !== 1
            || !is_string($artifact) || !AssetRules::validDigest($artifact)
            || !is_string($path) || !is_string($sha256) || !AssetRules::validDigest($sha256)
            || !is_string($kind) || !isset(self::TYPES[$kind]) || ($record['scope'] ?? null) !== $scope->value
            || !is_array($requires) || !array_is_list($requires) || count($requires) > 128
            || !is_array($versions) || !is_bool($independent)
            || ((str_starts_with($owner, 'module/') || str_starts_with($owner, 'theme/')) && $scope !== AssetScope::Public)
            || ($cohort !== null && $cohort !== AssetRules::UI_COHORT)
            || (str_starts_with($owner, 'theme/') && $cohort !== AssetRules::UI_COHORT)
        ) {
            throw new AssetFailure('asset_definition_invalid');
        }
        $mime = AssetRules::mime($path);
        if ($mime !== ($record['mime'] ?? null) || !in_array($mime, self::TYPES[$kind], true)) {
            throw new AssetFailure('asset_mime_mismatch ' . $id);
        }
        if ($media !== null && ($kind !== 'stylesheet' || !is_string($media)
            || preg_match('/\A[A-Za-z0-9 ():,\/.\-]{1,120}\z/D', $media) !== 1)) {
            throw new AssetFailure('asset_attribute_invalid ' . $id);
        }
        if ($independent && ($kind !== 'classic-script' || $requires !== [])) {
            throw new AssetFailure('asset_async_dependency ' . $id);
        }
        foreach ($requires as $dependency) {
            if (!is_string($dependency) || !AssetRules::validId($dependency)) {
                throw new AssetFailure('asset_dependency_invalid ' . $id);
            }
            $dependencyOwner = strstr($dependency, ':', true);
            if ((str_starts_with($dependency, 'theme/') && $dependencyOwner !== $owner)
                || (str_starts_with($owner, 'theme/') && $dependencyOwner !== $owner
                    && !in_array($dependency, ['ui/codemonster:tokens', 'ui/codemonster:styles',
                        'ui/codemonster:fonts', 'ui/codemonster:utilities'], true))) {
                throw new AssetFailure('asset_theme_dependency_forbidden ' . $id);
            }
        }
        foreach ($versions as $dependency => $expected) {
            if (!is_string($dependency) || !in_array($dependency, $requires, true) || !is_string($expected)) {
                throw new AssetFailure('asset_dependency_version_invalid ' . $id);
            }
        }

        return new self(
            $id,
            $owner,
            $version,
            $artifact,
            $path,
            $mime,
            $sha256,
            $kind,
            $scope,
            $requires,
            $versions,
            $media,
            $independent,
            $cohort,
        );
    }
}
