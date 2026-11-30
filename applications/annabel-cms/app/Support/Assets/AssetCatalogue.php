<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

final readonly class AssetCatalogue
{
    /** @param array<string, AssetEntry> $entries */
    private function __construct(
        public string $generation,
        public AssetScope $scope,
        public array $entries,
        public ?string $themeRegistry,
        public int $policy,
    ) {
    }

    public static function read(string $root, string $generation, AssetScope $scope): self
    {
        if (!AssetRules::validDigest($generation) || $root === '/' || !str_starts_with($root, '/')
            || str_ends_with($root, '/') || str_contains($root, '//') || str_contains($root, "\0")
            || preg_match('~/(?:\.|\.\.)(?:/|$)~D', $root)) {
            throw new AssetFailure('asset_generation_configuration_invalid');
        }
        $directory = $root . '/generations/' . $generation;
        $slice = $directory . '/' . $scope->value . '.json';
        $uid = PHP_SAPI === 'cli' ? null : (function_exists('posix_geteuid') ? posix_geteuid() : -1);
        self::requireNode($slice, 0100000, $uid);
        self::requireNode($directory . '/ready', 0100000, $uid);
        for ($path = $directory; $path !== '/'; $path = dirname($path)) {
            self::requireNode($path, 0040000, $uid);
        }

        return self::load(AssetRules::read($slice), $generation, $scope);
    }

    private static function requireNode(string $path, int $type, ?int $uid): void
    {
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== $type
            || ($type === 0100000 && $stat['nlink'] !== 1)
            || ($uid !== null && ($uid === 0 || $stat['uid'] === $uid || ($stat['mode'] & 0022) !== 0
                || ($uid === -1 && is_writable($path))))) {
            throw new AssetFailure('asset_generation_unavailable');
        }
    }

    /**
     * @param list<array<string, mixed>> $records
     *
     * @return array<string, mixed>
     */
    public static function slice(string $generation, AssetScope $scope, array $records, ?string $themeRegistry = null): array
    {
        $data = ['schema' => AssetRules::SCHEMA, 'policy' => $themeRegistry === null ? AssetRules::POLICY : AssetRules::THEME_POLICY,
            'generation' => $generation, 'scope' => $scope->value, 'entries' => $records];
        if ($themeRegistry !== null && $scope === AssetScope::Public) {
            $data['theme_registry'] = $themeRegistry;
        }

        return $data + ['digest' => hash('sha256', AssetRules::encode($data))];
    }

    /** @param array<string, mixed> $data */
    public static function load(array $data, string $generation, AssetScope $scope): self
    {
        $digest = $data['digest'] ?? null;
        unset($data['digest']);
        $policy = $data['policy'] ?? null;
        $themeRegistry = $data['theme_registry'] ?? null;
        if (!AssetRules::validDigest($digest) || !is_string($digest)
            || !hash_equals($digest, hash('sha256', AssetRules::encode($data)))
            || !AssetRules::validDigest($generation)
            || ($data['schema'] ?? null) !== AssetRules::SCHEMA
            || !in_array($policy, [AssetRules::POLICY, AssetRules::THEME_POLICY], true)
            || ($policy === AssetRules::THEME_POLICY && $scope === AssetScope::Public
                ? !AssetRules::validDigest($themeRegistry) : array_key_exists('theme_registry', $data))
            || ($data['generation'] ?? null) !== $generation
            || ($data['scope'] ?? null) !== $scope->value
            || !is_array($data['entries'] ?? null) || !array_is_list($data['entries'])
            || count($data['entries']) > 1024
        ) {
            throw new AssetFailure('asset_catalogue_invalid');
        }
        $entries = $owners = $paths = [];
        foreach ($data['entries'] as $record) {
            if (!is_array($record)) {
                throw new AssetFailure('asset_definition_invalid');
            }
            $entry = AssetEntry::read($record, $scope);
            if ($policy === AssetRules::POLICY && str_starts_with($entry->owner, 'theme/')) {
                throw new AssetFailure('asset_theme_policy_required');
            }
            if (isset($entries[$entry->id])) {
                throw new AssetFailure('asset_id_duplicate ' . $entry->id);
            }
            $path = strtolower($entry->path);
            if (isset($paths[$path]) && $paths[$path] !== $entry->path) {
                throw new AssetFailure('asset_path_collision ' . $entry->id);
            }
            $paths[$path] = $entry->path;
            $identity = [$entry->version, $entry->artifact, $entry->cohort];
            if (isset($owners[$entry->owner]) && $owners[$entry->owner] !== $identity) {
                throw new AssetFailure('asset_owner_conflict ' . $entry->id);
            }
            $owners[$entry->owner] = $identity;
            $entries[$entry->id] = $entry;
        }

        return new self($generation, $scope, $entries, $themeRegistry, $policy);
    }
}
