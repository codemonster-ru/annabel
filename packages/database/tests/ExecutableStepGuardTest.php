<?php

namespace Codemonster\Database\Tests;

use Closure;
use Codemonster\Database\Connection;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction as Action;
use Codemonster\Database\ExecutableStepPhase as Phase;
use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Migrations\MigrationPathResolver;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Migrations\Migrator;
use Codemonster\Database\Seeders\SeederRunner;
use Codemonster\Database\Seeders\SeedPathResolver;
use PDO;
use RuntimeException;

final class ExecutableStepGuardTest extends TestCase
{
    /** @var list<string> */
    public static array $events = [];
    public static ?Connection $fixtureConnection = null;
    public static ?Closure $afterLoad = null;

    private string $directory;
    private Connection $connection;
    private MigrationRepository $history;

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }

        $this->directory = sys_get_temp_dir() . '/annabel-step-guard-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->connection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->history = new MigrationRepository($this->connection);
        self::$fixtureConnection = $this->connection;
    }

    protected function tearDown(): void
    {
        self::$events = [];
        self::$fixtureConnection = null;
        self::$afterLoad = null;
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                if (is_dir($file)) {
                    foreach (glob($file . '/*.php') ?: [] as $child) {
                        unlink($child);
                    }
                    rmdir($file);
                } else {
                    unlink($file);
                }
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function test_migration_and_rollback_preserve_the_selected_file_order_and_historical_batch(): void
    {
        $this->history->log('2020_01_01_historical', 7);
        $secondPath = $this->migration('second');
        $this->migration('first');
        mkdir($override = $this->directory . '/override');
        $firstPath = $override . '/first.php';
        rename($this->directory . '/first.php', $firstPath);
        file_put_contents($this->directory . '/first.php', '<?php throw new \\LogicException("shadowed file");');
        $paths = new MigrationPathResolver();
        $paths->addPath($this->directory);
        $paths->addPath($override);

        $connection = $this->connection;
        $calls = [];
        $migrator = new Migrator(
            $this->history,
            $connection,
            $paths,
            static function (Action $action, Phase $phase, ConnectionInterface $actual, string $identity, string $file) use ($connection, &$calls): void {
                self::assertSame($connection, $actual);
                $calls[] = [$action, $phase, $identity, $file];
                self::$events[] = $phase->value . ':' . $identity;
            },
        );
        self::assertSame(['first', 'second'], $migrator->migrate());
        self::assertSame([
            ['migration' => '2020_01_01_historical', 'batch' => 7],
            ['migration' => 'first', 'batch' => 8],
            ['migration' => 'second', 'batch' => 8],
        ], $this->history->getRan());
        self::assertSame([], $migrator->migrate());
        self::assertSame(['second', 'first'], $migrator->rollback(0));
        self::assertSame([], $migrator->rollback(0));
        self::assertSame([['migration' => '2020_01_01_historical', 'batch' => 7]], $this->history->getRan());
        $migrator->getStatus();

        $expectedCalls = [];
        $expectedEvents = [];
        foreach ([
            [Action::Migrate, 'first', $firstPath, 'up'],
            [Action::Migrate, 'second', $secondPath, 'up'],
            [Action::Rollback, 'second', $secondPath, 'down'],
            [Action::Rollback, 'first', $firstPath, 'down'],
        ] as [$action, $identity, $file, $method]) {
            foreach ([Phase::BeforeLoad, Phase::BeforeExecute, Phase::AfterExecute, Phase::BeforeHistoryWrite] as $phase) {
                $expectedCalls[] = [$action, $phase, $identity, $file];
            }
            array_push(
                $expectedEvents,
                'before_load:' . $identity,
                'load:' . $identity,
                'before_execute:' . $identity,
                $method . ':' . $identity,
                'after_execute:' . $identity,
                'before_history_write:' . $identity,
            );
        }
        self::assertSame($expectedCalls, $calls);
        self::assertSame($expectedEvents, self::$events);
    }

    public function test_migration_denial_before_require_stops_every_executable_step(): void
    {
        $this->assertMigrationDenied(Phase::BeforeLoad, []);
    }

    public function test_migration_denial_before_up_allows_only_the_file_load(): void
    {
        $this->assertMigrationDenied(Phase::BeforeExecute, ['load:first']);
    }

    public function test_migration_denial_after_up_rolls_back_sqlite_and_leaves_no_history(): void
    {
        $this->assertMigrationDenied(Phase::AfterExecute, ['load:first', 'up:first']);
    }

    public function test_migration_history_write_can_be_denied_after_the_up_postcheck(): void
    {
        $this->assertMigrationDenied(Phase::BeforeHistoryWrite, ['load:first', 'up:first']);
    }

    public function test_rollback_denial_before_history_removal_leaves_history_and_stops_before_next_file(): void
    {
        $this->migration('first');
        $this->migration('second');
        $this->migrator()->migrate();
        self::$events = [];

        $denied = new RuntimeException('history removal denied');
        $migrator = $this->migrator(static function (Action $action, Phase $phase) use ($denied): void {
            if ($action === Action::Rollback && $phase === Phase::BeforeHistoryWrite) {
                throw $denied;
            }
        });
        $this->assertStops(fn () => $migrator->rollback(0), $denied);

        self::assertSame(['load:second', 'down:second'], self::$events);
        self::assertSame([
            ['migration' => 'first', 'batch' => 1],
            ['migration' => 'second', 'batch' => 1],
        ], $this->history->getRan());
        self::assertNull($this->connection->selectOne("SELECT name FROM sqlite_master WHERE name = 'step_second'"));
        self::assertNotNull($this->connection->selectOne("SELECT name FROM sqlite_master WHERE name = 'step_first'"));
    }

    public function test_seeder_checkpoints_are_ordered_and_no_later_seeder_runs_after_denial(): void
    {
        $this->connection->statement('CREATE TABLE demo_seeds (identity TEXT)');
        $firstPath = $this->seed('first');
        $secondPath = $this->seed('second');
        $this->seed('third');
        $paths = new SeedPathResolver();
        $paths->addPath($this->directory);
        $connection = $this->connection;
        $denied = new RuntimeException('stop after second seed');
        $calls = [];
        $runner = new SeederRunner(
            $connection,
            $paths,
            static function (Action $action, Phase $phase, ConnectionInterface $actual, string $identity, string $file) use ($connection, &$calls, $denied): void {
                self::assertSame(Action::Seed, $action);
                self::assertSame($connection, $actual);
                self::assertSame($phase !== Phase::BeforeLoad, $actual->getPdo()->inTransaction());
                $calls[] = [$phase, $identity, $file];
                self::$events[] = $phase->value . ':' . $identity;
                if ($identity === 'second' && $phase === Phase::AfterExecute) {
                    throw $denied;
                }
            },
        );
        $this->assertStops($runner->seed(...), $denied);

        self::assertSame([
            [Phase::BeforeLoad, 'first', $firstPath],
            [Phase::BeforeExecute, 'first', $firstPath],
            [Phase::AfterExecute, 'first', $firstPath],
            [Phase::BeforeLoad, 'second', $secondPath],
            [Phase::BeforeExecute, 'second', $secondPath],
            [Phase::AfterExecute, 'second', $secondPath],
        ], $calls);
        self::assertSame([
            'before_load:first', 'load:first', 'before_execute:first', 'run:first', 'after_execute:first',
            'before_load:second', 'load:second', 'before_execute:second', 'run:second', 'after_execute:second',
        ], self::$events);
        self::assertSame([['identity' => 'first']], $connection->select('SELECT identity FROM demo_seeds'));
    }

    public function test_guard_observes_the_transaction_connection_supplied_by_a_proxy(): void
    {
        $this->migration('first');
        $actual = $this->connection;
        $proxy = new class ($actual) extends Connection {
            public function __construct(private Connection $actual)
            {
                parent::__construct(['driver' => 'sqlite', 'database' => ':memory:']);
            }

            public function transaction(callable $callback): mixed
            {
                return $this->actual->transaction($callback);
            }
        };
        $denied = new RuntimeException('unexpected transaction connection');
        $migrator = $this->migrator(
            static function (Action $action, Phase $phase, ConnectionInterface $connection) use ($proxy, $actual, $denied): void {
                if ($phase === Phase::BeforeLoad) {
                    self::assertSame($proxy, $connection);
                } else {
                    self::assertSame(Phase::BeforeExecute, $phase);
                    self::assertSame($actual, $connection);
                    throw $denied;
                }
            },
            $proxy,
        );
        $this->assertStops($migrator->migrate(...), $denied);
        self::assertSame(['load:first'], self::$events);
        self::assertSame([], $this->history->getRan());
    }

    public function test_guard_can_reject_a_changed_pdo_under_the_same_connection_object_after_load(): void
    {
        $this->migration('first');
        $connection = new class (['driver' => 'sqlite', 'database' => ':memory:']) extends Connection {
            public function replacePdo(): void
            {
                $this->pdo = new PDO('sqlite::memory:');
            }
        };
        $initial = $connection->getPdo();
        self::$afterLoad = $connection->replacePdo(...);
        $denied = new RuntimeException('connection changed during file load');
        $migrator = $this->migrator(
            static function (Action $action, Phase $phase, ConnectionInterface $actual) use ($connection, $initial, $denied): void {
                self::assertSame($connection, $actual);
                if ($actual->getPdo() !== $initial) {
                    self::assertSame(Phase::BeforeExecute, $phase);
                    throw $denied;
                }
            },
            $connection,
        );
        $this->assertStops($migrator->migrate(...), $denied);
        self::assertSame(['load:first'], self::$events);
        self::assertSame([], $this->history->getRan());
    }

    public function test_history_checkpoint_supplies_the_repository_connection(): void
    {
        $this->migration('first');
        $historyConnection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $history = new MigrationRepository($historyConnection);
        $denied = new RuntimeException('wrong history connection');
        $migrator = $this->migrator(
            static function (Action $action, Phase $phase, ConnectionInterface $actual) use ($historyConnection, $denied): void {
                if ($phase === Phase::BeforeHistoryWrite) {
                    self::assertSame($historyConnection, $actual);
                    throw $denied;
                }
            },
            history: $history,
        );
        $this->assertStops($migrator->migrate(...), $denied);
        self::assertSame([], $history->getRan());
        self::assertNull($this->connection->selectOne("SELECT name FROM sqlite_master WHERE name = 'step_first'"));
    }

    public function test_guard_reports_a_numeric_basename_as_text(): void
    {
        $this->migration('42');
        $identities = [];
        $migrator = $this->migrator(static function (Action $action, Phase $phase, ConnectionInterface $actual, string $identity) use (&$identities): void {
            $identities[] = $identity;
        });

        $migrator->migrate();

        self::assertSame(['42', '42', '42', '42'], $identities);
        self::assertSame([['migration' => '42', 'batch' => 1]], $this->history->getRan());
    }

    public function test_legacy_constructor_and_loader_override_require_no_guard_initialization(): void
    {
        $this->migration('first');
        $paths = new MigrationPathResolver();
        $paths->addPath($this->directory);
        $migrator = new class ($this->history, $this->connection, $paths) extends Migrator {
            public function __construct(MigrationRepository $repository, ConnectionInterface $connection, MigrationPathResolver $paths)
            {
                $this->repository = $repository;
                $this->connection = $connection;
                $this->paths = $paths;
            }

            protected function resolveMigration(string $file): Migration
            {
                ExecutableStepGuardTest::$events[] = 'custom loader';

                return parent::resolveMigration($file);
            }
        };

        self::assertSame(['first'], $migrator->migrate());
        self::assertSame(['custom loader', 'load:first', 'up:first'], self::$events);
    }

    public function test_loader_failure_propagates_without_running_an_after_execute_checkpoint(): void
    {
        $this->migration('first');
        $this->migration('second');
        $error = new RuntimeException('fixture loading failed');
        self::$afterLoad = static function () use ($error): void {
            throw $error;
        };
        $phases = [];
        $migrator = $this->migrator(static function (Action $action, Phase $phase) use (&$phases): void {
            $phases[] = $phase;
        });

        $this->assertStops($migrator->migrate(...), $error);
        self::assertSame([Phase::BeforeLoad], $phases);
        self::assertSame(['load:first'], self::$events);
        self::assertSame([], $this->history->getRan());
    }

    /** @param list<string> $events */
    private function assertMigrationDenied(Phase $at, array $events): void
    {
        $this->migration('first');
        $this->migration('second');
        $denied = new RuntimeException('checkpoint denied');
        $migrator = $this->migrator(static function (Action $action, Phase $phase) use ($at, $denied): void {
            if ($phase === $at) {
                throw $denied;
            }
        });
        $this->assertStops($migrator->migrate(...), $denied);

        self::assertSame($events, self::$events);
        self::assertSame([], $this->history->getRan());
        self::assertNull($this->connection->selectOne("SELECT name FROM sqlite_master WHERE name = 'step_first'"));
    }

    private function assertStops(Closure $operation, RuntimeException $denied): void
    {
        try {
            $operation();
            self::fail('The runner continued after the guard denied the step.');
        } catch (RuntimeException $error) {
            self::assertSame($denied, $error);
        }
    }

    /** @param (callable(Action, Phase, ConnectionInterface, string, string): void)|null $guard */
    private function migrator(?callable $guard = null, ?ConnectionInterface $connection = null, ?MigrationRepository $history = null): Migrator
    {
        $paths = new MigrationPathResolver();
        $paths->addPath($this->directory);

        return new Migrator($history ?? $this->history, $connection ?? $this->connection, $paths, $guard);
    }

    private function migration(string $identity): string
    {
        $file = $this->directory . '/' . $identity . '.php';
        file_put_contents($file, <<<PHP
        <?php
        use Codemonster\Database\Migrations\Migration;
        use Codemonster\Database\Tests\ExecutableStepGuardTest as Fixture;
        Fixture::\$events[] = 'load:$identity';
        Fixture::\$afterLoad?->__invoke();
        return new class extends Migration {
            public function up(): void {
                Fixture::\$events[] = 'up:$identity';
                Fixture::\$fixtureConnection->statement('CREATE TABLE step_$identity (id INT)');
            }
            public function down(): void {
                Fixture::\$events[] = 'down:$identity';
                Fixture::\$fixtureConnection->statement('DROP TABLE step_$identity');
            }
        };
        PHP);

        return $file;
    }

    private function seed(string $identity): string
    {
        $file = $this->directory . '/' . $identity . '.php';
        file_put_contents($file, <<<PHP
        <?php
        use Codemonster\Database\Seeders\Seeder;
        use Codemonster\Database\Tests\ExecutableStepGuardTest as Fixture;
        Fixture::\$events[] = 'load:$identity';
        return new class extends Seeder {
            public function run(): void {
                Fixture::\$events[] = 'run:$identity';
                Fixture::\$fixtureConnection->statement('INSERT INTO demo_seeds VALUES (?)', ['$identity']);
            }
        };
        PHP);

        return $file;
    }
}
