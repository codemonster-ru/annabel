<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use RuntimeException;
use stdClass;

final readonly class ComponentRegistry
{
    private const BUILT_INS = ['call-to-action', 'code-block', 'divider', 'features', 'heading', 'hero', 'media', 'plain-text', 'publications-feed', 'rich-text'];
    private const MAX_BYTES = 2097152;

    /**
     * @param array<string, stdClass> $definitions
     * @param array<string, ModuleDefinition> $modules
     */
    private function __construct(
        private string $release,
        public string $generation,
        private array $definitions,
        private array $modules,
    ) {
    }

    public static function active(ModuleManager $modules, ?string $generation = null): self
    {
        return self::load(
            base_path(),
            $generation ?? (string) env('CMS_ASSET_GENERATION'),
            (string) env('CMS_COMPONENT_REGISTRY_SHA256'),
            $modules->definitions(),
        );
    }

    /** @param array<string, ModuleDefinition> $modules */
    public static function load(string $release, string $generation, string $digest, array $modules): self
    {
        try {
            if (!AssetRules::validDigest($generation) || !AssetRules::validDigest($digest)) {
                throw new ComponentFailure('component_registry_unconfigured', status: 503);
            }
            $path = ArtifactIntegrity::path($release, 'component-registry.json');
            ThemeArtifact::protectedPath($path, false);
            $raw = @file_get_contents($path, length: self::MAX_BYTES + 1);
            if (!is_string($raw) || strlen($raw) > self::MAX_BYTES || !hash_equals($digest, hash('sha256', $raw))) {
                throw new ComponentFailure('component_registry_integrity', status: 503);
            }
            $data = json_decode($raw, false, 40, JSON_THROW_ON_ERROR);
            if (!$data instanceof stdClass || $data->version !== 1 || $data->generation !== $generation
                || !$data->definitions instanceof stdClass || count(get_object_vars($data->definitions)) > 64
            ) {
                throw new ComponentFailure('component_registry_generation', status: 503);
            }
        } catch (RuntimeException|\JsonException $error) {
            throw new ComponentFailure('component_registry_unavailable', status: 503, previous: $error);
        }

        return new self($release, $generation, get_object_vars($data->definitions), $modules);
    }

    /** @param array<string, ModuleDefinition> $admitted keyed by digest */
    public static function prepare(string $release, AssetCatalogue $catalogue, string $cmsVersion, array $admitted, ?ModuleOperationLock $lock = null): string
    {
        $definitions = $owners = $enrolled = [];
        foreach (self::BUILT_INS as $name) {
            $id = 'annabel/' . $name;
            $relative = 'resources/components/' . $name;
            $definition = ComponentManifest::prepare(ArtifactIntegrity::path($release, $relative, true), $id, $cmsVersion, null);
            $definition->root = $relative;
            $definitions[$id] = $definition;
        }

        $enrollment = $release . '/component-enrollment.json';
        if (file_exists($enrollment) || is_link($enrollment)) {
            ThemeArtifact::protectedPath($enrollment, false);
            $data = StrictJson::read(ArtifactIntegrity::path($release, 'component-enrollment.json'), 65536, 12);
            ComponentSchema::shape($data, ['version', 'components'], [], 'enrollment');
            if ($data->version !== 1 || !is_array($data->components) || count($data->components) > 56) {
                throw new ComponentFailure('component_enrollment');
            }
            foreach ($data->components as $row) {
                ComponentSchema::shape($row, ['id', 'version', 'digest', 'owner', 'ownerVersion', 'ownerDigest', 'root'], [], 'enrollment');
                if (!ThemeMetadata::id($row->id) || isset($definitions[$row->id]) || !ThemeMetadata::version($row->version)
                    || !AssetRules::validDigest($row->digest) || !ThemeMetadata::id($row->owner)
                    || !ThemeMetadata::version($row->ownerVersion) || !AssetRules::validDigest($row->ownerDigest)
                    || !ThemeMetadata::path($row->root) || !str_starts_with($row->root, 'components/')
                ) {
                    throw new ComponentFailure('component_enrollment_entry');
                }
                $owner = $admitted[$row->ownerDigest] ?? null;
                if ($owner === null || $owner->name !== $row->owner || $owner->version !== $row->ownerVersion
                    || ($owners['module/' . $owner->name]['digest'] ?? $owner->digest) !== $owner->digest
                    || ($owner->schemaVersion === 2 && !str_starts_with($row->id, explode('/', $owner->name, 2)[0] . '/'))
                ) {
                    throw new ComponentFailure('component_owner_pin');
                }
                $definition = ComponentManifest::prepare(
                    ArtifactIntegrity::path($owner->path, $row->root, true),
                    $row->id,
                    $cmsVersion,
                    $owner,
                );
                if ($definition->version !== $row->version || !hash_equals($row->digest, $definition->digest)) {
                    throw new ComponentFailure('component_artifact_pin');
                }
                $definition->root = $row->root;
                $definitions[$row->id] = $definition;
                $enrolled[$row->id] = $row;
                $owners['module/' . $owner->name] = ['version' => $owner->version, 'digest' => $row->ownerDigest];
            }
        }

        $collector = new AssetCollector($catalogue, $owners);
        foreach ($definitions as $definition) {
            $collector->require(...$definition->requirements);
        }
        $collector->freeze();
        ksort($definitions, SORT_STRING);
        $raw = ComponentDocument::encode((object) ['version' => 1, 'generation' => $catalogue->generation, 'definitions' => (object) $definitions]);
        if (strlen($raw) > self::MAX_BYTES) {
            throw new ComponentFailure('component_registry_limit');
        }

        if ($enrolled !== []) {
            if ($lock === null || !$lock->exclusive || !$lock->hasInstallationFence()) {
                throw new ComponentFailure('extension_writer_fence_unavailable');
            }
            $priorDigest = env('CMS_COMPONENT_REGISTRY_SHA256');
            $priorGeneration = env('CMS_ASSET_GENERATION');
            $previous = AssetRules::validDigest($priorDigest) && AssetRules::validDigest($priorGeneration) && is_file($enrollment)
                && is_file($release . '/component-registry.json') ? self::load($release, $priorGeneration, $priorDigest, [])->definitions : [];
            foreach ($enrolled as $row) {
                $already = $previous[$row->id] ?? null;
                if ($already !== null && $already->version === $row->version && $already->digest === $row->digest
                    && $already->root === $row->root && $already->owner->digest === $row->ownerDigest
                ) {
                    continue;
                }
                $component = ParticipationContext::observe($release, 'component', $row->id, $row->version, $row->ownerDigest, $row->digest, 'activate');
                $owner = ParticipationContext::observe($release, 'module', $row->owner, $row->ownerVersion, $row->ownerDigest);
                if ($component['targetRef'] !== $owner['targetRef']) {
                    throw new ComponentFailure('participation_target_unknown');
                }
            }
        }

        return $raw;
    }

    /** @return array<string,true> */
    public function ownedTypes(string $owner): array
    {
        $types = [];
        foreach ($this->definitions as $id => $definition) {
            if (($definition->owner->id ?? null) === $owner) {
                $types[$id] = true;
            }
        }

        return $types;
    }

    /** @param array<string,ModuleDefinition> $admitted indexed by digest */
    public function withAdmittedOwners(array $admitted): self
    {
        $owners = [];
        foreach ($this->definitions as $definition) {
            $pin = $definition->owner;
            if ($pin !== null && isset($admitted[$pin->digest])) {
                $owners[$pin->id] = $admitted[$pin->digest];
            }
        }

        return new self($this->release, $this->generation, $this->definitions, $owners);
    }

    public function get(string $id): stdClass
    {
        $definition = $this->definitions[$id] ?? null;
        if ($definition === null || !$this->eligible($definition)) {
            throw new ComponentFailure('component_definition_unavailable', status: 503);
        }

        return $definition;
    }

    public function root(stdClass $definition): string
    {
        $owner = $definition->owner;

        return ArtifactIntegrity::path($owner === null ? $this->release : $this->modules[$owner->id]->path, $definition->root, true);
    }

    /** @return list<array<string,mixed>> */
    public function editor(string $locale): array
    {
        $rows = [];
        foreach ($this->definitions as $definition) {
            if (!$this->eligible($definition)) {
                continue;
            }
            $texts = ComponentTexts::for($definition, $locale);
            $rows[] = [
                'id' => $definition->id, 'name' => $texts->get('component.name', fallback: $definition->name),
                'description' => $definition->description ?? null, 'category' => $definition->category ?? null,
                'schemaVersion' => $definition->instanceSchemaVersion,
                'dataSchema' => $texts->fields($definition->dataSchema->fields),
                'settingsSchema' => $texts->fields($definition->settingsSchema->fields),
            ];
        }

        return $rows;
    }

    private function eligible(stdClass $definition): bool
    {
        $exact = $definition->owner;
        if ($exact === null) {
            return true;
        }
        $active = $this->modules[$exact->id] ?? null;

        return $active !== null && $active->version === $exact->version && $active->digest === $exact->digest;
    }
}
