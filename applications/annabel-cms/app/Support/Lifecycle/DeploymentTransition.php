<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeMetadata;

/**
 * An operator-prepared description of one exact transition. The protected
 * binding adds the confirmation and matching backup after preview.
 */
final readonly class DeploymentTransition
{
    public const MAX_BYTES = 16_384;

    private const CHECKPOINTS = [
        'target_staging_verified', 'schema_installed_disabled', 'asset_activation',
        'theme_reconciled', 'target_owner_verified', 'target_readiness',
        'reopen_authorized', 'reopen_observed',
    ];

    /** @param array<string,mixed> $description */
    private function __construct(public string $digest, private array $description)
    {
    }

    public static function decode(string $bytes): self
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ModuleBootFailure('extension_transition_manifest_invalid');
        }
        try {
            $data = StrictJson::decode($bytes, 10, associative: true);
        } catch (\RuntimeException $error) {
            throw new ModuleBootFailure('extension_transition_manifest_invalid', previous: $error);
        }
        if (!self::shape($data, ['version', 'installation', 'database', 'module', 'action', 'source', 'target', 'schema', 'component', 'checkpoints'])
            || $data['version'] !== 1 || !self::validOperationId($data['installation'])
            || !AssetRules::validDigest($data['database']) || !is_string($data['module'])
            || !ModuleManifest::validId($data['module']) || !in_array($data['action'], ['install', 'update'], true)
            || !self::validDeployment($data['source']) || !self::validDeployment($data['target'])
            || ($data['source']['owner'] === null) !== ($data['action'] === 'install') || $data['target']['owner'] === null
            || !AssetRules::validDigest($data['schema'])
            || !in_array($data['component'], ['compatible', 'reference_faq_v1_v2'], true)
            || $data['checkpoints'] !== self::checkpoints($data['component'])
            || ($data['component'] === 'compatible' && $data['source']['pages'] !== $data['target']['pages'])
        ) {
            throw new ModuleBootFailure('extension_transition_manifest_invalid');
        }

        return new self(hash('sha256', $bytes), $data);
    }

    /** @return list<string> */
    private static function checkpoints(string $component): array
    {
        $checkpoints = self::CHECKPOINTS;
        if ($component === 'reference_faq_v1_v2') {
            array_splice($checkpoints, 2, 0, ['pages_transformed']);
        }

        return $checkpoints;
    }

    public static function validOperationId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1;
    }

    /** @param list<string> $keys */
    public static function shape(mixed $value, array $keys): bool
    {
        return is_array($value) && count($keys) === count($value) && array_diff($keys, array_keys($value)) === [];
    }

    private static function validDeployment(mixed $value): bool
    {
        if (!self::shape($value, ['release', 'assets', 'registry', 'owner', 'theme', 'pages'])) {
            return false;
        }
        foreach (['release', 'assets', 'registry', 'pages'] as $name) {
            if (!AssetRules::validDigest($value[$name])) {
                return false;
            }
        }
        $owner = $value['owner'];
        $theme = $value['theme'];

        return ($owner === null || (self::shape($owner, ['version', 'digest', 'enabled'])
                && is_string($owner['version']) && ModuleManifest::validVersion($owner['version'])
                && AssetRules::validDigest($owner['digest']) && is_bool($owner['enabled'])))
            && self::shape($theme, ['id', 'version', 'digest', 'selectionRevision', 'settingsRevision', 'schema'])
            && is_string($theme['id']) && ThemeMetadata::id($theme['id'])
            && is_string($theme['version']) && ThemeMetadata::version($theme['version'])
            && AssetRules::validDigest($theme['digest']) && AssetRules::validDigest($theme['schema'])
            && is_int($theme['selectionRevision']) && $theme['selectionRevision'] >= 1
            && is_int($theme['settingsRevision']) && $theme['settingsRevision'] >= 1;
    }

    /** @return array<string,mixed> */
    public function description(): array
    {
        return $this->description;
    }

    /**
     * The confirmation hashes this immutable description, not a document
     * containing its own fingerprint.
     *
     * @return array{version:int,operation:string,plan:string,description:string,recovery:string}
     */
    public function binding(string $id, string $plan, string $recovery): array
    {
        if (!self::validOperationId($id) || !AssetRules::validDigest($plan) || !AssetRules::validDigest($recovery)) {
            throw new ModuleBootFailure('extension_transition_binding_invalid');
        }

        return ['version' => 1, 'operation' => $id, 'plan' => $plan, 'description' => $this->digest, 'recovery' => $recovery];
    }
}
