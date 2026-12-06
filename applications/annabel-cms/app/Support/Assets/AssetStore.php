<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Themes\ThemeMetadata;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Themes\ThemeRegistry;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

final class AssetStore
{
    public function __construct(
        private readonly string $root,
        private readonly ?ModuleOperationLock $operationLock = null,
        private readonly ?string $release = null,
    ) {
        if (!str_starts_with($root, '/') || realpath($root) !== $root || !is_dir($root) || $root === '/') {
            throw new AssetFailure('asset_store_invalid');
        }
    }

    public function catalogue(string $generation, AssetScope $scope): AssetCatalogue
    {
        return AssetCatalogue::read($this->root, $generation, $scope);
    }

    /**
     * @param callable(string): array{files: array<string, array{sha256: string, mime: string, size: int}>, entries: list<array<string, mixed>>} $build
     * @param array<string,array<string,mixed>> $themes
     */
    public function publish(callable $build, array $themes = []): string
    {
        return $this->locked(function () use ($build, $themes): string {
            $this->provision();
            $stage = $this->root . '/staging/' . bin2hex(random_bytes(16));
            AssetPublisher::directory($stage);
            try {
                $body = ['schema' => AssetRules::SCHEMA, 'policy' => AssetRules::POLICY] + $build($stage);
                $snapshot = null;
                if ($themes !== []) {
                    $index = ['schemaVersion' => 1, 'themes' => $themes];
                    $indexBytes = AssetRules::encode($index);
                    if (strlen($indexBytes) > ThemeRegistry::INDEX_LIMIT) {
                        throw new AssetFailure('asset_theme_registry_limit');
                    }
                    self::write($stage . '/themes.json', $index);
                    $snapshot = hash('sha256', $indexBytes);
                    $body['policy'] = AssetRules::THEME_POLICY;
                    $body['theme_registry'] = $snapshot;
                }
                $encoded = AssetRules::encode($body);
                if (strlen($encoded) > AssetRules::MAX_CATALOGUE - 100) {
                    throw new AssetFailure('asset_catalogue_limit');
                }
                $generation = hash('sha256', $encoded);
                self::write($stage . '/catalogue.json', $body + ['digest' => $generation]);
                foreach (AssetScope::cases() as $scope) {
                    $slice = self::slice($body['entries'], $generation, $scope, $snapshot);
                    $catalogue = AssetCatalogue::load($slice, $generation, $scope);
                    $collector = new AssetCollector($catalogue, publishing: true);
                    $collector->require(...array_keys($catalogue->entries));
                    $collector->freeze();
                    self::write($stage . '/' . $scope->value . '.json', $slice);
                }
                $this->verifyDirectory($stage, $generation);
                $this->authorizePublication($body['entries'], $themes, $this->state()['active'], 'install');
                $destination = $this->root . '/generations/' . $generation;
                if (is_dir($this->root . '/withdrawn/' . $generation)) {
                    throw new AssetFailure('asset_generation_withdrawn');
                }
                if (file_exists($destination) || is_link($destination)) {
                    $this->verify($generation);

                    return $generation;
                }
                if (!rename($stage, $destination)) {
                    throw new AssetFailure('asset_publication_atomic_failure');
                }

                return $generation;
            } finally {
                if (is_dir($stage)) {
                    self::remove($stage);
                }
            }
        });
    }

    /** @return array<string, mixed> */
    public function verify(string $generation): array
    {
        return $this->verifyDirectory($this->generation($generation), $generation);
    }

    /** @return array<string,mixed> */
    public function verifyActive(string $generation): array
    {
        $metadata = $this->verify($generation);
        $ready = AssetRules::read(ArtifactIntegrity::path($this->generation($generation), 'ready'), 1024);
        if ($ready !== ['generation' => $generation] || $this->state()['active'] !== $generation) {
            throw new AssetFailure('asset_activation_incomplete');
        }

        return $metadata;
    }

    /** @return array<string, mixed> */
    public function check(string $generation): array
    {
        return $this->locked(function () use ($generation): array {
            $directory = $this->generation($generation);
            try {
                return $this->verifyDirectory($directory, $generation);
            } catch (Throwable $failure) {
                if (file_exists($directory . '/ready')) {
                    unlink($directory . '/ready');
                }

                throw $failure;
            }
        });
    }

    public function activate(string $generation, string $origin, ?string $caFile = null, int $staticMaxAge = 31536000): void
    {
        $this->locked(function () use ($generation, $origin, $caFile, $staticMaxAge): void {
            $meta = $this->verify($generation);
            AssetHttpVerifier::verify($origin, $generation, $meta['files'], $caFile, $staticMaxAge);
            $state = $this->state();
            $this->authorizePublication($meta['entries'], $this->themes($generation, $meta), $state['active'], 'activate');
            $now = time();
            if (is_string($state['active'] ?? null)) {
                $state['last_served'][$state['active']] = $now;
            }
            $state['active'] = $generation;
            $state['last_served'][$generation] = $now;
            self::write($this->generation($generation) . '/ready', ['generation' => $generation]);
            self::write($this->root . '/state.json', $state);
        });
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param array<string,array<string,mixed>> $themes
     */
    private function authorizePublication(array $entries, array $themes, ?string $active, string $right): void
    {
        $targets = self::extensionTargets($entries, $themes);
        if ($targets === []) {
            return;
        }
        if ($this->release === null || $this->operationLock === null || !$this->operationLock->exclusive
            || !$this->operationLock->hasInstallationFence()
        ) {
            throw new AssetFailure('extension_writer_fence_unavailable');
        }
        if ($active !== null) {
            $verified = $this->verifyActive($active);
            $targets = array_diff_key($targets, self::extensionTargets($verified['entries'], $this->themes($active, $verified)));
        }
        foreach ($targets as [$kind, $id, $version, $digest]) {
            ParticipationContext::observe($this->release, $kind, $id, $version, $digest, right: $right);
        }
    }

    /** @param array<string,mixed> $metadata
     * @return array<string,array<string,mixed>>
     */
    private function themes(string $generation, array $metadata): array
    {
        return isset($metadata['theme_registry'])
            ? ThemeRegistry::readSnapshot($this->generation($generation), $metadata['theme_registry']) : [];
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param array<string,array<string,mixed>> $themes
     * @return array<string,array{string,string,string,string}>
     */
    private static function extensionTargets(array $entries, array $themes): array
    {
        $targets = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry['owner'], 'module/')) {
                $id = substr($entry['owner'], 7);
                $key = $entry['owner'] . '@' . $entry['version'] . '/' . $entry['artifact'];
                $targets[$key] = ['module', $id, $entry['version'], $entry['artifact']];
            }
        }
        foreach ($themes as $id => $theme) {
            if ($id !== ThemeMetadata::SYSTEM) {
                $targets['theme/' . $id . '@' . $theme['version'] . '/' . $theme['digest']] = ['theme', $id, $theme['version'], $theme['digest']];
            }
        }

        return $targets;
    }

    /** @return array{generation: string, reasons: list<string>, retired: bool} */
    public function retire(
        string $generation,
        ?string $archive,
        bool $apply,
        int $keepSeconds,
        int $minimum = 2,
        ?string $deployed = null,
    ): array {
        return $this->locked(function () use ($generation, $archive, $apply, $keepSeconds, $minimum, $deployed): array {
            $directory = $this->generation($generation);
            $state = $this->state();
            $reasons = [];
            if (($state['active'] ?? null) === $generation) {
                $reasons[] = 'active_generation';
            }
            if ($deployed === $generation) {
                $reasons[] = 'deployment_pinned_generation';
            }
            if (count(glob($this->root . '/generations/*', GLOB_ONLYDIR) ?: []) <= $minimum) {
                $reasons[] = 'minimum_retained_generations';
            }
            $last = $state['last_served'][$generation] ?? null;
            if (!is_int($last) || time() - $last < $keepSeconds) {
                $reasons[] = 'retention_window';
            }
            if ($archive === null || realpath($archive) !== $archive || str_starts_with($archive . '/', $this->root . '/')) {
                $reasons[] = 'independent_archive_required';
            } else {
                try {
                    $this->verifyDirectory($archive, $generation);
                } catch (Throwable) {
                    $reasons[] = 'archive_verification_failed';
                }
            }
            if ($apply && $reasons === []) {
                $retired = $this->root . '/staging/retired-' . bin2hex(random_bytes(16));
                if (!rename($directory, $retired)) {
                    throw new AssetFailure('asset_retire_atomic_failure');
                }
                self::remove($retired);
            }

            return ['generation' => $generation, 'reasons' => $reasons, 'retired' => $apply && $reasons === []];
        });
    }

    public function restore(string $generation, string $archive): void
    {
        $this->locked(function () use ($generation, $archive): void {
            $this->provision();
            if (!AssetRules::validDigest($generation) || realpath($archive) !== $archive
                || is_dir($this->root . '/withdrawn/' . $generation)) {
                throw new AssetFailure('asset_restore_invalid');
            }
            $this->verifyDirectory($archive, $generation);
            $destination = $this->root . '/generations/' . $generation;
            if (file_exists($destination) || is_link($destination)) {
                $this->verify($generation);

                return;
            }
            $stage = $this->root . '/staging/restore-' . bin2hex(random_bytes(16));
            AssetPublisher::directory($stage);
            try {
                foreach (AssetPublisher::allFiles($archive) as $relative) {
                    if ($relative === 'ready') {
                        continue;
                    }
                    $target = $stage . '/' . $relative;
                    AssetPublisher::directory(dirname($target));
                    if (!copy(ArtifactIntegrity::path($archive, $relative), $target)) {
                        throw new AssetFailure('asset_restore_copy_failed');
                    }
                }
                $this->verifyDirectory($stage, $generation);
                if (!rename($stage, $destination)) {
                    throw new AssetFailure('asset_restore_atomic_failure');
                }
            } finally {
                if (is_dir($stage)) {
                    self::remove($stage);
                }
            }
        });
    }

    public function withdraw(string $generation): void
    {
        $this->locked(function () use ($generation): void {
            $directory = $this->generation($generation);
            if (!rename($directory, $this->root . '/withdrawn/' . $generation)) {
                throw new AssetFailure('asset_withdraw_atomic_failure');
            }
        });
    }

    /** @return array<string, mixed> */
    private function verifyDirectory(string $directory, string $generation): array
    {
        $data = AssetRules::read(ArtifactIntegrity::path($directory, 'catalogue.json'));
        $digest = $data['digest'] ?? null;
        unset($data['digest']);
        $policy = $data['policy'] ?? null;
        $snapshot = $data['theme_registry'] ?? null;
        if ($generation !== $digest || !hash_equals($generation, hash('sha256', AssetRules::encode($data)))
            || ($data['schema'] ?? null) !== AssetRules::SCHEMA
            || !in_array($policy, [AssetRules::POLICY, AssetRules::THEME_POLICY], true)
            || ($policy === AssetRules::THEME_POLICY ? !AssetRules::validDigest($snapshot) : array_key_exists('theme_registry', $data))
            || !is_array($data['files'] ?? null) || !is_array($data['entries'] ?? null)
            || !array_is_list($data['entries'])) {
            throw new AssetFailure('asset_catalogue_invalid');
        }
        if ($snapshot !== null) {
            ThemeRegistry::readSnapshot($directory, $snapshot);
        }
        $public = ArtifactIntegrity::path($directory, 'public', true);
        if (AssetPublisher::allFiles($public) !== array_keys($data['files'])) {
            throw new AssetFailure('asset_file_inventory_mismatch');
        }
        foreach ($data['files'] as $path => $metadata) {
            if (!is_string($path) || AssetRules::inspect($public, $path) !== $metadata) {
                throw new AssetFailure('asset_file_integrity ' . $path);
            }
        }
        foreach (AssetScope::cases() as $scope) {
            $expected = self::slice($data['entries'], $generation, $scope, $snapshot);
            $actual = AssetRules::read(ArtifactIntegrity::path($directory, $scope->value . '.json'));
            if ($actual !== $expected) {
                throw new AssetFailure('asset_scope_slice_mismatch ' . $scope->value);
            }
        }

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $entries
     *
     * @return array<string, mixed>
     */
    private static function slice(array $entries, string $generation, AssetScope $scope, ?string $snapshot): array
    {
        return AssetCatalogue::slice($generation, $scope, array_values(array_filter(
            $entries,
            static fn (array $entry): bool => ($entry['scope'] ?? null) === $scope->value,
        )), $snapshot);
    }

    private function generation(string $generation): string
    {
        if (!AssetRules::validDigest($generation)) {
            throw new AssetFailure('asset_generation_invalid');
        }

        return ArtifactIntegrity::path($this->root, 'generations/' . $generation, true);
    }

    private function provision(): void
    {
        foreach (['generations', 'staging', 'withdrawn'] as $name) {
            AssetPublisher::directory($this->root . '/' . $name);
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function locked(callable $operation): mixed
    {
        $lock = $this->root . '/operator.lock';
        if (is_link($lock)) {
            throw new AssetFailure('asset_lock_unsafe');
        }
        $handle = fopen($lock, 'c');
        if ($handle === false) {
            throw new AssetFailure('asset_lock_unavailable');
        }
        try {
            $metadata = fstat($handle);
            if ($metadata === false || ($metadata['mode'] & 0170000) !== 0100000
                || $metadata['nlink'] !== 1 || !flock($handle, LOCK_EX)) {
                throw new AssetFailure('asset_lock_unsafe');
            }

            return $operation();
        } finally {
            fclose($handle);
        }
    }

    /** @return array{active: string|null, last_served: array<string, int>} */
    private function state(): array
    {
        if (!file_exists($this->root . '/state.json')) {
            return ['active' => null, 'last_served' => []];
        }
        $data = AssetRules::read(ArtifactIntegrity::path($this->root, 'state.json'));
        if (!is_string($data['active'] ?? null) || !AssetRules::validDigest($data['active']) || !is_array($data['last_served'] ?? null)) {
            throw new AssetFailure('asset_operator_state_invalid');
        }
        foreach ($data['last_served'] as $id => $timestamp) {
            if (!AssetRules::validDigest($id) || !is_int($timestamp) || $timestamp < 1) {
                throw new AssetFailure('asset_operator_state_invalid');
            }
        }

        return ['active' => $data['active'], 'last_served' => $data['last_served']];
    }

    /** @param array<mixed> $data */
    private static function write(string $path, array $data): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(12));
        $encoded = AssetRules::encode($data);
        try {
            if (file_put_contents($temporary, $encoded) !== strlen($encoded) || !chmod($temporary, 0644) || !rename($temporary, $path)) {
                throw new AssetFailure('asset_metadata_write_failed');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function remove(string $path): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
