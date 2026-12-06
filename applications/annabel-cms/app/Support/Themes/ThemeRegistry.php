<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Discovery\OperatorCandidate;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;

final class ThemeRegistry
{
    public const INDEX_LIMIT = 2097152;
    private const ADMISSION_LIMIT = 131072;

    public function __construct(private readonly string $release)
    {
    }

    /** @param array<string,mixed> $definition */
    public function root(array $definition): string
    {
        if ($definition['id'] === ThemeMetadata::SYSTEM) {
            return ArtifactIntegrity::path($this->release, 'resources/themes/system', true);
        }
        if (!AssetRules::validDigest($definition['digest'] ?? null)) {
            throw new ThemeFailure('theme_registry_identity_invalid');
        }

        return ArtifactIntegrity::path($this->release, 'theme-artifacts/admitted/' . $definition['digest'], true);
    }

    /** @return array<string,array<string,mixed>> */
    public static function readSnapshot(string $directory, string $digest): array
    {
        $path = ArtifactIntegrity::path($directory, 'themes.json');
        ThemeArtifact::protectedPath($path, false);
        $raw = @file_get_contents($path, length: self::INDEX_LIMIT + 1);
        if (!is_string($raw) || strlen($raw) > self::INDEX_LIMIT || !hash_equals($digest, hash('sha256', $raw))) {
            throw new ThemeFailure('theme_registry_integrity');
        }
        $data = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schemaVersion'] ?? null) !== 1 || !is_array($data['themes'] ?? null)
            || !isset($data['themes'][ThemeMetadata::SYSTEM]) || count($data['themes']) > 64) {
            throw new ThemeFailure('theme_registry_invalid');
        }
        foreach ($data['themes'] as $id => $definition) {
            if (!ThemeMetadata::id($id) || !is_array($definition) || ($definition['id'] ?? null) !== $id
                || !ThemeMetadata::version($definition['version'] ?? null) || !AssetRules::validDigest($definition['digest'] ?? null)) {
                throw new ThemeFailure('theme_registry_identity_invalid');
            }
        }

        return $data['themes'];
    }

    /** @return array<string,array<string,mixed>> */
    public function prepare(string $cmsVersion): array
    {
        $system = ThemeArtifact::prepare($this->root(['id' => ThemeMetadata::SYSTEM]), true);
        if (!ThemeArtifact::compatible($system, $cmsVersion)) {
            throw new ThemeFailure('theme_system_incompatible');
        }
        $themes = [ThemeMetadata::SYSTEM => $system];
        $base = $this->release . '/theme-artifacts';
        if (!file_exists($base) && !is_link($base)) {
            return $themes;
        }
        ThemeArtifact::protectedPath($base, true);
        foreach ($this->admissions() as $row) {
            if (!$row['current']) {
                continue;
            }
            $path = $this->root($row);
            ThemeArtifact::protectedPath($path, true);
            $definition = ThemeArtifact::prepare($path);
            if ($definition['id'] !== $row['id'] || $definition['version'] !== $row['version']
                || !hash_equals($row['digest'], $definition['digest'])) {
                throw new ThemeFailure('theme_admitted_artifact_changed');
            }
            if (isset($themes[$row['id']])) {
                throw new ThemeFailure('theme_generation_duplicate_id');
            }
            $themes[$row['id']] = $definition;
        }
        ksort($themes, SORT_STRING);

        return $themes;
    }

    /** @return list<array{id:string,version:string,digest:string,current:bool}> */
    private function admissions(): array
    {
        $path = $this->release . '/theme-artifacts/admissions.json';
        if (!file_exists($path) && !is_link($path)) {
            return [];
        }
        ThemeArtifact::protectedPath($path, false);
        $data = ThemeMetadata::object(StrictJson::read($path, self::ADMISSION_LIMIT, 8), ['schemaVersion', 'themes']);
        if ($data['schemaVersion'] !== 1 || !is_array($data['themes']) || count($data['themes']) > 256) {
            throw new ThemeFailure('theme_admission_catalog_invalid');
        }
        $rows = [];
        $ids = [];
        $versions = [];
        foreach ($data['themes'] as $candidate) {
            $row = ThemeMetadata::object($candidate, ['id', 'version', 'digest', 'current']);
            if (!ThemeMetadata::id($row['id']) || str_starts_with($row['id'], 'annabel/')
                || !ThemeMetadata::version($row['version']) || !AssetRules::validDigest($row['digest'])
                || !is_bool($row['current']) || isset($versions[$row['id']][$row['version']])
                || ($row['current'] && isset($ids[$row['id']]))) {
                throw new ThemeFailure('theme_admission_entry_invalid');
            }
            $versions[$row['id']][$row['version']] = true;
            if ($row['current']) {
                $ids[$row['id']] = true;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    public function inspect(string $handle): array
    {
        return ThemeArtifact::prepare($this->candidate($handle));
    }

    /** @return array{id:string,version:string,digest:string} */
    public function admit(string $handle, string $digest, ?ModuleOperationLock $lock = null): array
    {
        $lock ??= new ModuleOperationLock($this->release, exclusive: true);
        if (!$lock->exclusive || !$lock->hasInstallationFence()) {
            throw new ThemeFailure('extension_writer_fence_unavailable');
        }
        $lock->requireWritersOpen();
        $definition = $this->inspect($handle);
        if (!AssetRules::validDigest($digest) || !hash_equals($digest, $definition['digest'])) {
            throw new ThemeFailure('theme_expected_digest_mismatch');
        }
        ParticipationContext::observe($this->release, 'theme', $definition['id'], $definition['version'], $digest);
        $rows = $this->admissions();
        $path = $this->candidate($handle);
        $row = array_intersect_key($definition, array_flip(['id', 'version', 'digest']));
        $base = $this->release . '/theme-artifacts';
        $admitted = $base . '/admitted';
        if (!is_dir($admitted) && !mkdir($admitted, 0755)) {
            throw new ThemeFailure('theme_admission_directory_failed');
        }
        ThemeArtifact::protectedPath($admitted, true);
        foreach ($rows as $index => $existing) {
            if ($existing['id'] === $row['id'] && $existing['version'] === $row['version']) {
                if ($existing['digest'] !== $row['digest']) {
                    throw new ThemeFailure('theme_version_digest_conflict');
                }
                if (!hash_equals($digest, ArtifactIntegrity::digest($this->root($existing)))) {
                    throw new ThemeFailure('theme_admitted_artifact_changed');
                }

                if ($existing['current']) {
                    return $row;
                }
                unset($rows[$index]);
            }
        }
        $this->publishArtifact($path, $admitted, $digest);
        foreach ($rows as &$existing) {
            if ($existing['id'] === $row['id']) {
                $existing['current'] = false;
            }
        }
        unset($existing);
        $rows[] = $row + ['current' => true];
        usort($rows, static fn (array $left, array $right): int => [$left['id'], $left['version']] <=> [$right['id'], $right['version']]);
        $temp = tempnam($base, '.admission-');
        if ($temp === false) {
            throw new ThemeFailure('theme_admission_write_failed');
        }
        try {
            $data = AssetRules::encode(['schemaVersion' => 1, 'themes' => $rows]);
            if (count($rows) > 256 || count(array_filter($rows, static fn (array $item): bool => $item['current'])) > 63
                || strlen($data) > self::ADMISSION_LIMIT || file_put_contents($temp, $data) !== strlen($data)
                || !chmod($temp, 0444) || !rename($temp, $base . '/admissions.json')) {
                throw new ThemeFailure('theme_admission_write_failed');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }

        return $row;
    }

    private function candidate(string $handle): string
    {
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,119}\z/D', $handle) !== 1) {
            throw new ThemeFailure('theme_staging_handle_invalid');
        }

        $relative = OperatorCandidate::relative($handle) ?? 'candidates/' . $handle;

        return ArtifactIntegrity::path($this->release, 'theme-artifacts/' . $relative, true);
    }

    private function publishArtifact(string $source, string $admitted, string $digest): void
    {
        $destination = $admitted . '/' . $digest;
        if (is_dir($destination)) {
            ThemeArtifact::protectedPath($destination, true);
            if (!hash_equals($digest, ArtifactIntegrity::digest($destination))) {
                throw new ThemeFailure('theme_admitted_artifact_changed');
            }

            return;
        }
        $stage = $admitted . '/tmp-' . bin2hex(random_bytes(12));
        if (!mkdir($stage, 0700)) {
            throw new ThemeFailure('theme_admission_copy_failed');
        }
        $dirs = [$stage];
        $files = [];
        try {
            foreach (ArtifactIntegrity::inventory($source, 1024, 12, 67108864) as $name => $type) {
                $target = $stage . '/' . $name;
                if ($type === 'dir') {
                    if (!mkdir($target, 0700)) {
                        throw new ThemeFailure('theme_admission_copy_failed');
                    }
                    $dirs[] = $target;
                } else {
                    $files[] = $target;
                    if (!copy(ArtifactIntegrity::path($source, $name), $target) || !chmod($target, 0444)) {
                        throw new ThemeFailure('theme_admission_copy_failed');
                    }
                }
            }
            if (!hash_equals($digest, ArtifactIntegrity::digest($stage))) {
                throw new ThemeFailure('theme_admitted_artifact_changed');
            }
            foreach (array_reverse($dirs) as $folder) {
                if (!chmod($folder, 0555)) {
                    throw new ThemeFailure('theme_admission_copy_failed');
                }
            }
            if (!rename($stage, $destination)) {
                throw new ThemeFailure('theme_admission_copy_failed');
            }
        } finally {
            if (is_dir($stage)) {
                foreach ($dirs as $directory) {
                    chmod($directory, 0700);
                }
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                foreach (array_reverse($dirs) as $directory) {
                    rmdir($directory);
                }
            }
        }
    }
}
