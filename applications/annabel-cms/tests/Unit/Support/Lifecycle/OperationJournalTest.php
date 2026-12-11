<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Lifecycle;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Lifecycle\ExtensionLifecycleCoordinator;
use Codemonster\Cms\Support\Lifecycle\OperationJournal;
use Codemonster\Cms\Support\Lifecycle\OperationPhase;
use Codemonster\Cms\Support\Lifecycle\OperationPlan;
use Codemonster\Database\DatabaseManager;
use DateTimeImmutable;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

final class OperationJournalTest extends TestCase
{
    protected function tearDown(): void
    {
        Application::resetInstance();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJournalUsesTheActualMigrationAndGuardsConcurrentOrStaleAttempts(): void
    {
        $journal = $this->journal();
        $installation = str_repeat('a', 32);
        $plan = new OperationPlan(
            $installation,
            str_repeat('b', 64),
            str_repeat('c', 64),
            'module',
            'example/minimal',
            'enable',
            null,
            ['version' => '1.0.0', 'digest' => str_repeat('e', 64)],
            [],
            [],
        );
        $first = str_repeat('1', 32);
        $second = str_repeat('2', 32);
        self::assertSame('0', $journal->observedRevision($installation, 'module', 'example/minimal'));

        $journal->prepare($plan, $first, '1');
        self::assertSame($first, $journal->active($installation)['operation_id']);
        $busy = false;
        try {
            $journal->prepare($plan, $second, '1');
        } catch (RuntimeException) {
            $busy = true;
        }
        self::assertTrue($busy, 'A second active attempt must be rejected.');
        try {
            $journal->record($installation, $first, 2, OperationPhase::Applying, 'schema_begin');
            self::fail('The stale revision must be rejected.');
        } catch (RuntimeException $error) {
            self::assertSame('extension_checkpoint_conflict', $error->getMessage());
        }

        $journal->record($installation, $first, 1, OperationPhase::Applying, 'begin');
        $journal->record($installation, $first, 2, OperationPhase::Verified, 'verify');
        $journal->record($installation, $first, 3, OperationPhase::Completed, 'complete');
        self::assertNull($journal->active($installation));
        self::assertSame('completed', $journal->find($installation, $first)['phase']);
        $revision = $journal->observedRevision($installation, 'module', 'example/minimal');

        $journal->prepare($plan, $second, '1');
        self::assertNotSame($revision, $journal->observedRevision($installation, 'module', 'example/minimal'));
        self::assertSame($second, $journal->active($installation)['operation_id']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOperatorStatusUsesABoundedHistoryWithoutReceiptEvidence(): void
    {
        $journal = $this->journal();
        $installation = str_repeat('a', 32);
        $operation = str_repeat('1', 32);
        $evidence = str_repeat('e', 64);
        $plan = new OperationPlan(
            $installation,
            str_repeat('b', 64),
            str_repeat('c', 64),
            'module',
            'example/minimal',
            'install',
            null,
            ['version' => '1.0.0', 'digest' => $evidence],
            [],
            [],
        );
        $journal->prepare($plan, $operation, '1');
        $journal->record($installation, $operation, 1, OperationPhase::Applying, 's1_s3_prepare', $evidence);
        for ($revision = 2; $revision <= 65; ++$revision) {
            $journal->record($installation, $operation, $revision, OperationPhase::Applying, 'migration_intent', $evidence);
        }
        $journal->record($installation, $operation, 66, OperationPhase::Applying, 'schema_installed_disabled', $evidence);

        $row = $journal->find($installation, $operation);
        $outcome = new ReflectionMethod(ExtensionLifecycleCoordinator::class, 'outcome');
        $summary = $outcome->invoke(null, $row);
        $detail = $outcome->invoke(null, $row, true);

        self::assertArrayNotHasKey('history', $summary);
        self::assertSame($summary, array_diff_key($detail, ['history' => true]));
        self::assertSame(67, $detail['revision']);
        self::assertSame('applying', $detail['phase']);
        self::assertSame('schema_installed_disabled', $detail['checkpoint']);
        self::assertSame(2, $detail['history']['omitted']);
        $checkpoint = ['step' => 'migration_intent', 'phase' => 'applying', 'at' => gmdate('Y-m-d\TH:i:s\Z', 1796112000)];
        self::assertSame([
            ...array_fill(0, 63, $checkpoint),
            ['step' => 'schema_installed_disabled'] + $checkpoint,
        ], $detail['history']['checkpoints']);
        self::assertStringNotContainsString($evidence, json_encode($detail, JSON_THROW_ON_ERROR));
        self::assertSame($detail, $outcome->invoke(null, $journal->find($installation, $operation), true));
        self::assertSame($row, $journal->find($installation, $operation));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testManagementWaitsForInitialParticipationFromProtectedSourceOrActiveJournal(): void
    {
        $temporary = realpath(sys_get_temp_dir());
        self::assertIsString($temporary);
        for ($path = $temporary; $path !== '/'; $path = dirname($path)) {
            if ((fileperms($path) & 0022) !== 0) {
                self::markTestSkipped('Requires a protected TMPDIR for the installation writer fence.');
            }
        }
        $directory = $temporary . '/annabel-participation-guard-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));
        $previous = $_ENV;
        try {
            self::assertSame(0, file_put_contents($directory . '/operation.lock', ''));
            self::assertSame(5, file_put_contents($directory . '/writers', "open\n"));
            $_ENV['CMS_EXTENSION_LIFECYCLE_DIR'] = $directory;
            $lock = new ModuleOperationLock($directory, exclusive: true);
            $journal = $this->journal();
            $installation = str_repeat('a', 32);
            $source = str_repeat('1', 32);
            $lock->closeWriters($source);
            $journal->requireNoInitialParticipation($installation, $lock);

            $lock->writeRestoreRecord($source, 'participation-source', ['version' => 1]);
            self::assertNull($journal->active($installation));
            $this->assertManagementBlocked($journal, $installation, $lock);

            $lock->bindRecovery($source, str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64));
            $lock->reopenWriters($source);
            $journal->requireNoInitialParticipation($installation, $lock);
            $plan = new OperationPlan(
                $installation,
                str_repeat('e', 64),
                str_repeat('f', 64),
                'participation',
                'reference',
                'provision',
                null,
                null,
                [],
                [],
            );
            $journal->prepare($plan, str_repeat('2', 32), 'uid:1');
            self::assertNull($lock->writersClosedFor());
            $this->assertManagementBlocked($journal, $installation, $lock);
        } finally {
            unset($lock);
            $_ENV = $previous;
            foreach (new FilesystemIterator($directory) as $entry) {
                unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }

    private function assertManagementBlocked(OperationJournal $journal, string $installation, ModuleOperationLock $lock): void
    {
        try {
            $journal->requireNoInitialParticipation($installation, $lock);
            self::fail('An in-flight initial participation transition must block management.');
        } catch (ModuleBootFailure $failure) {
            self::assertSame('participation_initial_lifecycle_required', $failure->getMessage());
        }
    }

    private function journal(): OperationJournal
    {
        $framework = dirname((string) (new ReflectionClass(Application::class))->getFileName());
        require_once $framework . '/helpers/app.php';
        $app = new Application(autoBootstrap: false);
        $config = ['database' => ':memory:', 'driver' => 'sqlite'];
        $app->getContainer()->instance(DatabaseManager::class, new DatabaseManager([
            'default' => 'sqlite', 'connections' => ['sqlite' => $config],
        ]));
        $migration = require dirname(__DIR__, 4) . '/app/Modules/Core/database/migrations/2026_12_01_000002_create_extension_operations.php';
        $migration->up();

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1796112000'));

        return new OperationJournal(db(), $clock);
    }
}
