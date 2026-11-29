<?php

namespace Codemonster\Cms\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

final class SetupLifecycleMySqlTest extends TestCase
{
    private ?PDO $db = null;
    private string $schema;
    private string $directory;
    /** @var array<string, scalar> */
    private array $settings;

    protected function setUp(): void
    {
        if (getenv('ANNABEL_S2_MYSQL_TEST') !== '1') {
            self::markTestSkipped('Requires a disposable MySQL 8.4 server.');
        }
        $this->schema = 'annabel_s2_' . bin2hex(random_bytes(8));
        $this->directory = sys_get_temp_dir() . '/' . $this->schema;
        self::assertTrue(mkdir($this->directory, 0700));

        $this->settings = [
            'host' => getenv('ANNABEL_S1_MYSQL_HOST') ?: 'localhost',
            'port' => (int) (getenv('ANNABEL_S1_MYSQL_PORT') ?: 3306),
            'username' => getenv('ANNABEL_S1_MYSQL_USER') ?: 'root',
            'password' => getenv('ANNABEL_S1_MYSQL_PASSWORD') ?: '',
            'database' => $this->schema,
            'directory' => $this->directory,
        ];
        $this->db = new PDO(
            'mysql:host=' . $this->settings['host'] . ';port=' . $this->settings['port'],
            (string) $this->settings['username'],
            (string) $this->settings['password'],
        );
        $this->db->exec("CREATE DATABASE `{$this->schema}`");
        $this->db->exec("USE `{$this->schema}`");
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->exec("DROP DATABASE IF EXISTS `{$this->schema}`");
        }
        if (isset($this->directory)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }

    public function testFreshSetupPreservesUnknownExistingData(): void
    {
        $this->connection()->exec('CREATE TABLE existing_data (id INT PRIMARY KEY); INSERT INTO existing_data VALUES (1)');
        self::assertSame('database_not_empty', $this->runWorker('start')['code']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM existing_data'));
        self::assertFileDoesNotExist($this->directory . '/environment.json');
    }

    public function testConcurrentProcessesUseOneSchemaOwnerAcrossDirectories(): void
    {
        $other = $this->directory . '/other';
        self::assertTrue(mkdir($other, 0700));
        $first = $this->startWorker('start');
        $duplicate = $this->startWorker('start');
        $second = $this->startWorker('start', ['directory' => $other]);
        $results = [$this->collect($first), $this->collect($duplicate), $this->collect($second)];
        $winners = array_values(array_filter($results, static fn (array $result): bool => ($result['phase'] ?? null) === 'migrations'));
        self::assertCount(1, $winners);
        self::assertSame($winners[0]['installation_id'], $this->scalar('SELECT installation_id FROM annabel_installation'));
        foreach ($results as $result) {
            if (isset($result['code'])) {
                self::assertContains($result['code'], ['busy', 'recovery_required', 'database_not_empty']);
            }
        }
    }

    public function testConfigurationFailureLeavesSchemaUnmodified(): void
    {
        self::assertTrue(mkdir($this->directory . '/environment.json'));
        self::assertSame('configuration_unwritable', $this->runWorker('start')['code']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'));
        self::assertTrue(rmdir($this->directory . '/environment.json'));
        self::assertSame('migrations', $this->runWorker('start')['phase']);
    }

    public function testDdlWithoutJournalEntryRequiresReview(): void
    {
        self::assertSame('migrations', $this->runWorker('start')['phase']);
        $this->runWorker('advance');
        $this->connection()->exec("CREATE TRIGGER fixture_stop_migration BEFORE INSERT ON migrations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture stop'");
        self::assertSame('operation_failed', $this->runWorker('advance')['code']);
        self::assertNotEmpty($this->scalar('SELECT pending_migration FROM annabel_installation'));
        self::assertSame('migration_uncertain', $this->runWorker('advance')['code']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM migrations'));
    }

    public function testSeedRetryPreservesCommittedDefaults(): void
    {
        $this->runWorker('start');
        $this->runWorker('through', ['phase' => 'seeds']);
        $this->connection()->exec("CREATE TRIGGER fixture_stop_seed BEFORE INSERT ON site_settings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture stop'");
        self::assertSame('operation_failed', $this->runWorker('advance')['code']);
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM roles WHERE code IN ('admin','user')"));
        $this->connection()->exec("UPDATE pages SET title = 'Preserved fixture' WHERE slug = 'home'");
        $this->connection()->exec('DROP TRIGGER fixture_stop_seed');
        self::assertSame('administrator', $this->runWorker('advance')['phase']);
        self::assertSame('Preserved fixture', $this->scalar("SELECT title FROM pages WHERE slug = 'home'"));
    }

    public function testAuthRollbackAndProcessDeathAfterBothCommits(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('Requires POSIX process signals.');
        }
        $this->runWorker('start');
        $this->runWorker('through', ['phase' => 'administrator']);
        $this->connection()->exec("CREATE TRIGGER fixture_stop_audit BEFORE INSERT ON access_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture stop'");
        self::assertSame('operation_failed', $this->runWorker('advance')['code']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM users'));
        self::assertNull($this->scalar('SELECT administrator_id FROM annabel_installation'));
        $this->connection()->exec('DROP TRIGGER fixture_stop_audit');

        self::assertSame(['signal' => 9], $this->runWorker('advance', ['stop_after' => 'verify']));
        self::assertSame('verify', $this->scalar('SELECT phase FROM annabel_installation'));
        self::assertSame('verify', $this->runWorker('advance')['phase']);
        self::assertSame(['signal' => 9], $this->runWorker('advance', ['stop_after' => 'installed']));
        self::assertSame('complete', $this->scalar('SELECT phase FROM annabel_installation'));
        self::assertSame('installed', $this->runWorker('advance')['phase']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM users'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM access_audit WHERE action = 'user.bootstrap'"));
        file_put_contents($this->directory . '/installed.json', 'invalid');
        self::assertSame('state_unreadable', $this->runWorker('start')['code']);
        self::assertSame('installed', $this->runWorker('repair')['phase']);
        self::assertTrue(unlink($this->directory . '/installed.json'));
        self::assertSame('recovery_required', $this->runWorker('start')['code']);
        self::assertSame('installed', $this->runWorker('repair')['phase']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM users'));
    }

    private function connection(): PDO
    {
        self::assertInstanceOf(PDO::class, $this->db);

        return $this->db;
    }

    private function scalar(string $query): mixed
    {
        $result = $this->connection()->query($query);
        self::assertNotFalse($result);

        return $result->fetchColumn();
    }

    /**
     * @param array<string, scalar> $extra
     * @return array{resource, array<int, resource>}
     */
    private function startWorker(string $method, array $extra = []): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . ini_get('pdo_mysql.default_socket'), __DIR__ . '/../fixtures/setup-worker.php'],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($extra + ['method' => $method] + $this->settings, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /**
     * @param array{resource, array<int, resource>} $worker
     * @return array<string, mixed>
     */
    private function collect(array $worker): array
    {
        [$process, $pipes] = $worker;
        stream_set_timeout($pipes[1], 20);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $deadline = microtime(true) + 5;
        do {
            $status = proc_get_status($process);
            if ($status['running']) {
                usleep(1000);
            }
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($process);
        }
        proc_close($process);
        if ($status['signaled']) {
            return ['signal' => $status['termsig']];
        }
        $result = is_string($output) ? json_decode($output, true) : null;
        self::assertIsArray($result, (string) $output);

        return $result;
    }

    /**
     * @param array<string, scalar> $extra
     * @return array<string, mixed>
     */
    private function runWorker(string $method, array $extra = []): array
    {
        return $this->collect($this->startWorker($method, $extra));
    }
}
