<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRows;

final class DeploymentSnapshot
{
    /** @param array<string,mixed> $installed */
    public static function database(array $installed): string
    {
        return hash('sha256', json_encode([$installed['server'], $installed['target']], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string,mixed> $selection
     * @return array{id:string,version:string,digest:string,selectionRevision:int,settingsRevision:int,schema:string}
     */
    public static function theme(array $selection): array
    {
        return [
            'id' => $selection['theme_id'],
            'version' => $selection['artifact_version'],
            'digest' => $selection['artifact_digest'],
            'selectionRevision' => (int) $selection['activation_revision'],
            'settingsRevision' => (int) $selection['settings_revision'],
            'schema' => $selection['schema_digest'],
        ];
    }

    public static function pages(?ComponentRegistry $registry = null): string
    {
        $inventory = hash_init('sha256');
        foreach (ComponentRows::structured() as $row) {
            if ($registry !== null) {
                ComponentDocument::persisted($row['content_document'], $row['content'], $registry);
            }
            ComponentRows::appendFingerprint($inventory, $row);
        }

        if ($registry !== null) {
            foreach (ComponentRows::structuredDrafts() as $draft) {
                ComponentDocument::persisted($draft['content_document'], $draft['content'], $registry);
            }
        }

        return hash_final($inventory);
    }

    /** @param array<string,mixed> $pins */
    public static function assertRelease(array $pins): void
    {
        if ($pins['release'] !== env('CMS_EXTENSION_RELEASE_SHA256')
            || $pins['assets'] !== env('CMS_ASSET_GENERATION')
            || $pins['registry'] !== env('CMS_COMPONENT_REGISTRY_SHA256')
        ) {
            throw new ModuleBootFailure('extension_transition_release_mismatch');
        }
    }
}
