<?php

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Lifecycle\DeploymentTransition;
use Codemonster\Cms\Support\Lifecycle\WriterFence;

final class ModuleOperationLock
{
    /** @var resource */
    private $handle;

    private readonly ?WriterFence $fence;

    public function __construct(private readonly string $base, public readonly bool $exclusive, bool $useInstallationFence = true)
    {
        $configured = $useInstallationFence ? env('CMS_EXTENSION_LIFECYCLE_DIR') : null;
        $this->fence = $configured === null ? null : new WriterFence((string) $configured);
        if ($this->fence !== null) {
            $handle = @fopen($this->fence->lockPath(), 'rb');
        } else {
            $directory = $base . '/storage/app';
            if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))
                || realpath($directory) !== $directory
            ) {
                throw new ModuleBootFailure('module_lock_unavailable');
            }
            $file = $directory . '/module-operation.lock';
            if (is_link($file) || (!is_file($file) && file_exists($file))) {
                throw new ModuleBootFailure('module_lock_unavailable');
            }
            $handle = @fopen($file, 'c+b');
        }
        if ($handle === false) {
            throw new ModuleBootFailure('module_lock_unavailable');
        }
        $stat = fstat($handle);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
            || !flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)
        ) {
            fclose($handle);
            throw new ModuleBootFailure('module_operation_busy');
        }
        $this->handle = $handle;
    }

    public function writersClosedFor(): ?string
    {
        return $this->fence?->closedFor();
    }

    public function hasInstallationFence(): bool
    {
        return $this->fence !== null;
    }

    public function requireWritersClosed(): void
    {
        if ($this->writersClosedFor() === null) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
    }

    public function requireWritersOpen(): void
    {
        if ($this->writersClosedFor() !== null) {
            throw new ModuleBootFailure('extension_writers_closed');
        }
    }

    public function closeWriters(string $operationId): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
        $this->fence->close($operationId);
    }

    /** @return array{plan:string,checkpoint:string,backup:string}|null */
    public function recovery(string $operationId): ?array
    {
        return $this->fence?->recovery($operationId);
    }

    public function bindRecovery(string $id, string $plan, string $checkpoint, string $backup): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
        $this->fence->bindRecovery($id, $plan, $checkpoint, $backup);
    }

    public function stageTransition(string $bytes): string
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_transition_stage_unavailable');
        }

        return $this->fence->stageTransition($bytes);
    }

    public function stagedTransition(string $digest): ?DeploymentTransition
    {
        return $this->fence?->stagedTransition($digest);
    }

    public function bindTransition(string $id, string $plan, string $digest): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_transition_binding_invalid');
        }
        $transition = $this->stagedTransition($digest);
        if ($transition === null) {
            throw new ModuleBootFailure('extension_transition_not_staged');
        }
        ParticipationContext::transition($this->base, $transition);
        $this->fence->bindTransition($id, $plan, $digest);
    }

    public function boundTransition(string $id, string $plan): ?DeploymentTransition
    {
        return $this->fence?->boundTransition($id, $plan);
    }

    /** @param array<string,mixed> $record */
    public function writeRestoreRecord(string $id, string $step, array $record): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $this->fence->writeRestoreRecord($id, $step, $record);
    }

    /** @return array<string,mixed>|null */
    public function restoreRecord(string $id, string $step): ?array
    {
        return $this->fence?->restoreRecord($id, $step);
    }

    public function reopenRestored(string $id): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $this->fence->openRestored($id);
    }

    public function faqLedger(string $id): string
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }

        return $this->fence->faqLedger($id);
    }

    public function quarantine(string $operationId): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
        $this->fence->quarantine($operationId);
    }

    public function reopenWriters(string $operationId): void
    {
        if (!$this->exclusive || $this->fence === null) {
            throw new ModuleBootFailure('extension_writer_fence_unavailable');
        }
        $this->fence->open($operationId);
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}
