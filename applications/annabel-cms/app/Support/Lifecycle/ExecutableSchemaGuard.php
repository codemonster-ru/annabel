<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Closure;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as Action;
use Codemonster\Database\ExecutableStepPhase as Phase;
use RuntimeException;

final class ExecutableSchemaGuard
{
    private Phase $next = Phase::BeforeLoad;
    private ?string $current = null;

    /**
     * @param array<string,array{path:string,digest:string}> $files
     * @param Closure(ConnectionInterface):void $authorize
     */
    public function __construct(
        private readonly Action $action,
        private readonly string $root,
        private readonly array $files,
        private readonly Closure $authorize,
    ) {
    }

    public function __invoke(Action $action, Phase $phase, ConnectionInterface $connection, string $identity, string $file): void
    {
        if ($action !== $this->action || $phase !== $this->next
            || ($phase !== Phase::BeforeLoad && $identity !== $this->current)
        ) {
            throw new RuntimeException('schema_step_phase_mismatch');
        }
        ($this->authorize)($connection);
        $expected = $this->files[$identity] ?? null;
        if ($expected === null || $file !== $expected['path'] || basename($file, '.php') !== $identity
            || !str_starts_with($file, $this->root . '/')
        ) {
            throw new RuntimeException('schema_step_identity_mismatch');
        }
        clearstatcache(true);
        $relative = substr($file, strlen($this->root) + 1);
        if (ArtifactIntegrity::path($this->root, $relative) !== $file || hash_file('sha256', $file) !== $expected['digest']) {
            throw new RuntimeException('schema_step_bytes_changed');
        }

        $this->next = match ($phase) {
            Phase::BeforeLoad => Phase::BeforeExecute,
            Phase::BeforeExecute => Phase::AfterExecute,
            Phase::AfterExecute => $action === Action::Seed ? Phase::BeforeLoad : Phase::BeforeHistoryWrite,
            Phase::BeforeHistoryWrite => Phase::BeforeLoad,
        };
        $this->current = $this->next === Phase::BeforeLoad ? null : $identity;
    }
}
