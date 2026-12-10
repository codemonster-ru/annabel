<?php

namespace Codemonster\Queue\Tests;

use Closure;
use Codemonster\Database\Connection;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\DateTime\FrozenClock;
use Codemonster\Queue\Contracts\JobInterface;
use Codemonster\Queue\DatabaseQueue;
use Codemonster\Queue\FailedJobRepository;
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
        $this->writer->statement("CREATE TABLE `{$this->jobs}` (id $id, queue VARCHAR(255) NOT NULL, payload LONGTEXT NOT NULL, attempts INTEGER NOT NULL, max_attempts INTEGER NOT NULL, reserved_at INTEGER NULL, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL)$engine");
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

    private function clock(int $seconds): FrozenClock
    {
        $now = new DateTimeImmutable('2026-06-09 10:15:00 UTC');

        return new FrozenClock($now->add(new DateInterval("PT{$seconds}S")));
    }

    private function claim(): QueuedJob
    {
        $queue = $this->queue($this->writer);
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

final class SettlementTestJob implements JobInterface
{
    public function handle(): void
    {
    }
}
