<?php

declare(strict_types=1);

namespace Codemonster\Database\Tests\SQLiteUpgrade;

use Codemonster\Database\Connection;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Schema\Blueprint;
use Codemonster\Database\Tests\TestCase;
use PDO;

final class UpgradeCommandTest extends TestCase
{
    private const JOBS = '2026_06_09_000001_create_jobs_table';
    private const FAILED_JOBS = '2026_06_09_000002_create_failed_jobs_table';
    private const TOKEN = '2026_12_11_000001_add_reservation_token_to_jobs_table';
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/annabel-upgrade-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->directory) ?: [], ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }
        rmdir($this->directory);
    }

    public function test_preflight_leaves_fresh_and_correct_files_untouched(): void
    {
        $source = $this->directory . '/stock.sqlite';
        self::assertSame('fresh', $this->runCommand(0, 'preflight', $source)['state']);
        self::assertFileDoesNotExist($source);
        touch($source);
        self::assertSame('fresh', $this->runCommand(0, 'preflight', $source)['state']);
        self::assertSame(0, filesize($source));

        $connection = $this->createStockJobs($source);
        $connection->statement("INSERT INTO jobs VALUES (NULL, 'default', 'fixture-private-payload', 0, 3, NULL, 10, 10)");
        $hash = hash_file('sha256', $source);
        $report = $this->runCommand(0, 'preflight', $source);
        self::assertSame($hash, $report['source_sha256']);
        self::assertSame($hash, hash_file('sha256', $source));
        self::assertSame('READY', $report['status']);

        $connection->statement('ALTER TABLE jobs ADD COLUMN reservation_token TEXT');
        (new MigrationRepository($connection))->log(self::TOKEN, 2);
        self::assertSame('READY', $this->runCommand(0, 'preflight', $source)['status']);
        self::assertSame([['id' => 1, 'reservation_token' => null]], $connection->select('SELECT id, reservation_token FROM jobs'));
    }

    public function test_add_index_repairs_only_missing_ordinary_indexes_and_can_be_repeated(): void
    {
        $source = $this->directory . '/index.sqlite';
        $connection = $this->createStockJobs($source, false);
        $connection->statement("INSERT INTO jobs VALUES (20, 'default', 'fixture-private-payload', 0, 3, NULL, 10, 10)");
        $connection->statement('CREATE INDEX previous_physical_alias ON jobs (queue)');
        unset($connection);
        $hashBefore = hash_file('sha256', $source);
        $report = $this->runCommand(2, 'preflight', $source);
        self::assertSame(['jobs' => ['available_at']], $report['missing_indexes']);
        self::assertSame($hashBefore, hash_file('sha256', $source));
        self::assertSame('indexes_added', $this->runCommand(0, 'add-index', $source)['action']);

        $hashAfter = hash_file('sha256', $source);
        self::assertNotSame($hashAfter, $hashBefore);
        self::assertSame('READY', $this->runCommand(0, 'preflight', $source)['status']);
        self::assertSame('unchanged', $this->runCommand(0, 'add-index', $source)['action']);
        self::assertSame($hashAfter, hash_file('sha256', $source));
        $connection = new Connection(['driver' => 'sqlite', 'database' => $source]);
        self::assertSame([['id' => 20, 'attempts' => 0]], $connection->select('SELECT id, attempts FROM jobs'));
        self::assertContains('previous_physical_alias', array_column($connection->select('PRAGMA index_list(jobs)'), 'name'));
    }

    public function test_rebuild_keeps_both_job_tables_ledger_types_and_high_water_marks(): void
    {
        $source = $this->directory . '/legacy #?.sqlite';
        $target = $this->directory . '/replacement.sqlite';
        $old = $this->createLegacyJobs($source);
        $old->statement('ALTER TABLE jobs ADD COLUMN reservation_token TEXT');
        $history = new MigrationRepository($old);
        $history->log(self::TOKEN, 2);
        $old->statement("INSERT INTO jobs VALUES (31, 'default', X'004100FF', 2, 3, 10, 10, 3, '0123456789abcdef0123456789abcdef')");
        $old->statement("INSERT INTO failed_jobs VALUES (7, 'database', 'default', 'archive', NULL, 2)");
        $old->statement("UPDATE sqlite_sequence SET seq = 950 WHERE name = 'failed_jobs'");
        $ledger = $old->select('SELECT * FROM migrations ORDER BY id');
        unset($history, $old);
        $original = hash_file('sha256', $source);

        self::assertSame(['jobs' => 'MISSING_PRIMARY_KEY'], $this->runCommand(3, 'preflight', $source)['key_defects']);
        self::assertStringContainsString('KEY_REBUILD_REQUIRED', $this->reason($this->runCommand(1, 'add-index', $source)));
        self::assertSame('verified_copy', $this->runCommand(0, 'rebuild', $source, $target)['action']);
        self::assertSame($original, hash_file('sha256', $source));
        self::assertSame('READY', $this->runCommand(0, 'preflight', $target)['status']);
        $targetHash = hash_file('sha256', $target);
        self::assertStringContainsString('DESTINATION_EXISTS', $this->reason($this->runCommand(1, 'rebuild', $source, $target)));
        self::assertSame($targetHash, hash_file('sha256', $target));

        $connection = new Connection(['driver' => 'sqlite', 'database' => $target]);
        self::assertSame([['foreign_keys' => 1]], $connection->select('PRAGMA foreign_keys'));
        self::assertSame([], $connection->select('PRAGMA foreign_key_check'));
        self::assertSame([['integrity_check' => 'ok']], $connection->select('PRAGMA integrity_check'));
        self::assertSame($ledger, $connection->select('SELECT * FROM migrations ORDER BY id'));
        self::assertSame([['id' => 31, 'storage' => 'blob', 'value' => '004100FF', 'attempts' => 2, 'reserved_at' => 10, 'reservation_token' => '0123456789abcdef0123456789abcdef']], $connection->select('SELECT id, typeof(payload) AS storage, hex(payload) AS value, attempts, reserved_at, reservation_token FROM jobs'));
        self::assertSame([['id' => 7, 'payload' => 'archive', 'exception' => null]], $connection->select('SELECT id, payload, exception FROM failed_jobs'));
        self::assertSame(32, $connection->table('jobs')->insertGetId(['queue' => 'default', 'payload' => 'fresh', 'attempts' => 0, 'max_attempts' => 3, 'available_at' => 10, 'created_at' => 10]));
        self::assertSame(951, $connection->table('failed_jobs')->insertGetId(['connection' => 'database', 'queue' => 'default', 'payload' => 'fresh failure', 'failed_at' => 10]));
        unset($connection);

        // Rollback rehearsal before admitting new writes uses the unchanged original artifact.
        $restored = $this->directory . '/restored.sqlite';
        self::assertTrue(copy($source, $restored));
        self::assertSame($original, hash_file('sha256', $restored));
        self::assertSame('REBUILD_REQUIRED', $this->runCommand(3, 'preflight', $restored)['status']);
    }

    public function test_ambiguous_identifiers_refuse_rebuild_without_creating_target(): void
    {
        foreach (['(NULL)' => 'INVALID_IDENTIFIER', '(12), (12)' => 'DUPLICATE_IDENTIFIER'] as $values => $reason) {
            $source = $this->directory . '/bad-' . $reason . '.sqlite';
            $target = $this->directory . '/replacement.sqlite';
            $old = $this->createLegacyJobs($source);
            $old->statement("INSERT INTO jobs (id) VALUES {$values}");
            unset($old);
            $hash = hash_file('sha256', $source);
            self::assertStringContainsString($reason, $this->reason($this->runCommand(1, 'preflight', $source)));
            self::assertStringContainsString($reason, $this->reason($this->runCommand(1, 'rebuild', $source, $target)));
            self::assertFileDoesNotExist($target);
            self::assertSame($hash, hash_file('sha256', $source));
        }
    }

    public function test_legacy_skeleton_users_can_be_rebuilt_only_with_preservable_ids(): void
    {
        $source = $this->directory . '/skeleton.sqlite';
        $target = $this->directory . '/recovered.sqlite';
        $connection = new Connection(['driver' => 'sqlite', 'database' => $source]);
        $connection->statement('CREATE TABLE "users" ("id" INTEGER, "name" TEXT, "email" TEXT UNIQUE, "email_verified_at" TEXT, "password" TEXT, "remember_token" TEXT, "created_at" TEXT, "updated_at" TEXT)');
        (new MigrationRepository($connection))->log('2025_12_10_213456_create_users_table', 1);
        $connection->statement("INSERT INTO users (id, name, email, password) VALUES (19, NULL, 'one@example.invalid', 'fixture-private-payload')");

        self::assertSame(['users' => 'MISSING_PRIMARY_KEY'], $this->runCommand(3, 'preflight', $source)['key_defects']);
        self::assertSame('verified_copy', $this->runCommand(0, 'rebuild', $source, $target)['action']);
        $recovered = new Connection(['driver' => 'sqlite', 'database' => $target]);
        self::assertSame($connection->select('SELECT * FROM users'), $recovered->select('SELECT * FROM users'));
        self::assertSame(20, $recovered->table('users')->insertGetId(['email' => 'two@example.invalid']));

        $connection->statement("INSERT INTO users (email) VALUES ('missing-id@example.invalid')");
        self::assertStringContainsString('INVALID_IDENTIFIER: users.id', $this->reason($this->runCommand(1, 'preflight', $source)));
        self::assertStringContainsString('INVALID_IDENTIFIER: users.id', $this->reason($this->runCommand(1, 'rebuild', $source, $this->directory . '/rejected.sqlite')));
        self::assertFileDoesNotExist($this->directory . '/rejected.sqlite');
    }

    public function test_legacy_throttle_recovery_requires_nonnull_text_keys(): void
    {
        $source = $this->directory . '/throttle.sqlite';
        $target = $this->directory . '/recovered.sqlite';
        $connection = new Connection(['driver' => 'sqlite', 'database' => $source]);
        $connection->statement('CREATE TABLE "throttle_requests" ("key" TEXT PRIMARY KEY, "attempts" INTEGER DEFAULT 0, "expires_at" INTEGER DEFAULT 0)');
        (new MigrationRepository($connection))->log('2025_01_01_000001_create_throttle_requests_table', 1);
        $connection->statement("INSERT INTO throttle_requests VALUES ('client', 2, 200)");
        self::assertSame(['throttle_requests' => 'MISSING_KEY_NOT_NULL'], $this->runCommand(3, 'preflight', $source)['key_defects']);
        self::assertSame('verified_copy', $this->runCommand(0, 'rebuild', $source, $target)['action']);
        $recovered = new Connection(['driver' => 'sqlite', 'database' => $target]);
        self::assertSame($connection->select('SELECT * FROM throttle_requests'), $recovered->select('SELECT * FROM throttle_requests'));

        $connection->statement('INSERT INTO throttle_requests (key) VALUES (NULL)');
        self::assertStringContainsString('INVALID_IDENTIFIER: throttle_requests.key', $this->reason($this->runCommand(1, 'rebuild', $source, $this->directory . '/rejected.sqlite')));
        self::assertFileDoesNotExist($this->directory . '/rejected.sqlite');
    }

    public function test_unknown_drift_and_missing_unique_are_blocked_before_changes(): void
    {
        $source = $this->directory . '/other.sqlite';
        $connection = $this->createStockJobs($source);
        $connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, email_verified_at TEXT, password TEXT, remember_token TEXT, created_at TEXT, updated_at TEXT)');
        $connection->statement('CREATE UNIQUE INDEX users_external_email ON users (email)');
        (new MigrationRepository($connection))->log('2025_12_10_213456_create_users_table', 1);
        unset($connection);
        $before = hash_file('sha256', $source);
        self::assertStringContainsString('MISSING_UNIQUE', $this->reason($this->runCommand(1, 'preflight', $source)));
        self::assertSame($before, hash_file('sha256', $source));

        $connection = $this->createStockJobs($this->directory . '/index-drift.sqlite', false);
        $connection->statement('CREATE INDEX malformed ON jobs (queue COLLATE NOCASE)');
        self::assertStringContainsString('UNKNOWN_INDEX', $this->reason($this->runCommand(1, 'preflight', $this->directory . '/index-drift.sqlite')));
        $connection->statement('CREATE VIEW private_extension AS SELECT 1');
        self::assertStringContainsString('UNKNOWN_SCHEMA_OBJECT', $this->reason($this->runCommand(1, 'preflight', $this->directory . '/index-drift.sqlite')));
    }

    public function test_corrupt_mismatched_and_orphaned_inputs_report_distinct_reasons(): void
    {
        $source = $this->directory . '/corrupt.sqlite';
        file_put_contents($source, str_repeat('fixture-private-payload', 100));
        self::assertStringContainsString('CORRUPT_DATABASE', $this->reason($this->runCommand(1, 'preflight', $source)));

        foreach (['INTEGER' => 'FOREIGN_KEY_MISMATCH', 'INTEGER PRIMARY KEY' => 'FOREIGN_KEY_VIOLATION'] as $parent => $reason) {
            $source = $this->directory . '/bad-' . $reason . '.sqlite';
            $pdo = new PDO('sqlite:' . $source);
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec("CREATE TABLE parents (id {$parent})");
            $pdo->exec('CREATE TABLE children (parent_id INTEGER REFERENCES parents (id))');
            $pdo->exec('INSERT INTO children VALUES (3)');
            unset($pdo);
            $hash = hash_file('sha256', $source);
            self::assertStringContainsString($reason, $this->reason($this->runCommand(1, 'preflight', $source)));
            self::assertSame($hash, hash_file('sha256', $source));
        }
    }

    public function test_path_guards_refuse_links_and_wal_sidecars(): void
    {
        $source = $this->directory . '/stock.sqlite';
        $hard = $this->directory . '/hardlink.sqlite';
        $dangling = $this->directory . '/dangling.sqlite';
        $this->createStockJobs($source, false);
        self::assertTrue(link($source, $hard));
        self::assertTrue(symlink($this->directory . '/missing.sqlite', $dangling));
        self::assertStringContainsString('SOURCE_NOT_REGULAR', $this->reason($this->runCommand(1, 'preflight', $dangling)));
        self::assertStringContainsString('SOURCE_NOT_PRIVATE', $this->reason($this->runCommand(1, 'add-index', $hard)));
        self::assertSame('ADD_INDEX', $this->runCommand(2, 'preflight', $source)['status']);

        $pdo = new PDO('sqlite:' . $source);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec("INSERT INTO jobs VALUES (1, 'default', 'committed WAL fixture', 0, 3, NULL, 10, 10)");
        self::assertFileExists($source . '-wal');
        self::assertStringContainsString('SQLITE_SIDECAR_PRESENT', $this->reason($this->runCommand(1, 'preflight', $source)));
        unset($pdo);
    }

    private function createStockJobs(string $path, bool $indexes = true): Connection
    {
        $connection = new Connection(['driver' => 'sqlite', 'database' => $path]);
        $connection->schema()->create('jobs', static function (Blueprint $table) use ($indexes): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->integer('attempts');
            $table->integer('max_attempts');
            $table->integer('reserved_at')->nullable();
            $table->integer('available_at');
            $table->integer('created_at');
            if ($indexes) {
                $table->index('queue');
                $table->index('available_at');
            }
        });
        (new MigrationRepository($connection))->log(self::JOBS, 1);

        return $connection;
    }

    private function createLegacyJobs(string $path): Connection
    {
        $connection = new Connection(['driver' => 'sqlite', 'database' => $path]);
        $connection->statement('CREATE TABLE jobs (id INTEGER, queue TEXT, payload TEXT, attempts INTEGER, max_attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
        $connection->statement('CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, connection TEXT, queue TEXT, payload TEXT, exception TEXT, failed_at INTEGER)');
        $history = new MigrationRepository($connection);
        $history->log(self::JOBS, 1);
        $history->log(self::FAILED_JOBS, 1);

        return $connection;
    }

    /** @param array<string, mixed> $report */
    private function reason(array $report): string
    {
        self::assertIsString($report['reason']);

        return $report['reason'];
    }

    /** @return array<string, mixed> */
    private function runCommand(int $exitCode, string ...$arguments): array
    {
        $cli = dirname(__DIR__, 2) . '/bin/database-sqlite-upgrade';
        $process = proc_open([PHP_BINARY, $cli, ...array_values($arguments)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($stdout);
        self::assertSame('', $stderr);
        self::assertSame($exitCode, proc_close($process), $stdout);
        self::assertStringNotContainsString('fixture-private-payload', $stdout);
        $decoded = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $report = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $report[$key] = $value;
        }

        return $report;
    }
}
