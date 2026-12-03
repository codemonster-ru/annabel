<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Database\Contracts\ConnectionInterface;

final class ThemeReconciler
{
    public function __construct(private readonly ThemeDeployment $deployment, private readonly ThemeState $state)
    {
    }

    /**
     * @param \Closure(array<string,mixed>):void|null $checkSource
     * @param \Closure(array<string,mixed>):void|null $observe
     * @return array{status:string,theme:string,omittedSettings?:list<string>}
     */
    public function reconcile(?\Closure $checkSource = null, ?\Closure $observe = null, ?string $correlation = null): array
    {
        $target = $this->deployment->snapshot();
        $generation = $target['catalogue']->generation;
        if ($checkSource === null && !db()->table('theme_selection')->where('id', 1)->exists()) {
            $system = $target['themes'][ThemeMetadata::SYSTEM];
            $this->deployment->target($target, $system['id'], $system['version'], $system['digest']);
            $this->state->initialize(db(), $system, $generation);

            return ['status' => 'initialized', 'theme' => ThemeMetadata::SYSTEM];
        }

        return db()->transaction(function (ConnectionInterface $db) use ($target, $generation, $checkSource, $observe, $correlation): array {
            $current = $this->state->lock();
            $before = $this->state->active();
            $checkSource?->__invoke($before);
            if ($before['asset_generation'] === $generation) {
                $this->deployment->target($target, $before['theme_id'], $before['artifact_version'], $before['artifact_digest']);
                $observe?->__invoke($before);

                return ['status' => 'unchanged', 'theme' => $before['theme_id']];
            }
            $theme = $target['themes'][$before['theme_id']] ?? null;
            if ($theme === null) {
                throw new ThemeFailure('select_system_in_previous_generation_before_removing_theme');
            }
            $this->deployment->target($target, $theme['id'], $theme['version'], $theme['digest']);
            $snapshot = $this->state->snapshot($theme);
            if ($snapshot === null) {
                $values = $this->migratedValues($theme, $before);
                $this->state->save($db, $theme, 1, $values);
            } else {
                $this->state->values($theme, $snapshot);
            }
            $revision = (int) ($snapshot['revision'] ?? 1);
            $this->deployment->recheckGeneration($generation);
            $next = $this->state->selection($theme, $generation, $revision, (int) $current['activation_revision'] + 1);
            $this->state->compareAndSet((int) $current['activation_revision'], $next);
            $changes = ['before' => array_intersect_key($current, $next), 'after' => $next];
            if ($correlation !== null) {
                $changes['correlation'] = $correlation;
            }
            if (!$db->table('access_audit')->insert([
                'actor' => 'operator', 'action' => 'theme.reconcile', 'target' => 'theme:' . $theme['id'],
                'changes' => AssetRules::encode($changes), 'created_at' => gmdate('Y-m-d H:i:s'),
            ])) {
                throw new ThemeFailure('theme_audit_failed');
            }
            $observe?->__invoke($this->state->active());

            return ['status' => 'reconciled', 'theme' => $theme['id'], 'omittedSettings' => []];
        });
    }

    /**
     * @param array<string,mixed> $theme
     * @param array<string,mixed> $before
     * @return array<string,bool|int|string>
     */
    private function migratedValues(array $theme, array $before): array
    {
        $old = json_decode($before['settings'], true, 17, JSON_THROW_ON_ERROR);
        if (!is_array($old)) {
            throw new ThemeFailure('theme_settings_snapshot_invalid');
        }
        $compatible = [];
        foreach ($theme['schema'] as $field) {
            $key = $field['key'];
            if (array_key_exists($key, $old)) {
                try {
                    ThemeSettings::values([$field], [$key => $old[$key]]);
                    $compatible[$key] = $old[$key];
                } catch (ThemeFailure) {
                    // Report incompatible field names without exposing stored values.
                }
            }
        }
        $omitted = array_diff(array_keys($old), array_keys($compatible));
        if ($omitted !== []) {
            throw new ThemeFailure('theme_settings_review_required: ' . implode(', ', $omitted));
        }

        return ThemeSettings::values($theme['schema'], $compatible);
    }
}
