<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Assets\AssetHttpVerifier;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\AssetStore;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Database\Contracts\ConnectionInterface;

final class MatchingRestore
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly OperationJournal $journal,
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ThemeDeployment $themes,
    ) {
    }

    public function capture(ModuleOperationLock $lock, string $id): void
    {
        $site = $this->site($lock, $id);
        $backup = $lock->recovery($id);
        if ($backup === null || $this->journal->active($site['id']) !== null || $this->journal->find($site['id'], $id) !== null) {
            throw new ModuleBootFailure('extension_restore_capture_unavailable');
        }
        $lock->writeRestoreRecord($id, 'source', [
            'version' => 1,
            'operation' => $id,
            'installation' => $site['id'],
            'database' => DeploymentSnapshot::database($site),
            'backup' => $backup,
            'pins' => $this->pins(),
            'databaseState' => RecoveryDatabaseState::fingerprint($this->db->getPdo()),
        ]);
    }

    public function seal(ModuleOperationLock $lock, string $id, int $revision): void
    {
        $site = $this->site($lock, $id);
        $source = $this->source($lock, $id, $site);
        $row = $this->journal->find($site['id'], $id);
        if ($row === null || (int) $row['revision'] !== $revision || $row['active_installation_id'] !== $site['id']
            || $row['extension_kind'] === 'participation'
            || $row['fingerprint'] !== $source['backup']['plan'] || $row['recovery_point'] !== $source['backup']['checkpoint']
            || $row['backup_reference'] !== $source['backup']['backup']
        ) {
            throw new ModuleBootFailure('extension_restore_incident_unavailable');
        }
        $receipts = $row['receipts'] === null ? [] : json_decode($row['receipts'], true, 8, JSON_THROW_ON_ERROR);
        if (array_intersect(['reopen_authorized', 'abort_reopen_authorized', 'reopen_observed', 'reopen_uncertain'], array_column($receipts, 'step')) !== []) {
            throw new ModuleBootFailure('extension_restore_live_writes_possible');
        }
        $lock->quarantine($id);
        $lock->writeRestoreRecord($id, 'incident', [
            'version' => 1,
            'source' => hash('sha256', AssetRules::encode($source)),
            'journal' => $row,
            'audit' => $this->db->select("SELECT * FROM access_audit WHERE JSON_UNQUOTE(JSON_EXTRACT(changes, '$.correlation')) = ? ORDER BY id", [$id]),
            'tableOwners' => $this->db->table('module_table_owners')->where('module', $row['extension_id'])->get(),
            'migrationOwners' => $this->db->table('module_migration_owners')->where('module', $row['extension_id'])->get(),
            'migrationHistory' => $this->db->table('migrations')->orderBy('id')->get(),
            'physicalTables' => $this->db->select('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() ORDER BY BINARY TABLE_NAME'),
        ]);
    }

    /** @param array<string,mixed> $readiness */
    public function reopen(ModuleOperationLock $lock, string $id, array $readiness, ?string $ca): void
    {
        $site = $this->site($lock, $id);
        $source = $this->source($lock, $id, $site);
        $incident = $lock->restoreRecord($id, 'incident');
        if (($incident['source'] ?? null) !== hash('sha256', AssetRules::encode($source))
            || ($incident['journal']['operation_id'] ?? null) !== $id || $lock->restoreRecord($id, 'authorized') !== null
            || ($incident['journal']['extension_kind'] ?? null) === 'participation'
            || $this->journal->active($site['id']) !== null || $this->journal->find($site['id'], $id) !== null
        ) {
            throw new ModuleBootFailure('extension_restore_reopen_unverified');
        }
        $pins = $source['pins'];
        $expected = [
            'id' => $id, 'installation' => $site['id'], 'fingerprint' => $source['backup']['plan'],
            'release' => $pins['release'], 'generation' => $pins['assets'], 'registry' => $pins['registry'],
            'public' => 200, 'admin' => 200, 'setup' => 404,
        ];
        ksort($readiness);
        ksort($expected);
        if ($readiness !== $expected || $this->pins() !== $pins
            || !hash_equals($source['databaseState'], RecoveryDatabaseState::fingerprint($this->db->getPdo()))
        ) {
            throw new ModuleBootFailure('extension_restore_source_mismatch');
        }
        $store = new AssetStore((string) env('CMS_ASSET_STORE'));
        $metadata = $store->verifyActive($pins['assets']);
        $store->catalogue($pins['assets'], AssetScope::Public);
        $staticMaxAge = env('CMS_ASSET_STATIC_MAX_AGE');
        if ($staticMaxAge !== null && (!is_string($staticMaxAge) || !ctype_digit($staticMaxAge) || strlen($staticMaxAge) > 9)) {
            throw new ModuleBootFailure('extension_asset_cache_age_invalid');
        }
        AssetHttpVerifier::verify((string) env('CMS_ORIGIN'), $pins['assets'], $metadata['files'], $ca, (int) ($staticMaxAge ?? 31536000));
        $theme = $pins['theme'];
        $this->themes->target($this->themes->snapshot(), $theme['id'], $theme['version'], $theme['digest']);
        $registry = ComponentRegistry::load(base_path(), $pins['assets'], $pins['registry'], $this->modules->eligible($this->installations->snapshot())->modules);
        if (DeploymentSnapshot::pages($registry) !== $pins['pages']) {
            throw new ModuleBootFailure('extension_restore_source_mismatch');
        }
        $proof = ['incident' => hash('sha256', AssetRules::encode($incident)), 'readiness' => hash('sha256', AssetRules::encode($expected))];
        $lock->writeRestoreRecord($id, 'authorized', $proof);
        $lock->reopenRestored($id);
        $lock->writeRestoreRecord($id, 'observed', $proof);
        $this->journal->observeRestored($incident['journal'], $proof['incident']);
    }

    /** @return array<string,mixed> */
    private function site(ModuleOperationLock $lock, string $id): array
    {
        $site = (new InstallationState(base_path('storage/app/setup/installed.json')))->data();
        if (($site['phase'] ?? null) !== 'installed' || ($site['legacy'] ?? false)
            || !$lock->exclusive || $lock->writersClosedFor() !== $id
        ) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }

        return $site;
    }

    /** @param array<string,mixed> $site
     * @return array<string,mixed>
     */
    private function source(ModuleOperationLock $lock, string $id, array $site): array
    {
        $record = $lock->restoreRecord($id, 'source');
        if (($record['version'] ?? null) !== 1 || $record['operation'] !== $id || $record['installation'] !== $site['id']
            || $record['database'] !== DeploymentSnapshot::database($site) || !AssetRules::validDigest($record['databaseState'])
        ) {
            throw new ModuleBootFailure('extension_restore_capture_unavailable');
        }

        return $record;
    }

    /** @return array<string,mixed> */
    private function pins(): array
    {
        $pins = [
            'release' => env('CMS_EXTENSION_RELEASE_SHA256'),
            'assets' => env('CMS_ASSET_GENERATION'),
            'registry' => env('CMS_COMPONENT_REGISTRY_SHA256'),
        ];
        $selection = (new ThemeState())->active();
        if (count(array_filter($pins, AssetRules::validDigest(...))) !== 3 || $selection['asset_generation'] !== $pins['assets']) {
            throw new ModuleBootFailure('extension_restore_source_mismatch');
        }

        return $pins + ['theme' => DeploymentSnapshot::theme($selection), 'pages' => DeploymentSnapshot::pages()];
    }
}
