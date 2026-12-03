<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Lifecycle;

use Codemonster\Cms\Support\Lifecycle\OperationPhase;
use Codemonster\Cms\Support\Lifecycle\OperationPlan;
use Codemonster\Cms\Support\Lifecycle\PlanConfirmation;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class PlanConfirmationTest extends TestCase
{
    public function testConfirmationBindsExactVersionActorAndMonotonicRevision(): void
    {
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1796112000'));
        $confirmation = new PlanConfirmation($clock, 'test-key');
        $plan = $this->plan('1.0.1', '48:4');
        $preview = $confirmation->issue($plan, '10');

        self::assertSame($preview['operationId'], $confirmation->verify($plan, '10', $preview['token']));
        self::assertNull($confirmation->verify($plan, '11', $preview['token']));
        self::assertNull($confirmation->verify($this->plan('1.0.2', '48:4'), '10', $preview['token']));
        self::assertNull($confirmation->verify($this->plan('1.0.1', '50:4'), '10', $preview['token']));
        self::assertNull($confirmation->verify($plan, '10', $preview['token'] . '0'));
    }

    public function testExpiredConfirmationCannotBeApplied(): void
    {
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturnOnConsecutiveCalls(
            new DateTimeImmutable('@1796112000'),
            new DateTimeImmutable('@' . (1796112000 + PlanConfirmation::LIFETIME_SECONDS)),
        );
        $confirmation = new PlanConfirmation($clock, 'test-key');
        $plan = $this->plan('1.0.1', '48:4');
        $issued = $confirmation->issue($plan, '10');

        self::assertNull($confirmation->verify($plan, '10', $issued['token']));
    }

    public function testTerminalPhasesCannotBeReopened(): void
    {
        self::assertTrue(OperationPhase::Prepared->permits(OperationPhase::Applying));
        self::assertFalse(OperationPhase::Prepared->permits(OperationPhase::Completed));
        self::assertFalse(OperationPhase::Applying->permits(OperationPhase::Aborted));
        self::assertTrue(OperationPhase::Applying->permits(OperationPhase::RecoveryRequired));
        self::assertTrue(OperationPhase::Verified->permits(OperationPhase::Completed));
        self::assertFalse(OperationPhase::Completed->permits(OperationPhase::Applying));
    }

    private function plan(string $version, string $revision): OperationPlan
    {
        return new OperationPlan(
            str_repeat('a', 32),
            str_repeat('b', 64),
            str_repeat('c', 64),
            'module',
            'northstar/noticeboard',
            'update',
            ['version' => '1.0.0', 'digest' => str_repeat('d', 64)],
            ['version' => $version, 'digest' => str_repeat('e', 64)],
            ['operationRevision' => $revision],
            [],
        );
    }
}
