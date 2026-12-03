<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Database\Contracts\ConnectionInterface;

final class CurrentRollForward
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly OperationJournal $journal,
        private readonly ModuleManager $modules,
        private readonly TransitionTarget $target,
    ) {
    }

    /** @param array<string,mixed> $backup */
    public function capture(ModuleOperationLock $lock, string $id, int $revision, array $backup, string $digest): void
    {
        $attempt = $this->uncertain($id, $revision);
        if ($digest === $attempt->row['backup_reference']) {
            throw new ModuleBootFailure('extension_restore_live_writes_possible');
        }
        $state = RecoveryDatabaseState::fingerprint($this->db->getPdo());
        if (!DeploymentTransition::shape($backup, ['operation', 'fingerprint', 'backup_sha256', 'database_state', 'writers_stopped', 'restore_checked'])
            || $backup['operation'] !== $id || $backup['fingerprint'] !== $attempt->row['fingerprint']
            || $backup['backup_sha256'] !== $digest || $backup['database_state'] !== $state
            || $backup['writers_stopped'] !== true || $backup['restore_checked'] !== true
        ) {
            throw new ModuleBootFailure('extension_roll_forward_backup_mismatch');
        }
        $pages = DeploymentSnapshot::pages();
        $this->target->installed($attempt->manifest, currentPages: $pages);
        $lock->writeRestoreRecord($id, 'current', [
            'version' => 1,
            'attempt' => $id,
            'revision' => $revision,
            'manifest' => $attempt->manifest->digest,
            'snapshot' => $state,
            'pages' => $pages,
            'backup' => $digest,
        ]);
    }

    /** @param array<string,mixed> $readiness */
    public function reopen(ModuleOperationLock $lock, string $id, int $revision, array $readiness, ?string $ca): void
    {
        $attempt = $this->uncertain($id, $revision);
        $current = $lock->restoreRecord($id, 'current');
        $pins = $attempt->manifest->description()['target'];
        $expected = [
            'id' => $id, 'installation' => $attempt->row['installation_id'], 'fingerprint' => $attempt->row['fingerprint'],
            'manifest' => $attempt->manifest->digest, 'release' => $pins['release'], 'generation' => $pins['assets'],
            'registry' => $pins['registry'], 'public' => 200, 'admin' => 200, 'setup' => 404,
        ];
        ksort($readiness);
        ksort($expected);
        if (($current['version'] ?? null) !== 1 || $current['attempt'] !== $id || $current['revision'] !== $revision
            || $current['manifest'] !== $attempt->manifest->digest || !AssetRules::validDigest($current['pages'])
            || !AssetRules::validDigest($current['backup']) || $current['backup'] === $attempt->row['backup_reference']
            || $lock->restoreRecord($id, 'roll-forward-authorized') !== null || $readiness !== $expected
            || $current['snapshot'] !== RecoveryDatabaseState::fingerprint($this->db->getPdo())
        ) {
            throw new ModuleBootFailure('extension_roll_forward_snapshot_mismatch');
        }
        $this->target->assets($attempt->manifest, $ca);
        $this->target->installed($attempt->manifest, currentPages: $current['pages']);
        $proof = hash('sha256', AssetRules::encode([$current, $expected]));
        $installation = $attempt->row['installation_id'];
        $lock->writeRestoreRecord($id, 'roll-forward-authorized', ['proof' => $proof]);
        $this->journal->record($installation, $id, $revision++, OperationPhase::Verified, 'current_roll_forward_verified', $proof);
        $this->journal->record($installation, $id, $revision++, OperationPhase::Verified, 'current_reopen_authorized', $proof);
        $lock->reopenWriters($id);
        if ($lock->writersClosedFor() !== null) {
            throw new ModuleBootFailure('extension_reopen_unverified');
        }
        $this->journal->record($installation, $id, $revision, OperationPhase::Completed, 'current_reopen_observed', $proof);
        $lock->writeRestoreRecord($id, 'roll-forward-observed', ['proof' => $proof]);
    }

    private function uncertain(string $id, int $revision): TransitionAttempt
    {
        return TransitionAttempt::require($this->journal, $this->modules, $id, $revision, 'reopen_authorized', OperationPhase::Verified);
    }
}
