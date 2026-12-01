<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Razor\RenderScope;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Assets\AssetPublisher;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;
use stdClass;

final class ThemeArtifact
{
    /** @return array<string, mixed> */
    public static function prepare(string $root, bool $system = false): array
    {
        $inventory = ArtifactIntegrity::inventory($root, 1024, 12, 67108864);
        $manifestFile = ArtifactIntegrity::path($root, 'theme.json');
        $manifest = ThemeMetadata::object(
            StrictJson::read($manifestFile, 65536, 16),
            ['schemaVersion', 'id', 'name', 'version', 'compatibility', 'templates'],
            ['description', 'author', 'license', 'requires', 'assets', 'settings', 'localization', 'previewImage'],
        );
        $id = $manifest['id'];
        if ($manifest['schemaVersion'] !== 1 || !ThemeMetadata::id($id) || !ThemeMetadata::version($manifest['version'])
            || ($system ? $id !== ThemeMetadata::SYSTEM : str_starts_with($id, 'annabel/'))
        ) {
            throw new ThemeFailure('theme_identity_invalid');
        }
        $compatible = ThemeMetadata::object($manifest['compatibility'], ['cmsThemeApi', 'uiRazor'], ['cmsVersion']);
        if (!is_int($compatible['cmsThemeApi']) || $compatible['cmsThemeApi'] < 1 || !ThemeMetadata::version($compatible['uiRazor'])) {
            throw new ThemeFailure('theme_compatibility_invalid');
        }
        if (array_key_exists('cmsVersion', $compatible)) {
            $range = ThemeMetadata::object($compatible['cmsVersion'], ['minInclusive', 'maxExclusive']);
            if (!ThemeMetadata::version($range['minInclusive']) || !ThemeMetadata::version($range['maxExclusive'])
                || version_compare($range['minInclusive'], $range['maxExclusive'], '>=')
            ) {
                throw new ThemeFailure('theme_cms_range_invalid');
            }
            $compatible['cmsVersion'] = $range;
        }
        $requires = $manifest['requires'] ?? [];
        if (!is_array($requires) || count($requires) > 8
            || count(array_filter($requires, static fn ($value): bool => is_string($value)
                && strlen($value) <= 64 && preg_match('/\A[a-z][a-z0-9.-]*\z/D', $value) === 1)) !== count($requires)
            || count(array_unique($requires)) !== count($requires)
            || (array_key_exists('requires', $manifest) && $manifest['requires'] === null)
        ) {
            throw new ThemeFailure('theme_capabilities_invalid');
        }
        $metadata = ['name' => ThemeMetadata::text($manifest['name'], 80)];
        foreach (['author' => 100, 'description' => 512, 'license' => 128] as $key => $limit) {
            if (array_key_exists($key, $manifest)) {
                $metadata[$key] = ThemeMetadata::text($manifest[$key], $limit, multiline: $key === 'description');
            }
        }
        $views = self::views($root, $manifest['templates'], $inventory);
        $settingsFile = self::descriptor($root, $manifest, 'settings', 'schema');
        $schema = ThemeSettings::schema($settingsFile);
        $localization = array_key_exists('localization', $manifest) ? ThemeTexts::load($root, $manifest['localization'])
            : ['default' => 'en', 'catalogues' => []];
        foreach ($schema as $field) {
            if (isset($field['labelKey']) && !isset($localization['catalogues'][$localization['default']][$field['labelKey']])) {
                throw new ThemeFailure('theme_setting_default_label_missing');
            }
        }
        $preview = null;
        if (array_key_exists('previewImage', $manifest)) {
            $relative = $manifest['previewImage'];
            if (!ThemeMetadata::path($relative)) {
                throw new ThemeFailure('theme_preview_image_invalid');
            }
            self::preview(ArtifactIntegrity::path($root, $relative));
            $preview = ['path' => $relative, 'sha256' => $inventory[$relative]];
        }

        return [
            'id' => $id, 'version' => $manifest['version'],
            'digest' => hash('sha256', json_encode($inventory, JSON_THROW_ON_ERROR)),
            'manifest' => $inventory['theme.json'], 'compatibility' => $compatible, 'requires' => $requires,
            'metadata' => $metadata, 'views' => $views, 'schema' => $schema,
            'schemaDigest' => hash('sha256', AssetRules::encode($schema)), 'localization' => $localization,
            'preview' => $preview, 'assets' => self::assets($root, $manifest, $id),
        ];
    }

    /** @param array<string,mixed> $theme */
    public static function compatible(array $theme, string $cmsVersion): bool
    {
        $data = $theme['compatibility'];
        $range = $data['cmsVersion'] ?? null;

        return $data['cmsThemeApi'] === ThemeMetadata::API && $data['uiRazor'] === ThemeMetadata::UI
            && !array_diff($theme['requires'], ['ui.icons', 'ui.vanilla-forms', 'content.components-v1'])
            && ($range === null || (ThemeMetadata::version($cmsVersion)
                && version_compare($cmsVersion, $range['minInclusive'], '>=') && version_compare($cmsVersion, $range['maxExclusive'], '<')));
    }

    public static function protectedPath(string $path, bool $directory): void
    {
        $uid = PHP_SAPI === 'cli' || !function_exists('posix_geteuid') ? null : posix_geteuid();
        for ($node = $path; $node !== '/'; $node = dirname($node)) {
            $stat = @lstat($node);
            $type = $directory || $node !== $path ? 0040000 : 0100000;
            if ($stat === false || ($stat['mode'] & 0170000) !== $type || ($type === 0100000 && $stat['nlink'] !== 1)
                || (PHP_SAPI !== 'cli' && (($stat['mode'] & 0022) !== 0 || is_writable($node)
                    || ($uid !== null && ($uid === 0 || $stat['uid'] === $uid))))) {
                throw new ThemeFailure('theme_protected_path_invalid');
            }
        }
    }

    /** @param array<string, mixed> $theme */
    public static function ready(string $root, array $theme): void
    {
        self::protectedPath($root, true);
        self::verify($root, 'theme.json', $theme['manifest']);
        foreach (['layout.default', 'page.content', 'error.not-found', 'page.home'] as $key) {
            if (isset($theme['views'][$key])) {
                $file = $theme['views'][$key]['path'];
                self::protectedPath(ArtifactIntegrity::path($root, $file), false);
            }
        }
    }

    public static function verify(string $root, string $relative, string $digest, bool $template = false): string
    {
        try {
            $path = ArtifactIntegrity::path($root, $relative);
            self::protectedPath($path, false);
            $valid = $template ? RenderScope::verifySource($path, $digest) : hash_equals($digest, @hash_file('sha256', $path) ?: '');
            if (!$valid) {
                throw new ThemeFailure('theme_file_integrity');
            }

            return $path;
        } catch (\RuntimeException $error) {
            throw new ThemeFailure('theme_file_unavailable', previous: $error);
        }
    }

    public static function preview(string $file): string
    {
        $size = @filesize($file);
        if ($size === false || $size < 1 || $size > 1048576) {
            throw new ThemeFailure('theme_preview_image_invalid');
        }
        $image = @getimagesize($file);
        $type = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'png' => IMAGETYPE_PNG,
            'webp' => IMAGETYPE_WEBP,
            default => 0,
        };
        if ($image === false || $image[0] < 1 || $image[0] > 1600 || $image[1] < 1 || $image[1] > 1200 || $image[2] !== $type) {
            throw new ThemeFailure('theme_preview_image_invalid');
        }

        return $type === IMAGETYPE_PNG ? 'image/png' : 'image/webp';
    }

    /**
     * @param array<string, string> $inventory
     * @return array<string, array{path:string, sha256:string}>
     */
    private static function views(string $root, mixed $configuration, array $inventory): array
    {
        $templates = ThemeMetadata::object($configuration, ['root', 'layout', 'page', 'notFound'], ['home']);
        $viewRoot = $templates['root'];
        if (!ThemeMetadata::path($viewRoot) || ($inventory[$viewRoot] ?? null) !== 'dir') {
            throw new ThemeFailure('theme_view_root_invalid');
        }
        $files = [];
        foreach ($inventory as $relative => $hash) {
            if (!ThemeMetadata::path($relative)) {
                throw new ThemeFailure('theme_path_invalid');
            }
            if ($hash === 'dir') {
                continue;
            }
            if (preg_match('/\.(?:php[0-9]?|phtml|phar|cgi|pl|sh)$/iD', $relative) === 1) {
                if (!str_starts_with($relative, $viewRoot . '/') || !str_ends_with($relative, '.razor.php')
                    || count($files) >= 256 || filesize(ArtifactIntegrity::path($root, $relative)) > 262144) {
                    throw new ThemeFailure('theme_executable_entry_invalid');
                }
                $files[$relative] = ['path' => $relative, 'sha256' => $hash];
                self::viewReferences(ArtifactIntegrity::path($root, $relative));
            }
        }
        $map = [];
        $used = [];
        foreach (['layout' => 'layout.default', 'page' => 'page.content', 'notFound' => 'error.not-found', 'home' => 'page.home'] as $key => $logical) {
            if (!array_key_exists($key, $templates)) {
                continue;
            }
            $filename = $templates[$key];
            $relative = ThemeMetadata::path($filename) ? $viewRoot . '/' . $filename : '';
            if (!isset($files[$relative]) || isset($used[$relative])) {
                throw new ThemeFailure('theme_required_template_invalid');
            }
            $used[$relative] = true;
            $map[$logical] = $files[$relative];
        }
        foreach (array_diff_key($files, $used) as $relative => $record) {
            $name = substr($relative, strlen($viewRoot) + 1, -strlen('.razor.php'));
            if (preg_match('~\Apartials(?:/' . ThemeMetadata::SEGMENT . ')+\z~D', $name) === 1) {
                $map[str_replace('/', '.', $name)] = $record;
            }
        }

        return $map;
    }

    private static function viewReferences(string $file): void
    {
        $source = file_get_contents($file);
        if ($source === false) {
            throw new ThemeFailure('theme_template_unreadable');
        }
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || $token[0] !== T_INLINE_HTML) {
                continue;
            }
            preg_match_all('/(?<!@)@(include|extends)\b/', $token[1], $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$directive, $offset]) {
                $part = substr($token[1], $offset + strlen($directive));
                $allowed = $directive === 'extends' ? 'layout\\.default' : 'partials(?:\\.' . ThemeMetadata::SEGMENT . ')+';
                if (!preg_match('~\\A\s*\\(\s*([\'\"])' . $allowed . '\\1\\s*[,)]~D', $part)) {
                    throw new ThemeFailure('theme_template_reference_invalid');
                }
            }
        }
    }

    /** @param array<string,mixed> $manifest */
    private static function descriptor(string $root, array $manifest, string $type, string $key): ?string
    {
        if (!array_key_exists($type, $manifest)) {
            return null;
        }
        $data = ThemeMetadata::object($manifest[$type], [$key]);
        if (!ThemeMetadata::path($data[$key])) {
            throw new ThemeFailure('theme_descriptor_path_invalid');
        }

        return ArtifactIntegrity::path($root, $data[$key]);
    }

    /**
     * @param array<string,mixed> $manifest
     * @return array<string,mixed>|null
     */
    private static function assets(string $root, array $manifest, string $id): ?array
    {
        $file = self::descriptor($root, $manifest, 'assets', 'manifest');
        if ($file === null) {
            return null;
        }
        $data = ThemeMetadata::object(StrictJson::read($file, 131072, 16), ['schema_version', 'files', 'entries']);
        $files = $data['files'] instanceof stdClass ? get_object_vars($data['files']) : [];
        if ($data['schema_version'] !== 1 || $files === [] || count($files) > 512
            || !is_array($data['entries']) || count($data['entries']) > 128) {
            throw new ThemeFailure('theme_asset_manifest_invalid');
        }
        $directory = dirname($file);
        if ($directory === $root) {
            throw new ThemeFailure('theme_asset_directory_required');
        }
        if (array_diff(AssetPublisher::allFiles($directory), [...array_keys($files), basename($file)])) {
            throw new ThemeFailure('theme_asset_unlisted_file');
        }
        foreach ($files as $path => $metadata) {
            $row = ThemeMetadata::object($metadata, ['sha256', 'mime']);
            if (!ThemeMetadata::path($path) || !in_array($row['mime'], ['text/css', 'text/javascript', 'image/png',
                'image/webp', 'image/jpeg', 'image/gif', 'image/x-icon', 'font/woff2'], true)
                || !AssetRules::validDigest($row['sha256']) || AssetRules::mime($path) !== $row['mime']) {
                throw new ThemeFailure('theme_asset_file_invalid');
            }
            $actual = AssetRules::inspect($directory, $path);
            if ($actual['sha256'] !== $row['sha256']) {
                throw new ThemeFailure('theme_asset_file_integrity');
            }
            $files[$path] = $row;
        }
        $entries = [];
        foreach ($data['entries'] as $raw) {
            $entry = ThemeMetadata::object($raw, ['name', 'file', 'kind', 'requires'], ['versions', 'media']);
            if (!is_string($entry['name']) || !AssetRules::validId('theme/' . $id . ':' . $entry['name'])
                || isset($entries[$entry['name']]) || !is_string($entry['file']) || !isset($files[$entry['file']])
                || !is_string($entry['kind']) || !is_array($entry['requires'])
                || (array_key_exists('versions', $entry) && !$entry['versions'] instanceof stdClass)
                || (array_key_exists('media', $entry) && !is_string($entry['media']))
            ) {
                throw new ThemeFailure('theme_asset_entry_invalid');
            }
            foreach ($entry['requires'] as $dependency) {
                if (!is_string($dependency) || (!str_starts_with($dependency, 'theme/' . $id . ':')
                    && !in_array($dependency, ['ui/codemonster:tokens', 'ui/codemonster:styles',
                        'ui/codemonster:fonts', 'ui/codemonster:utilities'], true))) {
                    throw new ThemeFailure('theme_asset_dependency_invalid');
                }
            }
            $entry['versions'] = isset($entry['versions']) ? get_object_vars($entry['versions']) : [];
            $entries[$entry['name']] = $entry;
        }

        return ['base' => substr($directory, strlen($root) + 1), 'files' => $files, 'entries' => $entries];
    }
}
