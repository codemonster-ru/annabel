<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Support\StrictJson;
use RuntimeException;

/** @internal An operator-prepared hint for selecting the trees to verify in the Admin read model. */
final readonly class AdmissionOwnershipIndex
{
    private const FILE = 'admission-ownership.json';
    private const MAX_BYTES = 524288;

    public function __construct(private string $root)
    {
    }

    /**
     * @param array<string, array{id:string,version:string,digest:string}> $entries
     * @return array<string,string>|null
     */
    public function read(array $entries): ?array
    {
        if ($entries === []) {
            return [];
        }

        try {
            clearstatcache(true, $this->root . '/' . self::FILE);
            $path = ArtifactIntegrity::path($this->root, self::FILE);
            if (!$this->protected($path)) {
                return null;
            }
            $data = StrictJson::read($path, self::MAX_BYTES, 4, associative: true);
            $namespaces = $data['namespaces'] ?? null;
            $release = self::release();
            if (count($data) !== 5 || ($data['schema_version'] ?? null) !== 1
                || $release === null
                || !array_key_exists('release_sha256', $data) || $data['release_sha256'] !== $release
                || ($data['admissions_sha256'] ?? null) !== self::sha256($entries)
                || !is_array($namespaces) || array_keys($namespaces) !== array_keys($entries)
                || ($data['namespaces_sha256'] ?? null) !== self::sha256($namespaces)
            ) {
                return null;
            }
            foreach ($namespaces as $namespace) {
                if (!is_string($namespace) || !ModuleManifest::className($namespace)) {
                    return null;
                }
            }

            return $namespaces;
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @param array<string, array{id:string,version:string,digest:string}> $entries
     * @param array<string,string> $namespaces
     */
    public function publish(array $entries, array $namespaces): bool
    {
        $json = json_encode([
            'schema_version' => 1,
            'release_sha256' => self::release(),
            'admissions_sha256' => self::sha256($entries),
            'namespaces_sha256' => self::sha256($namespaces),
            'namespaces' => $namespaces,
        ], JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) {
            return false;
        }
        $temporary = tempnam($this->root, 'admission-ownership-');
        if ($temporary === false) {
            return false;
        }

        try {
            return file_put_contents($temporary, $json) === strlen($json) && chmod($temporary, 0444)
                && rename($temporary, $this->root . '/' . self::FILE);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * The claim names are derived from exact digests at preparation. Any real conflict with an
     * owner on the page has overlapping namespace, table or route claims, or the same permission
     * stem. A route name must start with its permission stem followed by a dot. Keep all versions
     * of an owner, since a conflict in one version invalidates the owner in the full inventory.
     *
     * @param array<string, array{id:string,version:string,digest:string}> $entries
     * @param array<string,true> $owners
     * @return array<string, array{id:string,version:string,digest:string}>|null
     */
    public function scope(array $entries, array $owners): ?array
    {
        $wanted = array_filter($entries, static fn (array $entry): bool => isset($owners[$entry['id']]));
        if ($wanted === []) {
            return [];
        }
        $namespaces = $this->read($entries);
        if ($namespaces === null) {
            return null;
        }

        $wantedClaims = [];
        foreach ($wanted as $digest => $entry) {
            $wantedClaims[] = self::claims($entry['id'], $namespaces[$digest]);
        }

        return array_filter($entries, static function (array $entry, string $digest) use ($wanted, $wantedClaims, $namespaces): bool {
            if (isset($wanted[$digest])) {
                return true;
            }
            $claims = self::claims($entry['id'], $namespaces[$digest]);
            foreach ($wantedClaims as $other) {
                if ($claims['permission'] === $other['permission']
                    || self::overlaps($claims['route'], $other['route'])
                    || self::overlaps($claims['table'], $other['table'])
                    || self::overlaps($claims['namespace'], $other['namespace'])
                ) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** @return array{namespace:string,permission:string,route:string,table:string} */
    private static function claims(string $id, string $namespace): array
    {
        return [
            'namespace' => strtolower($namespace) . '\\',
            'permission' => ModuleDefinition::permissionNamespace($id),
            'route' => ModuleDefinition::routePrefix($id) . '/',
            'table' => 'm_' . ModuleDefinition::tableStem($id) . '_',
        ];
    }

    private static function overlaps(string $left, string $right): bool
    {
        return str_starts_with($left, $right) || str_starts_with($right, $left);
    }

    private function protected(string $file): bool
    {
        $configuredOperator = env('CMS_DISTRIBUTION_OPERATOR_UID');
        if (!function_exists('posix_geteuid') || dirname($file) !== $this->root
            || (!is_string($configuredOperator) && !is_int($configuredOperator))
            || preg_match('/\A[0-9]{1,9}\z/D', (string) $configuredOperator) !== 1
        ) {
            return false;
        }
        $owners = [0, (int) $configuredOperator];
        $cli = PHP_SAPI === 'cli';
        if ($cli !== in_array(posix_geteuid(), $owners, true)) {
            return false;
        }

        // The CLI can carry these claims into the next snapshot, so it checks their
        // origin as strictly as the web process. The operator itself can replace the index.
        $stat = @lstat($file);
        if ($stat === false || ($stat['mode'] & 0170222) !== 0100000 || $stat['nlink'] !== 1
            || !in_array($stat['uid'], $owners, true) || (!$cli && is_writable($file))
        ) {
            return false;
        }
        for ($path = $this->root; $path !== '/'; $path = dirname($path)) {
            $stat = @lstat($path);
            if ($stat === false || ($stat['mode'] & 0170022) !== 0040000
                || !in_array($stat['uid'], $owners, true) || (!$cli && is_writable($path))
            ) {
                return false;
            }
        }

        return true;
    }

    private static function release(): ?string
    {
        $pin = env('CMS_EXTENSION_RELEASE_SHA256');

        return is_string($pin) && preg_match('/\A[a-f0-9]{64}\z/D', $pin) === 1 ? $pin : null;
    }

    /** @param array<mixed> $values */
    private static function sha256(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
