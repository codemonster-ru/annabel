<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Lifecycle;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Support\Lifecycle\OperationJournal;
use Codemonster\Cms\Support\Lifecycle\OperationPhase;
use Codemonster\Cms\Support\Lifecycle\OperationPlan;
use Codemonster\Database\DatabaseManager;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionClass;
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
        $journal = new OperationJournal(db(), $clock);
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
}
