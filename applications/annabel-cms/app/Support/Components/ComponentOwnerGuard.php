<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Modules\Core\ModuleManager;

final class ComponentOwnerGuard
{
    public static function beforeRemoval(ModuleManager $modules, string $owner): void
    {
        if (!db()->table('pages')->whereNotNull('content_document')->exists()
            && !db()->table('page_drafts')->whereNotNull('content_document')->exists()
        ) {
            return;
        }
        if (!$modules->hasExclusiveLock()) {
            throw new ComponentFailure('component_owner_transition_lock_required');
        }
        $registry = ComponentRegistry::active($modules);
        $types = $registry->ownedTypes($owner);
        if ($types === []) {
            return;
        }
        foreach (ComponentRows::allStructured() as $row) {
            $document = ComponentDocument::decode($row['content_document']);
            foreach ($document->blocks as $block) {
                if (!is_object($block) || !is_string($block->type ?? null)) {
                    throw new ComponentFailure('component_reference_inventory_invalid');
                }
                if (isset($types[$block->type])) {
                    throw new ComponentFailure('module_component_references');
                }
            }
        }
    }
}
