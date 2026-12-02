<?php

namespace Codemonster\Database\Tests;

use Closure;
use Codemonster\Database\Connection;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as Action;
use Codemonster\Database\ExecutableStepPhase as Phase;
use Codemonster\Database\Migrations\MigrationPathResolver;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Migrations\Migrator;
use RuntimeException;

final class ExecutableStepGuardMySqlTest extends TestCase
{
    /** @var list<string> */
    public static array $events = [];
    public static ?Closure $executeUp = null;

    private Connection $connection;
    private Connection $otherSession;
    private MigrationRepository $history;
    private string $historyTable;
    private string $firstTable;
    private string $secondTable;
    private string $lock;
    private string $directory;
    /** @var list<string> */
    private array $guardEvents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $port = getenv('ANNABEL_DATABASE_TEST_MYSQL_PORT');
        $password = getenv('ANNABEL_DATABASE_TEST_MYSQL_PASSWORD');
        if ($port === false || $password === false) {
            $this->markTestSkipped('Isolated MySQL integration is opt-in.');
        }

        $config = [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => (int) $port,
            'database' => 'annabel_step_guard_qa',
            'username' => 'annabel_qa',
            'password' => $password,
        ];
        $this->connection = new Connection($config);
        $this->otherSession = new Connection($config);
        $suffix = bin2hex(random_bytes(6));
        $this->historyTable = 'history_' . $suffix;
        $this->firstTable = 'first_' . $suffix;
        $this->secondTable = 'second_' . $suffix;
        $this->lock = 'annabel.qa.' . $suffix;
        $this->directory = sys_get_temp_dir() . '/annabel-mysql-step-guard-' . $suffix;
        mkdir($this->directory);
        $this->history = new MigrationRepository($this->connection, $this->historyTable);
        self::assertContains($this->connection->selectOne('SELECT GET_LOCK(?, 0) AS got', [$this->lock])['got'] ?? null, [1, '1']);
    }

    protected function tearDown(): void
    {
        self::$events = [];
        self::$executeUp = null;
        if (isset($this->history)) {
            $this->connection->selectOne('SELECT RELEASE_LOCK(?)', [$this->lock]);
            $this->otherSession->selectOne('SELECT RELEASE_LOCK(?)', [$this->lock]);
            foreach ([$this->firstTable, $this->secondTable, $this->historyTable] as $table) {
                $this->connection->statement("DROP TABLE IF EXISTS `$table`");
            }
        }
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*.php') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function test_real_lock_handoff_between_steps_refuses_the_next_require_without_replaying_the_first(): void
    {
        $this->history->log('2020_01_01_legacy_name', 9);
        $first = '2026_01_01_010000_first';
        $second = '2026_01_01_020000_second';
        $paths = $this->prepare($first, $second);
        $runnerConnection = $this->connection;
        $afterFirstCommit = function (): void {
            self::assertFalse($this->connection->getPdo()->inTransaction());
            self::assertContains($this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->lock])['released'] ?? null, [1, '1']);
            self::assertContains($this->otherSession->selectOne('SELECT GET_LOCK(?, 0) AS got', [$this->lock])['got'] ?? null, [1, '1']);
        };
        $runnerConnection = new class ($runnerConnection, $afterFirstCommit) extends Connection {
            public function __construct(private Connection $original, private Closure $afterCommit)
            {
                $this->pdo = $original->getPdo();
            }

            public function transaction(callable $callback): mixed
            {
                $result = $this->original->transaction($callback);
                ($this->afterCommit)();

                return $result;
            }
        };
        self::$executeUp = function (string $identity) use ($first): void {
            $table = $identity === $first ? $this->firstTable : $this->secondTable;
            $this->connection->statement("INSERT INTO `$table` (id) VALUES (1)");
        };
        $this->connection->statement("CREATE TABLE `$this->firstTable` (id INT) ENGINE=InnoDB");
        $this->connection->statement("CREATE TABLE `$this->secondTable` (id INT) ENGINE=InnoDB");

        $this->assertGuardStops(
            new Migrator($this->history, $runnerConnection, $paths, $this->checkLock(...)),
            Phase::BeforeLoad,
            $second,
        );
        self::assertSame(['load:' . $first, 'up:' . $first], self::$events);
        self::assertSame([
            ['migration' => '2020_01_01_legacy_name', 'batch' => 9],
            ['migration' => $first, 'batch' => 10],
        ], $this->history->getRan());
        self::assertSame([['id' => 1]], $this->connection->select("SELECT id FROM `$this->firstTable`"));
        self::assertSame([], $this->connection->select("SELECT id FROM `$this->secondTable`"));
        $newOwner = $this->otherSession->selectOne('SELECT CONNECTION_ID() AS id')['id'] ?? null;
        self::assertNotNull($newOwner);
        self::assertSame($newOwner, $this->connection->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$this->lock])['owner'] ?? null);
    }

    public function test_lock_loss_after_implicit_commit_preserves_mysql_ddl_without_history_or_retry(): void
    {
        $first = '2026_01_01_010000_ddl';
        $second = '2026_01_01_020000_later';
        $paths = $this->prepare($first, $second);
        self::$executeUp = function (string $identity) use ($first): void {
            self::assertSame($first, $identity);
            self::assertTrue($this->connection->getPdo()->inTransaction());
            $this->connection->statement("CREATE TABLE `$this->firstTable` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
            self::assertFalse($this->connection->getPdo()->inTransaction());
            self::assertContains($this->connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->lock])['released'] ?? null, [1, '1']);
        };

        $this->assertGuardStops(
            new Migrator($this->history, $this->connection, $paths, $this->checkLock(...)),
            Phase::AfterExecute,
            $first,
        );
        self::assertSame(['load:' . $first, 'up:' . $first], self::$events);
        self::assertSame([
            'before_load:' . $first,
            'before_execute:' . $first,
            'after_execute:' . $first,
        ], $this->guardEvents);
        self::assertSame([], $this->history->getRan());
        self::assertSame(
            ['engine' => 'InnoDB'],
            $this->otherSession->selectOne(
                'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$this->firstTable],
            ),
        );
    }

    private function checkLock(Action $action, Phase $phase, ConnectionInterface $connection, string $identity, string $file): void
    {
        self::assertSame(Action::Migrate, $action);
        self::assertSame($this->directory . '/' . $identity . '.php', $file);
        self::assertSame($this->connection->getPdo(), $connection->getPdo());
        $this->guardEvents[] = $phase->value . ':' . $identity;
        $held = $connection->selectOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS held', [$this->lock]);
        if (!in_array($held['held'] ?? null, [1, '1'], true)) {
            throw new RuntimeException('lock lost at ' . $phase->value . ':' . $identity);
        }
    }

    private function assertGuardStops(Migrator $migrator, Phase $phase, string $identity): void
    {
        try {
            $migrator->migrate();
            self::fail('A migration continued after advisory lock loss.');
        } catch (RuntimeException $error) {
            self::assertSame('lock lost at ' . $phase->value . ':' . $identity, $error->getMessage());
        }
    }

    private function prepare(string ...$identities): MigrationPathResolver
    {
        foreach ($identities as $identity) {
            file_put_contents($this->directory . '/' . $identity . '.php', <<<PHP
            <?php
            use Codemonster\Database\Migrations\Migration;
            use Codemonster\Database\Tests\ExecutableStepGuardMySqlTest as Fixture;
            Fixture::\$events[] = 'load:$identity';
            return new class extends Migration {
                public function up(): void {
                    Fixture::\$events[] = 'up:$identity';
                    Fixture::\$executeUp?->__invoke('$identity');
                }
                public function down(): void {
                    throw new \\LogicException('The runner must never call down automatically.');
                }
            };
            PHP);
        }
        $paths = new MigrationPathResolver();
        $paths->addPath($this->directory);

        return $paths;
    }
}
