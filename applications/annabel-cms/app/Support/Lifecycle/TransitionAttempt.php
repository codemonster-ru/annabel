<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Installation\InstallationState;

final readonly class TransitionAttempt
{
    /** @param array<string,mixed> $row */
    private function __construct(public array $row, public DeploymentTransition $manifest, public string $checkpoint)
    {
    }

    /**
     * Resolve an operation-specific effect while holding the exclusive fence lock.
     * The previous checkpoint is the only allowed predecessor for that effect.
     */
    /** @param string|list<string> $previous */
    public static function require(
        OperationJournal $journal,
        ModuleManager $modules,
        string $id,
        int $revision,
        string|array $previous,
        OperationPhase $phase = OperationPhase::Applying,
    ): self {
        $state = (new InstallationState(base_path('storage/app/setup/installed.json')))->data();
        if (($state['phase'] ?? null) !== 'installed' || ($state['legacy'] ?? false)
            || !$modules->hasExclusiveLock() || $modules->writersClosedFor() !== $id
        ) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $row = $journal->find($state['id'], $id);
        if ($row === null || (int) $row['revision'] !== $revision || $row['phase'] !== $phase->value
            || $row['active_installation_id'] !== $state['id'] || $row['extension_kind'] !== 'module'
        ) {
            throw new ModuleBootFailure('extension_transition_checkpoint_conflict');
        }
        $manifest = $modules->boundTransition($id, $row['fingerprint']);
        $plan = json_decode($row['plan'], true, 16, JSON_THROW_ON_ERROR);
        $receipts = $row['receipts'] === null ? [] : json_decode($row['receipts'], true, 8, JSON_THROW_ON_ERROR);
        $last = end($receipts);
        $description = $manifest?->description();
        $backup = $modules->recoveryReceipt($id);
        if ($manifest === null || $manifest->digest !== ($plan['observations']['manifest'] ?? null)
            || $description['installation'] !== $state['id'] || $description['database'] !== DeploymentSnapshot::database($state)
            || $description['module'] !== $row['extension_id'] || $description['action'] !== $row['operation']
            || $backup === null || $backup['checkpoint'] !== $row['recovery_point'] || $backup['backup'] !== $row['backup_reference']
            || !in_array($last['step'] ?? null, (array) $previous, true)
        ) {
            throw new ModuleBootFailure('extension_transition_checkpoint_conflict');
        }
        DeploymentSnapshot::assertRelease($description['target']);
        $owner = $description['target']['owner'];
        ParticipationContext::checkWithdrawal(base_path(), 'module', $description['module'], $owner['version'], $owner['digest']);
        $theme = $description['target']['theme'];
        ParticipationContext::checkWithdrawal(base_path(), 'theme', $theme['id'], $theme['version'], $theme['digest']);

        return new self($row, $manifest, $last['step']);
    }

    public function observe(OperationJournal $journal, string $step): void
    {
        $journal->record(
            $this->row['installation_id'],
            $this->row['operation_id'],
            (int) $this->row['revision'],
            OperationPhase::Applying,
            $step,
            $this->manifest->digest,
        );
    }
}
