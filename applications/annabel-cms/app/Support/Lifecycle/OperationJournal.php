<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Database\Contracts\ConnectionInterface;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use RuntimeException;

final class OperationJournal
{
    private const TABLE = 'extension_operations';

    public function __construct(private readonly ConnectionInterface $db, private readonly ClockInterface $clock)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(string $installation, string $operationId): ?array
    {
        return $this->db->table(self::TABLE)->where('operation_id', $operationId)
            ->where('installation_id', $installation)->first();
    }

    /** @return array<string,mixed>|null */
    public function active(string $installation): ?array
    {
        return $this->db->table(self::TABLE)->where('active_installation_id', $installation)->first();
    }

    /** Caller holds the installation lock for the guarded management step. */
    public function requireNoInitialParticipation(string $installation, ModuleOperationLock $lock): void
    {
        $closed = $lock->writersClosedFor();
        if (($closed !== null && $lock->restoreRecord($closed, 'participation-source') !== null)
            || ($this->active($installation)['extension_kind'] ?? null) === 'participation'
        ) {
            throw new ModuleBootFailure('participation_initial_lifecycle_required');
        }
    }

    public function observedRevision(string $installation, string $kind, string $extension): string
    {
        $row = $this->db->table(self::TABLE)->select(['id', 'revision'])
            ->where('installation_id', $installation)->where('extension_kind', $kind)->where('extension_id', $extension)
            ->orderBy('id', 'desc')->first();

        return $row === null ? '0' : $row['id'] . ':' . $row['revision'];
    }

    public function prepare(
        OperationPlan $plan,
        string $operationId,
        string $actor,
        ?string $recoveryPoint = null,
        ?string $backupReference = null,
    ): void {
        $participation = $plan->kind === 'participation';
        $actorPattern = $participation ? '/\Auid:(?:0|[1-9][0-9]{0,8})\z/D' : '/\A[1-9][0-9]{0,19}\z/D';
        if ($plan->blockers !== [] || !preg_match('/\A[a-f0-9]{32}\z/D', $operationId)
            || !preg_match($actorPattern, $actor)
            || ($recoveryPoint !== null && !AssetRules::validDigest($recoveryPoint))
            || ($backupReference !== null && !AssetRules::validDigest($backupReference))
        ) {
            throw new RuntimeException('extension_intent_invalid');
        }
        $now = $this->now();
        if (!$this->db->table(self::TABLE)->insert([
            'operation_id' => $operationId,
            'installation_id' => $plan->installation,
            'active_installation_id' => $plan->installation,
            'actor_id' => $actor,
            'actor_authority' => $participation ? 'deployment_operator' : 'superadministrator',
            'extension_kind' => $plan->kind,
            'extension_id' => $plan->extension,
            'operation' => $plan->action,
            'fingerprint' => $plan->fingerprint(),
            'correlation_id' => $operationId,
            'plan' => json_encode($plan->preview(), JSON_THROW_ON_ERROR),
            'revision' => 1,
            'phase' => OperationPhase::Prepared->value,
            'recovery_point' => $recoveryPoint,
            'backup_reference' => $backupReference,
            'created_at' => $now,
            'updated_at' => $now,
        ])) {
            throw new RuntimeException('extension_journal_unavailable');
        }
    }

    /**
     * The matching SQL restore rewinds the journal itself. Recreate only
     * the terminal summary after the external incident and reopen are durable.
     *
     * @param array<string,mixed> $incident
     */
    public function observeRestored(array $incident, string $evidence): void
    {
        $now = $this->now();
        $receipts = json_decode($incident['receipts'] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
        $receipts[] = ['step' => 'restored_source_reopen', 'evidence' => $evidence, 'phase' => OperationPhase::Aborted->value, 'at' => $now];
        $identity = array_intersect_key($incident, array_flip([
            'operation_id', 'installation_id', 'actor_id', 'actor_authority',
            'extension_kind', 'extension_id', 'operation', 'fingerprint', 'correlation_id',
            'plan', 'recovery_point', 'backup_reference', 'created_at',
        ]));
        if (!AssetRules::validDigest($evidence) || !$this->db->table(self::TABLE)->insert($identity + [
            'active_installation_id' => null,
            'revision' => (int) $incident['revision'] + 1,
            'phase' => OperationPhase::Aborted->value,
            'receipts' => json_encode($receipts, JSON_THROW_ON_ERROR),
            'updated_at' => $now,
            'finished_at' => $now,
        ])) {
            throw new RuntimeException('extension_journal_unavailable');
        }
    }

    /**
     * Appends a checkpoint to the current attempt under a revision guard.
     * Call after verifying authority and taking the installation lock.
     */
    public function record(
        string $installation,
        string $operationId,
        int $expectedRevision,
        OperationPhase $next,
        string $step,
        ?string $evidence = null,
        ?string $failureCategory = null,
    ): void {
        $row = $this->find($installation, $operationId);
        $current = $row === null ? null : OperationPhase::tryFrom($row['phase']);
        if ($row === null || (int) $row['revision'] !== $expectedRevision || !$current?->permits($next)
            || !preg_match('/\A[a-z][a-z0-9_]{0,47}\z/D', $step)
            || ($evidence !== null && !AssetRules::validDigest($evidence))
            || ($failureCategory !== null && !preg_match('/\A[a-z][a-z0-9_]{0,47}\z/D', $failureCategory))
        ) {
            throw new RuntimeException('extension_checkpoint_conflict');
        }

        $receipts = $row['receipts'] === null ? [] : json_decode($row['receipts'], true, 8, JSON_THROW_ON_ERROR);
        $now = $this->now();
        $receipts[] = ['step' => $step, 'evidence' => $evidence, 'phase' => $next->value, 'at' => $now];
        if ($this->db->table(self::TABLE)->where('operation_id', $operationId)
            ->where('active_installation_id', $installation)->where('revision', $expectedRevision)
            ->where('phase', $current->value)->update([
                'revision' => $expectedRevision + 1,
                'phase' => $next->value,
                'receipts' => json_encode($receipts, JSON_THROW_ON_ERROR),
                'failure_category' => $failureCategory,
                'active_installation_id' => $next->terminal() ? null : $installation,
                'updated_at' => $now,
                'finished_at' => $next->terminal() ? $now : null,
            ]) !== 1
        ) {
            throw new RuntimeException('extension_checkpoint_conflict');
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
