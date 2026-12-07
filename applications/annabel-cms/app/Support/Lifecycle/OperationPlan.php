<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use InvalidArgumentException;
use stdClass;

final class OperationPlan
{
    /**
     * Observations must be built by the domain planner from read-only authorities.
     * Their audience is the confirmed administrator. Include only status, identifiers,
     * revisions, counts and fingerprints, never raw business or configuration data.
     *
     * @param array{version:string,digest:string}|null $source
     * @param array{version:string,digest:string}|null $target
     * @param array<string,mixed> $observations
     * @param list<string> $blockers
     */
    public function __construct(
        public readonly string $installation,
        public readonly string $databaseFingerprint,
        public readonly string $release,
        public readonly string $kind,
        public readonly string $extension,
        public readonly string $action,
        public readonly ?array $source,
        public readonly ?array $target,
        public readonly array $observations,
        public readonly array $blockers,
    ) {
        $supported = match ($kind) {
            'module' => ModuleManifest::validId($extension)
                && in_array($action, ['install', 'update', 'enable', 'disable', 'uninstall'], true),
            'theme' => ThemeMetadata::id($extension) && $action === 'activate',
            'participation' => preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/D', $extension) === 1
                && strlen($extension) <= 32 && $action === 'provision' && $source === null && $target === null,
            default => false,
        };
        if (preg_match('/\A[a-f0-9]{32}\z/D', $installation) !== 1
            || !AssetRules::validDigest($databaseFingerprint)
            || !AssetRules::validDigest($release)
            || !$supported
            || !self::validPin($kind, $source)
            || !self::validPin($kind, $target)
        ) {
            throw new InvalidArgumentException('extension_plan_invalid');
        }
    }

    /** @return array<string,mixed> */
    public function preview(): array
    {
        return [
            'installation' => $this->installation,
            'database' => $this->databaseFingerprint,
            'release' => $this->release,
            'kind' => $this->kind,
            'extension' => $this->extension,
            'action' => $this->action,
            'source' => $this->source,
            'target' => $this->target,
            'observations' => $this->observations,
            'blockers' => $this->blockers,
        ];
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode(self::ordered($this->preview()), JSON_THROW_ON_ERROR));
    }

    /** @param array{version:string,digest:string}|null $pin */
    private static function validPin(string $kind, ?array $pin): bool
    {
        if ($pin === null) {
            return true;
        }

        return count($pin) === 2
            && is_string($pin['version'] ?? null)
            && ($kind === 'module' ? ModuleManifest::validVersion($pin['version']) : ThemeMetadata::version($pin['version']))
            && AssetRules::validDigest($pin['digest'] ?? null);
    }

    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map(self::ordered(...), $properties);
        }
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::ordered(...), $value);
    }
}
