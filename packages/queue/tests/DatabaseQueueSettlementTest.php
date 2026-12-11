<?php

namespace Codemonster\Queue\Tests;

use Closure;
use Codemonster\Database\Connection;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\DateTime\FrozenClock;
use Codemonster\Queue\Contracts\JobInterface;
use Codemonster\Queue\DatabaseQueue;
use Codemonster\Queue\FailedJobRepository;
use Codemonster\Queue\JobSerializer;
use Codemonster\Queue\QueuedJob;
use Codemonster\Queue\QueueException;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseQueueSettlementTest extends TestCase
{
    private QueueInterleavingConnection $writer;
    private Connection $observer;
    private string $jobs;
    private string $failed;
    private string $references;
    private ?string $sqlitePath = null;
    private bool $mysql = false;

    protected function setUp(): void
    {
        $configPath = getenv('ANNABEL_QUEUE_TEST_MYSQL_CONFIG');
        $this->mysql = $configPath !== false;
        if ($this->mysql) {
            self::assertIsString($configPath);
            $json = file_get_contents($configPath);
            self::assertIsString($json);
            $config = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($config);
            self::assertSame('mysql', $config['driver'] ?? null);
            $config = [
                'driver' => 'mysql',
                'host' => $config['host'] ?? null,
                'port' => $config['port'] ?? null,
                'database' => $config['database'] ?? null,
                'username' => $config['username'] ?? null,
                'password' => $config['password'] ?? null,
            ];
        } else {
            $path = tempnam(sys_get_temp_dir(), 'annabel-queue-');
            self::assertIsString($path);
            $this->sqlitePath = $path;
            $config = ['driver' => 'sqlite', 'database' => $path];
        }

        $suffix = bin2hex(random_bytes(6));
        $this->jobs = 'jobs_' . $suffix;
        $this->failed = 'failed_jobs_' . $suffix;
        $this->references = 'job_references_' . $suffix;
        $this->writer = new QueueInterleavingConnection($config);
        $this->observer = new Connection($config);
        if (!$this->mysql) {
            $this->writer->statement('PRAGMA foreign_keys = ON');
        }
        $id = $this->mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $engine = $this->mysql ? ' ENGINE=InnoDB' : '';
        $this->createJobsTable();
        $this->writer->statement("CREATE TABLE `{$this->failed}` (id $id, `connection` VARCHAR(255) NOT NULL, queue VARCHAR(255) NOT NULL, payload LONGTEXT NOT NULL, exception TEXT NULL, failed_at INTEGER NOT NULL, CONSTRAINT queue_test_insert_guard CHECK (exception <> 'RuntimeException: fixture write rejected'))$engine");
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            if ($this->writer->getPdo()->inTransaction()) {
                $this->writer->rollBack();
            }

            $this->writer->statement("DROP TABLE IF EXISTS `{$this->references}`");
            $this->writer->statement("DROP TABLE IF EXISTS `{$this->failed}`");
            $this->writer->statement("DROP TABLE IF EXISTS `{$this->jobs}`");
        }

        if ($this->sqlitePath !== null) {
            unset($this->observer, $this->writer);
            unlink($this->sqlitePath);
        }
    }

    public function test_stale_handles_cannot_settle_a_newer_reservation_or_an_admin_retry(): void
    {
        $queue = $this->queue($this->writer);
        $queue->push(new SettlementTestJob(), 'emails');
        $old = $queue->pop('emails');
        self::assertNotNull($old);

        $latest = $this->queue($this->observer, 1)->pop('emails');
        self::assertNotNull($latest);
        self::assertSame($old->id(), $latest->id());
        self::assertSame(2, $latest->attempts());

        $pending = $this->observer->table($this->jobs)->first();
        self::assertNotNull($pending);
        $old->delete();
        $old->release(300);
        $old->fail();
        self::assertSame([$pending], $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());

        $latest->fail(new RuntimeException('worker failed'));
        $latest->fail();
        self::assertSame(0, $this->observer->table($this->jobs)->count());

        $failed = new FailedJobRepository($this->observer, $this->jobs, $this->failed, clock: $this->clock(1));
        $records = $failed->all();
        self::assertCount(1, $records);
        self::assertSame('RuntimeException: worker failed', $records[0]->exception());
        self::assertTrue($failed->retry($records[0]->id()));
        $retried = $this->queue($this->writer, 1)->pop('emails');
        self::assertNotNull($retried);
        self::assertNotSame($latest->id(), $retried->id());
        self::assertSame(1, $retried->attempts());

        $old->delete();
        $old->release(300);
        $old->fail();
        self::assertSame(1, $this->observer->table($this->jobs)->count());
        self::assertSame([], $failed->all());
    }

    public function test_released_handle_cannot_settle_a_pending_or_same_second_reclaimed_job(): void
    {
        $old = $this->claim();
        $old->release();

        $pending = $this->observer->table($this->jobs)->first();
        self::assertNotNull($pending);
        self::assertNull($pending['reserved_at']);
        $old->release(300);
        $old->delete();
        $old->fail();
        self::assertSame([$pending], $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());

        $retried = $this->queue($this->observer)->pop();
        self::assertNotNull($retried);
        self::assertSame(2, $retried->attempts());
        $old->delete();
        $old->release(300);
        $old->fail();
        self::assertNotNull($this->observer->table($this->jobs)->whereNotNull('reserved_at')->first());
        self::assertSame(0, $this->observer->table($this->failed)->count());
        $retried->delete();
        self::assertSame(0, $this->observer->table($this->jobs)->count());
    }

    public function test_claim_rechecks_attempt_after_another_worker_claims_and_releases(): void
    {
        $queue = $this->queue($this->writer);
        $queue->push(new SettlementTestJob());
        $this->writer->beforeUpdate = function (): void {
            $this->writer->beforeUpdate = null;
            $other = $this->queue($this->observer)->pop();
            self::assertNotNull($other);
            self::assertSame(1, $other->attempts());
            $other->release();
        };
        $affectedRows = [];
        $this->writer->afterUpdate = static function (int $affected) use (&$affectedRows): void {
            $affectedRows[] = $affected;
        };

        $job = $queue->pop();

        self::assertSame([0, 1], $affectedRows);
        self::assertNotNull($job);
        self::assertSame(2, $job->attempts());
    }

    public function test_claim_cannot_hydrate_a_reservation_reclaimed_before_the_read(): void
    {
        $queue = $this->queue($this->writer);
        $queue->push(new SettlementTestJob());
        $this->writer->afterUpdate = function (int $affected): void {
            $this->writer->afterUpdate = null;
            self::assertSame(1, $affected);
            $other = $this->queue($this->observer, 1)->pop();
            self::assertNotNull($other);
            self::assertSame(2, $other->attempts());
        };

        self::assertNull($queue->pop());
        self::assertSame(1, $this->observer->table($this->jobs)->where('attempts', 2)->count());
    }

    public function test_delete_error_cannot_create_a_failed_record(): void
    {
        $job = $this->claim();
        $id = $this->mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $engine = $this->mysql ? ' ENGINE=InnoDB' : '';
        $this->writer->statement("CREATE TABLE `{$this->references}` (job_id $id NOT NULL, FOREIGN KEY (job_id) REFERENCES `{$this->jobs}` (id))$engine");
        $this->writer->table($this->references)->insert(['job_id' => $job->id()]);

        $this->assertSettlementRejected($job, 'foreign key constraint');
        self::assertSame(1, $this->observer->table($this->jobs)->count());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_insert_error_rolls_back_the_live_removal_and_allows_retry(): void
    {
        $job = $this->claim();
        $before = $this->observer->table($this->jobs)->get();
        $this->assertSettlementRejected($job, 'queue_test_insert_guard', new RuntimeException('fixture write rejected'));
        self::assertSame($before, $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());

        $job->fail();
        self::assertSame(0, $this->observer->table($this->jobs)->count());
        self::assertSame(1, $this->observer->table($this->failed)->count());
    }

    public function test_failed_insert_in_outer_transaction_preserves_caller_writes(): void
    {
        $job = $this->claim();
        $before = $this->observer->table($this->jobs)->get();
        $this->writer->beginTransaction();
        $this->queue($this->writer)->push(new SettlementTestJob());

        $this->assertSettlementRejected($job, 'queue_test_insert_guard', new RuntimeException('fixture write rejected'));
        self::assertTrue($this->writer->getPdo()->inTransaction());
        self::assertSame($before, $this->observer->table($this->jobs)->get());
        $this->writer->commit();
        self::assertSame(2, $this->observer->table($this->jobs)->count());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_outer_rollback_cancels_both_writes_of_nested_settlement(): void
    {
        $job = $this->claim();
        $before = $this->observer->table($this->jobs)->get();
        $this->writer->beginTransaction();
        $job->fail();

        self::assertTrue($this->writer->getPdo()->inTransaction());
        self::assertSame(0, $this->writer->table($this->jobs)->count());
        self::assertSame(1, $this->writer->table($this->failed)->count());
        self::assertSame($before, $this->observer->table($this->jobs)->get());
        $this->writer->rollBack();

        self::assertSame($before, $this->writer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_sqlite_trigger_that_skips_failed_insert_does_not_lose_the_live_job(): void
    {
        if ($this->mysql) {
            self::markTestSkipped('SQLite trigger behavior.');
        }

        $job = $this->claim();
        $before = $this->observer->table($this->jobs)->get();
        $this->writer->statement("CREATE TRIGGER skip_failed_insert BEFORE INSERT ON `{$this->failed}` BEGIN SELECT RAISE(IGNORE); END");

        try {
            $job->fail();
            self::fail('Expected queue settlement to reject a skipped insert.');
        } catch (QueueException $exception) {
            self::assertStringContainsString('insert exactly one failed job', $exception->getMessage());
        }

        self::assertSame($before, $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_fail_calls_delete_hook_once_with_failed_record_visible_for_current_attempt(): void
    {
        $oldQueue = $this->hookQueue($this->writer);
        $oldJob = $this->claim($oldQueue);
        $currentQueue = $this->hookQueue($this->observer, 1);
        $currentJob = $currentQueue->pop();
        self::assertNotNull($currentJob);
        self::assertSame(2, $currentJob->attempts());

        $oldJob->fail();
        self::assertSame([], $oldQueue->failedRowsBeforeDelete);
        self::assertSame(0, $this->observer->table($this->failed)->count());

        $currentJob->fail();
        $currentJob->fail();

        self::assertSame([1], $currentQueue->failedRowsBeforeDelete);
        self::assertSame(0, $this->writer->table($this->jobs)->count());
        self::assertSame(1, $this->writer->table($this->failed)->count());
    }

    public function test_fail_rolls_back_when_delete_hook_returns_without_deleting(): void
    {
        $queue = $this->hookQueue($this->writer);
        $queue->skipDelete = true;
        $job = $this->claim($queue);
        $before = $this->observer->table($this->jobs)->get();

        try {
            $job->fail();
            self::fail('Expected queue settlement to reject a skipped delete.');
        } catch (QueueException $exception) {
            self::assertStringContainsString('could not remove the live job', $exception->getMessage());
        }

        self::assertSame([1], $queue->failedRowsBeforeDelete);
        self::assertSame($before, $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_fail_rolls_back_both_writes_when_delete_hook_then_throws(): void
    {
        $queue = $this->hookQueue($this->writer);
        $queue->deleteError = new RuntimeException('fixture delete hook failed');
        $job = $this->claim($queue);
        $before = $this->observer->table($this->jobs)->get();

        try {
            $job->fail();
            self::fail('Expected the delete hook error to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame($queue->deleteError, $exception);
        }

        self::assertSame([1], $queue->failedRowsBeforeDelete);
        self::assertSame($before, $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_older_caller_snapshot_cannot_authorize_stale_failure(): void
    {
        if (!$this->mysql) {
            $this->writer->statement('PRAGMA journal_mode = WAL');
        }

        $oldQueue = $this->hookQueue($this->writer);
        $old = $this->claim($oldQueue);
        if ($this->mysql) {
            $this->writer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $this->writer->beginTransaction();
        self::assertSame(1, $this->writer->table($this->jobs)->where('attempts', 1)->count());
        $current = $this->queue($this->observer, 1)->pop();
        self::assertNotNull($current);
        self::assertSame(2, $current->attempts());

        if ($this->mysql) {
            $old->fail();
        } else {
            $this->assertSettlementRejected($old, 'database is locked');
        }

        self::assertSame([], $oldQueue->failedRowsBeforeDelete);
        self::assertTrue($this->writer->getPdo()->inTransaction());
        $this->writer->rollBack();
        self::assertSame(1, $this->observer->table($this->jobs)->where('attempts', 2)->count());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_sqlite_trigger_that_skips_live_delete_rolls_back_failed_record(): void
    {
        if ($this->mysql) {
            self::markTestSkipped('SQLite trigger behavior.');
        }

        $job = $this->claim();
        $before = $this->observer->table($this->jobs)->get();
        $this->writer->statement("CREATE TRIGGER reject_live_update BEFORE UPDATE ON `{$this->jobs}` BEGIN SELECT RAISE(ABORT, 'unexpected update'); END");
        $this->writer->statement("CREATE TRIGGER skip_live_delete BEFORE DELETE ON `{$this->jobs}` BEGIN SELECT RAISE(IGNORE); END");

        try {
            $job->fail();
            self::fail('Expected queue settlement to reject a skipped delete.');
        } catch (QueueException $exception) {
            self::assertStringContainsString('could not remove the live job', $exception->getMessage());
        }

        self::assertSame($before, $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());
    }

    public function test_rolled_back_claim_cannot_settle_a_new_claim_at_the_same_second(): void
    {
        $queue = $this->queue($this->writer);
        $queue->push(new SettlementTestJob());
        $this->writer->beginTransaction();

        $stale = $queue->pop();
        self::assertNotNull($stale);
        $uncommitted = $this->writer->table($this->jobs)->first();
        self::assertNotNull($uncommitted);
        $this->writer->rollBack();

        $current = $this->queue($this->observer)->pop();
        self::assertNotNull($current);
        self::assertSame($stale->id(), $current->id());
        self::assertSame($stale->attempts(), $current->attempts());
        $reserved = $this->observer->table($this->jobs)->first();
        self::assertNotNull($reserved);
        self::assertSame($uncommitted['reserved_at'], $reserved['reserved_at']);
        $token = $reserved['reservation_token'];
        self::assertIsString($token);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $token);
        self::assertNotSame($uncommitted['reservation_token'], $token);

        $stale->delete();
        $stale->release(300);
        $stale->fail();

        self::assertSame([$reserved], $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());
        $current->delete();
        self::assertSame(0, $this->observer->table($this->jobs)->count());
    }

    public function test_savepoint_rollback_discards_claim_and_commit_preserves_new_handle(): void
    {
        $queue = $this->queue($this->writer);
        $queue->push(new SettlementTestJob());
        $this->writer->beginTransaction();
        $this->writer->statement('SAVEPOINT before_claim');

        $stale = $queue->pop();
        self::assertNotNull($stale);
        $uncommitted = $this->writer->table($this->jobs)->first();
        self::assertNotNull($uncommitted);
        $this->writer->statement('ROLLBACK TO SAVEPOINT before_claim');
        $this->writer->statement('RELEASE SAVEPOINT before_claim');
        $current = $this->queue($this->writer)->pop();
        self::assertNotNull($current);
        $this->writer->commit();

        self::assertSame($stale->id(), $current->id());
        self::assertSame($stale->attempts(), $current->attempts());
        $reserved = $this->observer->table($this->jobs)->first();
        self::assertNotNull($reserved);
        self::assertSame($uncommitted['reserved_at'], $reserved['reserved_at']);
        self::assertNotSame($uncommitted['reservation_token'], $reserved['reservation_token']);

        $stale->fail();
        $stale->release(300);
        $stale->delete();
        self::assertSame([$reserved], $this->observer->table($this->jobs)->get());
        self::assertSame(0, $this->observer->table($this->failed)->count());

        $current->release();
        $released = $this->observer->table($this->jobs)->first();
        self::assertNotNull($released);
        self::assertNull($released['reserved_at']);
        self::assertNull($released['reservation_token']);
        $retry = $this->queue($this->observer)->pop();
        self::assertNotNull($retry);
        self::assertSame(2, $retry->attempts());
        $retry->fail();
        self::assertSame(0, $this->observer->table($this->jobs)->count());
        self::assertSame(1, $this->observer->table($this->failed)->count());
    }

    public function test_unmigrated_queue_refuses_claim_push_and_failed_retry_without_writes(): void
    {
        $this->writer->statement("DROP TABLE `{$this->jobs}`");
        $this->createJobsTable(withToken: false);
        $queue = $this->queue($this->writer);
        $repository = new FailedJobRepository($this->writer, $this->jobs, $this->failed, clock: $this->clock(0));
        $id = (string) $this->writer->table($this->failed)->insertGetId([
            'connection' => 'database',
            'queue' => 'default',
            'payload' => (new JobSerializer())->serialize(new SettlementTestJob()),
            'exception' => null,
            'failed_at' => $this->clock(0)->now()->getTimestamp(),
        ]);

        foreach ([
            fn () => $queue->pop(),
            fn () => $queue->push(new SettlementTestJob()),
            fn () => $repository->retry($id),
        ] as $write) {
            try {
                $write();
                self::fail('Expected queue to require the reservation_token column.');
            } catch (QueryException $error) {
                self::assertStringContainsString('reservation_token', $error->getMessage());
            }
        }

        self::assertSame(0, $this->observer->table($this->jobs)->count());
        self::assertNotNull($repository->find($id));
    }

    public function test_expired_legacy_reservation_regains_a_token_through_normal_claim(): void
    {
        // Old producers omit the additive field. Their rows are eligible under the old lease rules.
        $now = $this->clock(0)->now()->getTimestamp();
        $id = (string) $this->writer->table($this->jobs)->insertGetId([
            'queue' => 'default',
            'payload' => (new JobSerializer())->serialize(new SettlementTestJob()),
            'attempts' => 1,
            'max_attempts' => 3,
            'reserved_at' => $now,
            'available_at' => $now,
            'created_at' => $now,
        ]);
        self::assertNull($this->queue($this->writer)->pop());
        $job = $this->queue($this->observer, 1)->pop();
        self::assertNotNull($job);
        self::assertSame($id, $job->id());
        self::assertSame(2, $job->attempts());
        self::assertNotNull($this->observer->table($this->jobs)->whereNotNull('reservation_token')->first());
        $job->delete();
    }

    public function test_custom_restore_can_wrap_the_current_job(): void
    {
        $queue = new SettlementRestoreOverrideQueue(
            $this->writer,
            table: $this->jobs,
            failedTable: $this->failed,
            clock: $this->clock(0),
        );
        $first = $this->claim($queue);
        $first->release();
        $second = $queue->pop();
        self::assertNotNull($second);
        $second->fail();

        self::assertSame(0, $this->observer->table($this->jobs)->count());
        self::assertSame(1, $this->observer->table($this->failed)->count());
    }

    public function test_custom_restore_cannot_rebind_an_old_handle_even_with_matching_metadata(): void
    {
        $queue = new SettlementRestoreOverrideQueue(
            $this->writer,
            table: $this->jobs,
            failedTable: $this->failed,
            clock: $this->clock(0),
        );
        $queue->push(new SettlementTestJob());
        $this->writer->beginTransaction();
        $old = $queue->pop();
        self::assertNotNull($old);
        $this->writer->rollBack();
        $queue->replay = $old;

        $this->expectException(QueueException::class);
        $this->expectExceptionMessage('SQL queue restore must return a job bound to its current reservation.');

        $queue->pop();
    }

    private function createJobsTable(bool $withToken = true): void
    {
        $id = $this->mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $engine = $this->mysql ? ' ENGINE=InnoDB' : '';
        $token = $withToken ? 'reservation_token VARCHAR(32) NULL, ' : '';
        $this->writer->statement("CREATE TABLE `{$this->jobs}` (id $id, queue VARCHAR(255) NOT NULL, payload LONGTEXT NOT NULL, attempts INTEGER NOT NULL, max_attempts INTEGER NOT NULL, reserved_at INTEGER NULL, {$token}available_at INTEGER NOT NULL, created_at INTEGER NOT NULL)$engine");
    }

    private function queue(Connection $connection, int $seconds = 0): DatabaseQueue
    {
        return new DatabaseQueue(
            $connection,
            table: $this->jobs,
            failedTable: $this->failed,
            retryAfter: 1,
            clock: $this->clock($seconds),
        );
    }

    private function hookQueue(Connection $connection, int $seconds = 0): SettlementDeleteHookQueue
    {
        return new SettlementDeleteHookQueue(
            $connection,
            table: $this->jobs,
            failedTable: $this->failed,
            retryAfter: 1,
            clock: $this->clock($seconds),
        );
    }

    private function clock(int $seconds): FrozenClock
    {
        $now = new DateTimeImmutable('2026-06-09 10:15:00 UTC');

        return new FrozenClock($now->add(new DateInterval("PT{$seconds}S")));
    }

    private function claim(?DatabaseQueue $queue = null): QueuedJob
    {
        $queue ??= $this->queue($this->writer);
        $queue->push(new SettlementTestJob());
        $job = $queue->pop();
        self::assertNotNull($job);

        return $job;
    }

    private function assertSettlementRejected(
        QueuedJob $job,
        string $expectedError,
        ?RuntimeException $exception = null,
    ): void {
        try {
            $job->fail($exception);
            self::fail('Expected the database to reject queue settlement.');
        } catch (QueryException $error) {
            self::assertStringContainsString($expectedError, strtolower($error->getMessage()));
        }
    }
}

final class QueueInterleavingConnection extends Connection
{
    /** @var (Closure(): void)|null */
    public ?Closure $beforeUpdate = null;

    /** @var (Closure(int): void)|null */
    public ?Closure $afterUpdate = null;

    public function update(string $query, array $params = []): int
    {
        $this->beforeUpdate?->__invoke();
        $affected = parent::update($query, $params);
        $this->afterUpdate?->__invoke($affected);

        return $affected;
    }
}

final class SettlementDeleteHookQueue extends DatabaseQueue
{
    /** @var list<int> */
    public array $failedRowsBeforeDelete = [];

    public bool $skipDelete = false;
    public ?RuntimeException $deleteError = null;

    protected function delete(QueuedJob $job): void
    {
        $this->failedRowsBeforeDelete[] = $this->connection->table($this->failedTable)->count();
        if ($this->skipDelete) {
            return;
        }

        parent::delete($job);
        if ($this->deleteError !== null) {
            throw $this->deleteError;
        }
    }
}

final class SettlementRestoreOverrideQueue extends DatabaseQueue
{
    public ?QueuedJob $replay = null;

    protected function candidate(string $queue): ?array
    {
        $row = parent::candidate($queue);
        unset($row['reservation_token']);

        return $row;
    }

    protected function restore(array $row): QueuedJob
    {
        if ($this->replay !== null) {
            return $this->replay;
        }

        $job = parent::restore($row);

        return new QueuedJob(
            $job->id(),
            $job->connection(),
            $job->queue(),
            $job->job(),
            $job->attempts(),
            $job->maxAttempts(),
            fn (QueuedJob $handle) => $this->delete($handle),
            fn (QueuedJob $handle, int $delay) => $this->release($handle, $delay),
            fn (QueuedJob $handle, ?\Throwable $exception) => $this->fail($handle, $exception),
        );
    }
}

final class SettlementTestJob implements JobInterface
{
    public function handle(): void
    {
    }
}
