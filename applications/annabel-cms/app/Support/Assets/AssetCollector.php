<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

final class AssetCollector
{
    /** @var array<string, true> */
    private array $requested = [];
    private ?AssetPlan $frozen = null;

    /** @param array<string, array{version: string, digest: string}> $eligible */
    public function __construct(
        private readonly AssetCatalogue $catalogue,
        private readonly array $eligible = [],
        private readonly bool $publishing = false,
    ) {
    }

    public function require(string ...$ids): void
    {
        if ($this->frozen !== null) {
            throw new AssetFailure('asset_requirement_late');
        }
        foreach ($ids as $id) {
            if (!AssetRules::validId($id)) {
                throw new AssetFailure('asset_id_invalid');
            }
            $this->requested[$id] = true;
        }
    }

    public function freeze(): AssetPlan
    {
        if ($this->frozen !== null) {
            return $this->frozen;
        }
        $visiting = $resolved = [];
        foreach (array_keys($this->requested) as $id) {
            $this->resolve($id, $visiting, $resolved);
        }

        return $this->frozen = new AssetPlan($this->catalogue->generation, array_values($resolved));
    }

    /**
     * @param array<string, true> $visiting
     * @param array<string, AssetEntry> $resolved
     */
    private function resolve(string $id, array &$visiting, array &$resolved): AssetEntry
    {
        if (isset($resolved[$id])) {
            return $resolved[$id];
        }
        if (isset($visiting[$id])) {
            throw new AssetFailure('asset_dependency_cycle ' . implode(' -> ', [...array_keys($visiting), $id]));
        }
        $entry = $this->catalogue->entries[$id] ?? throw new AssetFailure('asset_missing_or_wrong_scope ' . $id);
        if (!$this->publishing && (str_starts_with($entry->owner, 'module/') || str_starts_with($entry->owner, 'theme/'))) {
            $owner = $this->eligible[$entry->owner] ?? null;
            if ($owner === null || $owner['version'] !== $entry->version || !hash_equals($owner['digest'], $entry->artifact)) {
                throw new AssetFailure('asset_owner_ineligible ' . $id);
            }
        }
        $visiting[$id] = true;
        foreach ($entry->requires as $dependency) {
            $required = $this->resolve($dependency, $visiting, $resolved);
            if (isset($entry->versions[$dependency]) && $entry->versions[$dependency] !== $required->version) {
                throw new AssetFailure('asset_dependency_version ' . $dependency);
            }
            if (!$entry->isScript() && $required->isScript()) {
                throw new AssetFailure('asset_dependency_placement ' . $dependency);
            }
            if ($required->independent) {
                throw new AssetFailure('asset_async_dependency ' . $dependency);
            }
        }
        unset($visiting[$id]);

        return $resolved[$id] = $entry;
    }
}
