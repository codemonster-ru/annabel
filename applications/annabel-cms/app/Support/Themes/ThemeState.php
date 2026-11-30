<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Database\Contracts\ConnectionInterface;
use JsonException;

final class ThemeState
{
    /** @return array<string,mixed> */
    public function active(): array
    {
        return db()->selectOne('SELECT s.*, r.schema_digest, r.settings
            FROM theme_selection s JOIN theme_setting_revisions r ON r.theme_id = s.theme_id
            AND r.artifact_digest = s.artifact_digest AND r.revision = s.settings_revision WHERE s.id = 1')
            ?? throw new ThemeFailure('theme_selection_missing');
    }

    /** @return array<string,mixed> */
    public function lock(): array
    {
        return db()->selectOne('SELECT * FROM theme_selection WHERE id = 1 FOR UPDATE')
            ?? throw new ThemeFailure('theme_selection_missing');
    }

    /**
     * @param array<string,mixed> $theme
     * @return array<string,mixed>|null
     */
    public function snapshot(array $theme, ?int $revision = null): ?array
    {
        $query = db()->table('theme_setting_revisions')->where('theme_id', $theme['id'])->where('artifact_digest', $theme['digest']);
        if ($revision !== null) {
            $query->where('revision', $revision);
        }

        return $query->orderBy('revision', 'desc')->first();
    }

    /**
     * @param array<string,mixed> $theme
     * @param array<string,mixed>|null $row
     * @return array<string,bool|int|string>
     */
    public function values(array $theme, ?array $row): array
    {
        if ($row === null) {
            return ThemeSettings::values($theme['schema'], []);
        }
        try {
            $values = json_decode($row['settings'], true, 17, JSON_THROW_ON_ERROR);
            if ($row['schema_digest'] !== $theme['schemaDigest'] || !is_array($values)) {
                throw new ThemeFailure('theme_settings_fingerprint_invalid');
            }
            $normalized = ThemeSettings::values($theme['schema'], $values);
            ksort($values);
            $canonical = $normalized;
            ksort($canonical);
            if ($canonical !== $values) {
                throw new ThemeFailure('theme_settings_snapshot_invalid');
            }

            return $normalized;
        } catch (JsonException $error) {
            throw new ThemeFailure('theme_settings_snapshot_invalid', previous: $error);
        }
    }

    /**
     * @param array<string,mixed> $theme
     * @param array<string,bool|int|string> $values
     */
    public function save(ConnectionInterface $db, array $theme, int $revision, array $values): void
    {
        if (!$db->table('theme_setting_revisions')->insert([
            'theme_id' => $theme['id'], 'artifact_digest' => $theme['digest'], 'revision' => $revision,
            'schema_digest' => $theme['schemaDigest'], 'settings' => AssetRules::encode($values), 'created_at' => gmdate('Y-m-d H:i:s'),
        ])) {
            throw new ThemeFailure('theme_settings_write_failed');
        }
    }

    /**
     * @param array<string,mixed> $theme
     * @return array<string,int|string>
     */
    public function selection(array $theme, string $generation, int $settingsRevision, int $revision): array
    {
        return [
            'theme_id' => $theme['id'], 'artifact_version' => $theme['version'], 'artifact_digest' => $theme['digest'],
            'asset_generation' => $generation, 'settings_revision' => $settingsRevision, 'activation_revision' => $revision,
        ];
    }

    /** @param array<string,mixed> $system */
    public function initialize(ConnectionInterface $db, array $system, string $generation): void
    {
        if (!AssetRules::validDigest($generation)) {
            throw new ThemeFailure('theme_generation_required');
        }
        $db->transaction(function (ConnectionInterface $db) use ($system, $generation): void {
            $row = $db->selectOne('SELECT * FROM theme_selection WHERE id = 1 FOR UPDATE');
            if ($row !== null) {
                if ($row['asset_generation'] !== $generation) {
                    throw new ThemeFailure('theme_operator_reconciliation_required');
                }

                return;
            }
            $this->save($db, $system, 1, $this->values($system, null));
            if (!$db->table('theme_selection')->insert(['id' => 1] + $this->selection($system, $generation, 1, 1))) {
                throw new ThemeFailure('theme_selection_write_failed');
            }
        });
    }

    /** @param array<string,mixed> $next */
    public function compareAndSet(int $revision, array $next): void
    {
        if (db()->table('theme_selection')->where('id', 1)->where('activation_revision', $revision)->update($next) !== 1) {
            throw new ThemeFailure('theme_selection_write_failed');
        }
    }
}
