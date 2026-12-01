<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Support\Themes\ThemeRegistry;
use Codemonster\Ui\Assets\AssetManifest as UiManifest;
use Codemonster\Ui\Assets\AssetPublisher as UiPublisher;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class AssetPublisher
{
    public function __construct(private readonly string $release, private readonly AssetStore $store)
    {
    }

    /**
     * @param list<ModuleDefinition> $modules
     * @param array<string,array<string,mixed>> $themes
     */
    public function publish(array $modules = [], array $themes = []): string
    {
        return $this->store->publish(function (string $stage) use ($modules, $themes): array {
            $public = $stage . '/public';
            self::directory($public);
            $files = $entries = [];
            $core = $this->release . '/public';
            $this->copy($core, 'css/pages.css', $public, 'core/pages.css', $files);
            $this->copy($core, 'favicon.svg', $public, 'core/favicon.svg', $files);
            $this->copy($this->release . '/resources/assets', 'forms.mjs', $public, 'core/forms.mjs', $files);
            $this->copy($this->release . '/resources/assets', 'components.css', $public, 'core/components.css', $files);
            $this->copy($this->release . '/resources/assets', 'disclosure.mjs', $public, 'core/disclosure.mjs', $files);
            $coreDigest = hash('sha256', AssetRules::encode($files));
            $this->declare($entries, $files, AssetScope::Public, 'core/pages:styles', 'core/pages.css', 'stylesheet', '1', $coreDigest, ['ui/codemonster:styles']);
            $this->declare($entries, $files, AssetScope::Public, 'core/pages:icon', 'core/favicon.svg', 'icon', '1', $coreDigest);
            $this->declare($entries, $files, AssetScope::Public, 'core/pages:forms', 'core/forms.mjs', 'module-script', '1', $coreDigest, ['core/pages:styles']);
            $this->declare($entries, $files, AssetScope::Public, 'core/pages:components', 'core/components.css', 'stylesheet', '1', $coreDigest, ['ui/codemonster:styles']);
            $this->declare($entries, $files, AssetScope::Public, 'core/pages:disclosure', 'core/disclosure.mjs', 'module-script', '1', $coreDigest, ['core/pages:components']);
            $this->publishUi($public, $files, $entries);
            $this->publishVite(AssetScope::Admin, 'resources/images/codemonster-icon.svg', $public, $files, $entries);
            $this->publishVite(AssetScope::Setup, 'resources/images/setup-brand.svg', $public, $files, $entries);
            foreach ($modules as $definition) {
                if ($definition->assets !== []) {
                    $this->publishModule($definition, $public, $files, $entries);
                }
            }
            $registry = new ThemeRegistry($this->release);
            foreach ($themes as $theme) {
                if ($theme['assets'] !== null) {
                    $this->publishTheme($registry->root($theme), $theme, $public, $files, $entries);
                }
            }
            ksort($files, SORT_STRING);
            ksort($entries, SORT_STRING);

            return ['files' => $files, 'entries' => array_values($entries)];
        }, $themes);
    }

    /**
     * @param array<string,mixed> $theme
     * @param array<string,array{sha256:string,mime:string,size:int}> $files
     * @param array<string,array<string,mixed>> $entries
     */
    private function publishTheme(string $root, array $theme, string $public, array &$files, array &$entries): void
    {
        $manifest = $theme['assets'];
        $source = ArtifactIntegrity::path($root, $manifest['base'], true);
        $prefix = 'themes/' . $theme['id'] . '/';
        foreach ($manifest['files'] as $relative => $expected) {
            $path = $prefix . $relative;
            $this->copy($source, $relative, $public, $path, $files);
            if ($files[$path]['sha256'] !== $expected['sha256'] || $files[$path]['mime'] !== $expected['mime']) {
                throw new AssetFailure('asset_theme_integrity');
            }
        }
        foreach ($manifest['entries'] as $entry) {
            $this->declare(
                $entries,
                $files,
                AssetScope::Public,
                'theme/' . $theme['id'] . ':' . $entry['name'],
                $prefix . $entry['file'],
                $entry['kind'],
                $theme['version'],
                $theme['digest'],
                $entry['requires'],
                $entry['versions'],
                $entry['media'] ?? null,
                AssetRules::UI_COHORT,
            );
        }
    }

    /**
     * @param array<string, array{sha256: string, mime: string, size: int}> $files
     * @param array<string, array<string, mixed>> $entries
     */
    private function publishUi(string $public, array &$files, array &$entries): void
    {
        $manifest = UiManifest::packaged();
        (new UiPublisher($manifest))->publish($public . '/ui');
        $artifacts = $manifest->artifacts();
        $digest = hash('sha256', AssetRules::encode($artifacts));
        foreach ($artifacts as $artifact) {
            $path = 'ui/' . $artifact['path'];
            $metadata = $this->addFile($files, $public, $path);
            if ($artifact['sha256'] !== $metadata['sha256'] || $artifact['mediaType'] !== $metadata['mime']) {
                throw new AssetFailure('asset_ui_integrity ' . $path);
            }
        }
        foreach ([
            ['tokens', 'css/tokens/tokens.css', 'stylesheet', []],
            ['styles', 'css/css/styles.css', 'stylesheet', ['ui/codemonster:tokens']],
            ['fonts', 'css/css/fonts.css', 'stylesheet', ['ui/codemonster:tokens']],
            ['utilities', 'css/utilities/utilities.css', 'stylesheet', ['ui/codemonster:tokens']],
        ] as [$name, $path, $kind, $requires]) {
            $this->declare(
                $entries,
                $files,
                AssetScope::Public,
                'ui/codemonster:' . $name,
                'ui/' . $path,
                $kind,
                '2.0.0',
                $digest,
                $requires,
                cohort: AssetRules::UI_COHORT,
            );
        }
    }

    /**
     * @param array<string, array{sha256: string, mime: string, size: int}> $files
     * @param array<string, array<string, mixed>> $entries
     */
    private function publishVite(AssetScope $scope, string $favicon, string $public, array &$files, array &$entries): void
    {
        $section = $scope->value;
        $source = $this->release . '/public/' . $section . '/assets';
        $manifest = new ViteAssetManifest($source, '/' . $section . '/assets', 'resources/js/main.js', $favicon);
        $bundle = $manifest->inventory('asset_vite_missing ' . $section, 'asset_vite_invalid ' . $section);
        $ownFiles = [];
        foreach ($bundle['files'] as $file) {
            $target = $section . '/' . $file;
            $this->copy($source, $file, $public, $target, $files);
            $ownFiles[$file] = $files[$target];
        }
        $onDisk = self::allFiles($source);
        if (array_diff($onDisk, [...$bundle['files'], '.vite/manifest.json'])) {
            throw new AssetFailure('asset_vite_unlisted ' . $section);
        }
        ksort($ownFiles, SORT_STRING);
        $digest = hash('sha256', AssetRules::encode($ownFiles));
        $owner = 'system/' . $section;
        $styles = [];
        foreach ($bundle['styles'] as $i => $file) {
            $id = $owner . ':style-' . ($i + 1);
            $this->declare($entries, $files, $scope, $id, $section . '/' . $file, 'stylesheet', '1', $digest);
            $styles[] = $id;
        }
        if ($bundle['favicon'] !== null) {
            $id = $owner . ':icon';
            $this->declare($entries, $files, $scope, $id, $section . '/' . $bundle['favicon'], 'icon', '1', $digest);
            $styles[] = $id;
        }
        $this->declare($entries, $files, $scope, $owner . ':entry', $section . '/' . $bundle['script'], 'module-script', '1', $digest, $styles);
    }

    /**
     * @param array<string, array{sha256: string, mime: string, size: int}> $files
     * @param array<string, array<string, mixed>> $entries
     */
    private function publishModule(ModuleDefinition $module, string $public, array &$files, array &$entries): void
    {
        if ($module->system || $module->digest === null || !hash_equals($module->digest, ArtifactIntegrity::moduleDigest($module->path, $module->schemaVersion))) {
            throw new AssetFailure('asset_owner_invalid ' . $module->name);
        }
        $descriptor = $module->assets['manifest'] ?? null;
        if (!is_string($descriptor)) {
            throw new AssetFailure('asset_module_descriptor_invalid');
        }
        $manifest = ModuleManifest::json(ArtifactIntegrity::path($module->path, $descriptor));
        $declaredFiles = $manifest['files'] ?? null;
        $declaredEntries = $manifest['entries'] ?? null;
        if (($manifest['schema_version'] ?? null) !== 1 || array_diff(array_keys($manifest), ['schema_version', 'files', 'entries'])
            || !is_array($declaredFiles) || !is_array($declaredEntries) || !array_is_list($declaredEntries)
            || $declaredFiles === [] || count($declaredFiles) > 512 || count($declaredEntries) > 128) {
            throw new AssetFailure('asset_module_descriptor_invalid ' . $module->name);
        }
        $owner = 'module/' . strtolower($module->name);
        $prefix = 'modules/' . strtolower($module->name) . '/';
        $source = dirname(ArtifactIntegrity::path($module->path, $descriptor));
        foreach ($declaredFiles as $file => $expected) {
            if (!is_string($file) || !is_array($expected) || !AssetRules::validDigest($expected['sha256'] ?? null)
                || AssetRules::mime($file) !== ($expected['mime'] ?? null)) {
                throw new AssetFailure('asset_module_file_invalid ' . $module->name);
            }
            $this->copy($source, $file, $public, $prefix . $file, $files);
            if ($expected['sha256'] !== $files[$prefix . $file]['sha256']) {
                throw new AssetFailure('asset_module_integrity ' . $module->name);
            }
        }
        $onDisk = self::allFiles($source);
        if (array_diff($onDisk, [...array_keys($declaredFiles), basename($descriptor)])) {
            throw new AssetFailure('asset_module_file_unlisted ' . $module->name);
        }
        foreach ($declaredEntries as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry), ['name', 'file', 'kind', 'requires', 'versions', 'media'])
                || !is_string($entry['name'] ?? null) || !is_string($entry['file'] ?? null) || !isset($declaredFiles[$entry['file']])
                || !is_string($entry['kind'] ?? null) || !is_array($entry['requires'] ?? null)
                || !is_array($entry['versions'] ?? [])) {
                throw new AssetFailure('asset_module_entry_invalid ' . $module->name);
            }
            foreach ($entry['requires'] as $dependency) {
                if (!is_string($dependency) || (!str_starts_with($dependency, $owner . ':')
                    && !in_array($dependency, ['ui/codemonster:tokens', 'ui/codemonster:styles', 'ui/codemonster:fonts', 'ui/codemonster:utilities'], true))) {
                    throw new AssetFailure('asset_module_dependency_forbidden ' . $module->name);
                }
            }
            $this->declare(
                $entries,
                $files,
                AssetScope::Public,
                $owner . ':' . $entry['name'],
                $prefix . $entry['file'],
                $entry['kind'],
                $module->version,
                $module->digest,
                $entry['requires'],
                $entry['versions'] ?? [],
                $entry['media'] ?? null,
            );
        }
    }

    /**
     * @param array<string, array<string, mixed>> $entries
     * @param array<string, array{sha256: string, mime: string, size: int}> $files
     * @param array<mixed> $requires
     * @param array<mixed> $versions
     */
    private function declare(
        array &$entries,
        array $files,
        AssetScope $scope,
        string $id,
        string $path,
        string $kind,
        string $version,
        string $artifact,
        array $requires = [],
        array $versions = [],
        mixed $media = null,
        ?string $cohort = null,
    ): void {
        if (isset($entries[$id])) {
            throw new AssetFailure('asset_id_duplicate ' . $id);
        }
        $file = $files[$path] ?? throw new AssetFailure('asset_missing ' . $id);
        $record = [
            'id' => $id, 'owner' => strstr($id, ':', true), 'version' => $version, 'artifact' => $artifact,
            'path' => $path, 'mime' => $file['mime'], 'sha256' => $file['sha256'], 'kind' => $kind,
            'scope' => $scope->value, 'requires' => $requires, 'versions' => $versions, 'media' => $media, 'cohort' => $cohort,
        ];
        AssetEntry::read($record, $scope);
        $entries[$id] = $record;
    }

    /** @param array<string, array{sha256: string, mime: string, size: int}> $files */
    private function copy(string $source, string $relative, string $public, string $target, array &$files): void
    {
        $original = AssetRules::inspect($source, $relative);
        $destination = $public . '/' . $target;
        self::directory(dirname($destination));
        if (!copy(ArtifactIntegrity::path($source, $relative), $destination)) {
            throw new AssetFailure('asset_copy_failed ' . $relative);
        }
        if ($this->addFile($files, $public, $target) !== $original) {
            throw new AssetFailure('asset_copy_corrupted ' . $relative);
        }
    }

    /**
     * @param array<string, array{sha256: string, mime: string, size: int}> $files
     *
     * @return array{sha256: string, mime: string, size: int}
     */
    private function addFile(array &$files, string $root, string $path): array
    {
        foreach ($files as $name => $_) {
            if (strtolower($name) === strtolower($path)) {
                throw new AssetFailure('asset_path_collision ' . $path);
            }
        }

        return $files[$path] = AssetRules::inspect($root, $path);
    }

    /** @return list<string> */
    public static function allFiles(string $root): array
    {
        $result = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile()) || count($result) >= 4096) {
                throw new AssetFailure('asset_tree_invalid');
            }
            if ($entry->isFile()) {
                $result[] = substr($entry->getPathname(), strlen($root) + 1);
            }
        }
        sort($result, SORT_STRING);

        return $result;
    }

    public static function directory(string $path): void
    {
        if ((!is_dir($path) && !mkdir($path, 0755, true)) || is_link($path)) {
            throw new AssetFailure('asset_directory_unavailable');
        }
    }
}
