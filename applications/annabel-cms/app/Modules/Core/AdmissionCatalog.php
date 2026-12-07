<?php

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Support\Distribution\Discovery\OperatorCandidate;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;

use RuntimeException;

final class AdmissionCatalog
{
    public function __construct(private readonly string $base)
    {
    }

    /** @return array<string, array{ id: string, version: string, digest: string }> */
    public function entries(): array
    {
        $root = $this->root();
        if (!file_exists($root . '/admissions.json') && !is_link($root . '/admissions.json')) {
            return [];
        }

        $data = ModuleManifest::json(ArtifactIntegrity::path($root, 'admissions.json'));
        if (($data['schema_version'] ?? null) !== 1 || !is_array($data['artifacts'] ?? null)
            || !array_is_list($data['artifacts']) || count($data) !== 2
        ) {
            throw new RuntimeException('invalid_admission_catalog');
        }
        $entries = [];
        $versions = $owners = [];
        foreach ($data['artifacts'] as $entry) {
            if (!is_array($entry) || count($entry) !== 3 || !is_string($entry['id'] ?? null)
                || !ModuleManifest::validId($entry['id']) || !is_string($entry['version'] ?? null)
                || !ModuleManifest::validVersion($entry['version']) || !is_string($entry['digest'] ?? null)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $entry['digest'])
            ) {
                throw new RuntimeException('invalid_admission_entry');
            }
            $key = strtolower($entry['id']);
            $version = $key . '@' . $entry['version'];
            if (isset($versions[$version]) || isset($entries[$entry['digest']])
                || ($owners[$key] ?? $entry['id']) !== $entry['id']
            ) {
                throw new RuntimeException('duplicate_admission_entry');
            }
            $versions[$version] = true;
            $owners[$key] = $entry['id'];
            $entries[$entry['digest']] = $entry;
        }

        return $entries;
    }

    /**
     * @param array<string, array{id: string, version: string, digest: string}> $entries
     * @param array<string, string> $issues
     * @return array<string, ModuleDefinition>
     */
    public function verify(array $entries, array &$issues): array
    {
        $verified = [];
        foreach ($entries as $digest => $entry) {
            try {
                $root = ArtifactIntegrity::path($this->root(), 'admitted/' . $digest, true);
                $module = ModuleManifest::read($root, digest: $digest, verifyDigest: true);
                if ($module->name !== $entry['id'] || $module->version !== $entry['version']) {
                    throw new RuntimeException('artifact_identity_mismatch');
                }
                $verified[$digest] = $module;
            } catch (\Exception $error) {
                $issues[$entry['id']] = $error instanceof RuntimeException && preg_match('/\A[a-z_]+\z/', $error->getMessage())
                    ? $error->getMessage() : 'artifact_unavailable';
            }
        }

        return $verified;
    }

    /**
     * @param array<string, string> $issues
     * @return array<string, ModuleDefinition>
     */
    public function discover(array &$issues): array
    {
        $root = $this->root();
        if (!is_dir($root . '/candidates') && !is_link($root . '/candidates')) {
            return [];
        }
        $path = ArtifactIntegrity::path($root, 'candidates', true);
        $modules = [];
        $seen = [];
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $directory) {
            $handle = $directory->getFilename();
            try {
                $module = ModuleManifest::read(ArtifactIntegrity::path($path, $handle, true));
                $key = strtolower($module->name);
                if (isset($seen[$key])) {
                    unset($modules[$seen[$key]]);
                    $issues[$seen[$key]] ??= 'duplicate_module_id';
                    continue;
                }
                $seen[$key] = $module->name;
                $modules[$module->name] = $module;
            } catch (\Exception) {
                $issues['candidate:' . $handle] = 'invalid_candidate_metadata';
            }
        }

        return $modules;
    }

    public function admit(string $candidate, string $expectedDigest, ?ModuleOperationLock $lock = null): ModuleDefinition
    {
        $lock ??= new ModuleOperationLock($this->base, exclusive: true);
        if (!$lock->exclusive || !$lock->hasInstallationFence()) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
        $lock->requireWritersOpen();
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $expectedDigest)) {
            throw new RuntimeException('invalid_expected_digest');
        }
        $root = $this->root();
        $candidate = ArtifactIntegrity::path($root, OperatorCandidate::relative($candidate) ?? 'candidates/' . $candidate, true);
        $module = ModuleManifest::read($candidate, digest: $expectedDigest, verifyDigest: true);
        foreach (ReleaseCatalog::MODULES as $id) {
            if (strcasecmp($id, $module->name) === 0) {
                throw new RuntimeException('release_module_id_reserved');
            }
        }
        $entries = $this->entries();
        foreach ($entries as $entry) {
            if (strcasecmp($entry['id'], $module->name) === 0
                && ($entry['id'] !== $module->name || $entry['version'] === $module->version)
            ) {
                throw new RuntimeException('module_version_already_admitted');
            }
        }

        ParticipationContext::module($this->base, $module);
        self::ensureDirectory($root . '/admitted');
        $storage = ArtifactIntegrity::path($root, 'admitted', true);
        $target = $storage . '/' . $expectedDigest;
        if (!is_dir($target) && !mkdir($target, 0750)) {
            throw new RuntimeException('artifact_publication_failed');
        }
        if (is_link($target) || realpath($target) !== $target) {
            throw new RuntimeException('artifact_publication_failed');
        }
        if ((fileperms($target) & 0222) !== 0) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($candidate, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            $directories = [$target];
            foreach ($iterator as $entry) {
                $relative = substr($entry->getPathname(), strlen($candidate) + 1);
                $source = ArtifactIntegrity::path($candidate, $relative, $entry->isDir());
                $destination = $target . '/' . $relative;
                if (file_exists($destination) || is_link($destination)) {
                    throw new RuntimeException('artifact_publication_already_started');
                }
                if ($entry->isDir()) {
                    if (!mkdir($destination, 0750)) {
                        throw new RuntimeException('artifact_publication_failed');
                    }
                    $directories[] = $destination;
                } elseif (!copy($source, $destination) || !chmod($destination, 0444)) {
                    throw new RuntimeException('artifact_publication_failed');
                }
            }
            foreach (array_reverse($directories) as $directory) {
                if (!chmod($directory, 0555)) {
                    throw new RuntimeException('artifact_publication_failed');
                }
            }
        }

        if (!hash_equals($expectedDigest, ArtifactIntegrity::moduleDigest($target, $module->schemaVersion))) {
            throw new RuntimeException('artifact_publication_digest_mismatch');
        }
        ModuleManifest::read($target, digest: $expectedDigest);
        $ownership = $this->ownership();
        // Keep ordinary admission scoped to the new tree. Preparing a missing hint is an explicit operation.
        $namespaces = $ownership->read($entries);
        $entries[$expectedDigest] = ['id' => $module->name, 'version' => $module->version, 'digest' => $expectedDigest];
        $temporary = tempnam($root, 'admission-');
        if ($temporary === false) {
            throw new RuntimeException('admission_publication_failed');
        }
        try {
            $json = json_encode(['schema_version' => 1, 'artifacts' => array_values($entries)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            if (strlen($json) > 131072 || file_put_contents($temporary, $json . "\n") === false || !chmod($temporary, 0444)) {
                throw new RuntimeException('admission_publication_failed');
            }
            // The hint is bound to the exact catalogue. An interrupted or skipped publication falls back to full verification.
            if ($namespaces !== null && $module->namespace !== null) {
                $ownership->publish($entries, $namespaces + [$expectedDigest => $module->namespace]);
            }
            if (!rename($temporary, $root . '/admissions.json')) {
                throw new RuntimeException('admission_publication_failed');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $module;
    }

    /** @internal Choose potentially conflicting admissions without granting artifact trust. */
    public function ownership(): AdmissionOwnershipIndex
    {
        return new AdmissionOwnershipIndex($this->root());
    }

    /** @internal Prepare the optional read model for an existing protected installation. */
    public function prepareOwnership(ModuleOperationLock $lock): void
    {
        if (!$lock->exclusive || !$lock->hasInstallationFence()) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
        $lock->requireWritersOpen();
        $entries = $this->entries();
        if ($entries === []) {
            return;
        }
        $namespaces = $this->admittedNamespaces($entries);
        if ($namespaces === null || !$this->ownership()->publish($entries, $namespaces)) {
            throw new RuntimeException('admission_ownership_unavailable');
        }
    }

    /**
     * @param array<string, array{id:string,version:string,digest:string}> $entries
     * @return array<string,string>|null
     */
    private function admittedNamespaces(array $entries): ?array
    {
        $issues = [];
        $verified = $this->verify($entries, $issues);
        if (count($verified) !== count($entries)) {
            return null;
        }
        $namespaces = [];
        foreach ($verified as $digest => $module) {
            if ($module->namespace === null) {
                return null;
            }
            $namespaces[$digest] = $module->namespace;
        }

        return $namespaces;
    }

    public function root(): string
    {
        $path = $this->base . '/extensions';
        if (is_link($path) || (file_exists($path) && (!is_dir($path) || realpath($path) !== $path))) {
            throw new RuntimeException('invalid_extension_storage');
        }

        return $path;
    }

    private static function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0755)) {
            throw new RuntimeException('extension_storage_unavailable');
        }
    }
}
