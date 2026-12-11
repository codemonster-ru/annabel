<?php

namespace Codemonster\Queue;

use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\Contracts\QueryBuilderInterface;
use Codemonster\DateTime\SystemClock;
use Codemonster\Queue\Contracts\JobInterface;
use Codemonster\Queue\Contracts\JobOptionsInterface;
use Codemonster\Queue\Contracts\WorkableQueueInterface;
use PDO;
use Psr\Clock\ClockInterface;
use WeakMap;

class DatabaseQueue implements WorkableQueueInterface
{
    protected ClockInterface $clock;

    /** @var WeakMap<QueuedJob, string>|null */
    private ?WeakMap $reservationTokens = null;

    public function __construct(
        protected ConnectionInterface $connection,
        protected string $connectionName = 'database',
        protected string $table = 'jobs',
        protected string $failedTable = 'failed_jobs',
        protected int $retryAfter = 60,
        protected int $maxAttempts = 3,
        protected ?JobSerializer $serializer = null,
        ?ClockInterface $clock = null,
    ) {
        $this->table = $this->normalizeTable($table);
        $this->failedTable = $this->normalizeTable($failedTable);
        $this->retryAfter = max(1, $retryAfter);
        $this->maxAttempts = max(1, $maxAttempts);
        $this->serializer ??= new JobSerializer();
        $this->clock = $clock ?? new SystemClock();
    }

    public function push(JobInterface $job, ?string $queue = null): JobResult
    {
        $queue = $this->normalizeQueue($queue);
        $maxAttempts = $job instanceof JobOptionsInterface
            ? max(1, $job->maxAttempts())
            : $this->maxAttempts;
        $now = $this->now();
        $id = (string) $this->connection->table($this->table)->insertGetId([
            'queue' => $queue,
            'payload' => $this->serializer()->serialize($job),
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'reserved_at' => null,
            'reservation_token' => null,
            'available_at' => $now,
            'created_at' => $now,
        ]);

        return new JobResult($id, $this->connectionName, $queue, false);
    }

    public function pop(?string $queue = null): ?QueuedJob
    {
        $queue = $this->normalizeQueue($queue);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $row = $this->candidate($queue);

            if (!$row) {
                return null;
            }

            $id = $row['id'] ?? null;
            $attempts = $row['attempts'] ?? null;
            if ((!is_int($id) && !is_string($id)) || (!is_int($attempts) && !is_string($attempts))) {
                throw new QueueException('Queued row contains invalid metadata.');
            }

            $now = $this->now();
            $claimedAttempts = (int) $attempts + 1;
            $token = bin2hex(random_bytes(16));
            $affected = $this->eligibleJobs($queue, $now)
                ->where('id', $id)
                ->where('attempts', $attempts)
                ->update([
                    'reserved_at' => $now,
                    'attempts' => $claimedAttempts,
                    'reservation_token' => $token,
                ]);

            if ($affected !== 1) {
                continue;
            }

            $reserved = $this->connection->table($this->table)
                ->where('id', $id)
                ->where('queue', $queue)
                ->where('attempts', $claimedAttempts)
                ->where('reserved_at', $now)
                ->where('reservation_token', $token)
                ->first();

            if (!$reserved || ($reserved['reservation_token'] ?? null) !== $token) {
                return null;
            }

            $job = $this->restore($reserved);
            if ($job->id() !== (string) $id
                || $job->queue() !== $reserved['queue']
                || $job->attempts() !== $claimedAttempts) {
                throw new QueueException('SQL queue restore must return a job for its current reservation.');
            }

            $this->bindReservation($job, $token);

            return $job;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function candidate(string $queue): ?array
    {
        // Require the new column even when the table has no eligible rows.
        return $this->eligibleJobs($queue, $this->now())
            ->select('*', 'reservation_token')
            ->orderBy('id')
            ->first();
    }

    private function eligibleJobs(string $queue, int $now): QueryBuilderInterface
    {
        return $this->connection
            ->table($this->table)
            ->where('queue', $queue)
            ->where('available_at', '<=', $now)
            ->whereRaw('(reserved_at IS NULL OR reserved_at <= ?)', [$this->expiredAt($now)]);
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function restore(array $row): QueuedJob
    {
        $payload = $row['payload'] ?? null;
        if (!is_string($payload)) {
            throw new QueueException('Queued payload must be a string.');
        }
        $id = $row['id'] ?? null;
        $queue = $row['queue'] ?? null;
        $attempts = $row['attempts'] ?? null;
        $maxAttempts = $row['max_attempts'] ?? null;

        if ((!is_string($id) && !is_int($id))
            || !is_string($queue)
            || (!is_int($attempts) && !is_string($attempts))
            || (!is_int($maxAttempts) && !is_string($maxAttempts))
            || (int) $maxAttempts < 1) {
            throw new QueueException('Queued row contains invalid metadata.');
        }

        $token = $row['reservation_token'] ?? null;
        if (!is_string($token) || preg_match('/^[0-9a-f]{32}$/D', $token) !== 1) {
            throw new QueueException('Queued row does not contain a valid reservation token.');
        }

        $job = new QueuedJob(
            (string) $id,
            $this->connectionName,
            $queue,
            $this->serializer()->deserialize($payload),
            (int) $attempts,
            (int) $maxAttempts,
            function (QueuedJob $job): void {
                $this->delete($job);
            },
            function (QueuedJob $job, int $delay): void {
                $this->release($job, $delay);
            },
            function (QueuedJob $job, ?\Throwable $exception): void {
                $this->fail($job, $exception);
            },
        );

        $this->bindReservation($job, $token);

        return $job;
    }

    private function bindReservation(QueuedJob $job, string $token): void
    {
        $this->reservationTokens ??= new WeakMap();
        if (($this->reservationTokens[$job] ?? $token) !== $token) {
            throw new QueueException('SQL queue restore must return a job bound to its current reservation.');
        }

        $this->reservationTokens[$job] = $token;
    }

    protected function delete(QueuedJob $job): void
    {
        $this->reservation($job)->delete();
    }

    protected function release(QueuedJob $job, int $delay): void
    {
        $this->reservation($job)->update([
            'reserved_at' => null,
            'reservation_token' => null,
            'available_at' => $this->now() + max(0, $delay),
        ]);
    }

    protected function fail(QueuedJob $job, ?\Throwable $exception): void
    {
        $this->settleAtomically(function () use ($job, $exception): void {
            $mysql = $this->connection->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if (!$mysql) {
                // Acquire the SQLite writer lock without touching any rows or firing triggers.
                $this->connection->statement(sprintf(
                    'UPDATE %s SET reserved_at = reserved_at WHERE 1 = 0',
                    $this->wrapTable($this->table),
                ));
            }

            if (!$this->lockedJobExists($this->reservation($job), $mysql)) {
                return;
            }

            // Connection::update returns the affected row count for a write statement.
            $inserted = $this->connection->update(
                sprintf(
                    'INSERT INTO %s (`connection`, `queue`, `payload`, `exception`, `failed_at`) VALUES (?, ?, ?, ?, ?)',
                    $this->wrapTable($this->failedTable),
                ),
                [
                    $job->connection(),
                    $job->queue(),
                    $this->serializer()->serialize($job->job()),
                    $exception ? $exception::class . ': ' . $exception->getMessage() : null,
                    $this->now(),
                ],
            );

            if ($inserted !== 1) {
                throw new QueueException('Queue failure settlement must insert exactly one failed job.');
            }

            $this->delete($job);
            $jobRow = $this->connection->table($this->table)->where('id', $job->id());
            if ($this->lockedJobExists($jobRow, $mysql)) {
                throw new QueueException('Queue failure settlement could not remove the live job.');
            }
        });
    }

    private function lockedJobExists(QueryBuilderInterface $query, bool $mysql): bool
    {
        if (!$mysql) {
            return $query->exists();
        }

        // A locking read sees the current row even if the caller opened an older snapshot.
        $query->select('id')->limit(1);

        return $this->connection->selectOne($query->toSql() . ' FOR UPDATE', $query->getBindings()) !== null;
    }

    private function reservation(QueuedJob $job): QueryBuilderInterface
    {
        $token = $this->reservationTokens[$job] ?? null;
        if ($token === null) {
            throw new QueueException('SQL queue job is not bound to a reservation.');
        }

        return $this->connection->table($this->table)
            ->where('id', $job->id())
            ->where('queue', $job->queue())
            ->where('attempts', $job->attempts())
            ->where('reservation_token', $token)
            ->whereNotNull('reserved_at');
    }

    private function settleAtomically(\Closure $settle): void
    {
        if (!$this->connection->getPdo()->inTransaction()) {
            $this->connection->transaction($settle);

            return;
        }

        $this->settleAtSavepoint($settle);
    }

    private function settleAtSavepoint(\Closure $settle): void
    {
        $savepoint = 'annabel_queue_' . bin2hex(random_bytes(8));
        $this->connection->statement("SAVEPOINT $savepoint");

        try {
            $settle();
        } catch (\Throwable $exception) {
            if ($this->connection->getPdo()->inTransaction()) {
                $this->connection->statement("ROLLBACK TO SAVEPOINT $savepoint");
                $this->connection->statement("RELEASE SAVEPOINT $savepoint");
            }

            throw $exception;
        }

        $this->connection->statement("RELEASE SAVEPOINT $savepoint");
    }

    protected function normalizeQueue(?string $queue): string
    {
        return is_string($queue) && $queue !== '' ? $queue : 'default';
    }

    protected function normalizeTable(string $table): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new QueueException("Invalid queue table name [{$table}].");
        }

        return $table;
    }

    protected function wrapTable(string $table): string
    {
        return '`' . $table . '`';
    }

    protected function expiredAt(int $now): int
    {
        return $now - $this->retryAfter;
    }

    protected function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    protected function serializer(): JobSerializer
    {
        if (!$this->serializer) {
            $this->serializer = new JobSerializer();
        }

        return $this->serializer;
    }
}
