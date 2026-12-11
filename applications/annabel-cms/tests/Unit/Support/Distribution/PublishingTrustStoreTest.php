<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Support\Distribution\Licensing\PublishingTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use PHPUnit\Framework\TestCase;

final class PublishingTrustStoreTest extends TestCase
{
    public function testClockOnlyAdvanceLeavesProjectionUsable(): void
    {
        $initial = new TrustSnapshot(1, str_repeat('1', 64), ['clockFloor' => 100, 'licenses' => ['lease' => 'current']]);
        $clock = new TrustSnapshot(2, str_repeat('2', 64), ['clockFloor' => 101, 'licenses' => ['lease' => 'current']]);
        $verified = new TrustSnapshot(3, str_repeat('3', 64), ['clockFloor' => 101, 'licenses' => ['lease' => 'revoked']]);
        $backing = $this->createMock(TrustStore::class);
        $before = 0;
        $store = new PublishingTrustStore($backing, static function () use (&$before): void {
            ++$before;
        });
        $backing->expects(self::exactly(3))->method('advance')->willReturnCallback(
            static function (TrustSnapshot $old, array $new) use ($initial, $clock, $verified, &$before): TrustSnapshot {
                if ($old === $initial) {
                    self::assertSame($clock->state, $new);
                    self::assertSame(0, $before);

                    return $clock;
                }
                self::assertSame($verified->state, $new);
                self::assertGreaterThan(0, $before);

                return $verified;
            },
        );
        self::assertSame($clock, $store->advance($initial, $clock->state));
        self::assertSame($verified, $store->advance($clock, $verified->state));
        self::assertSame($verified, $store->advance($verified, $verified->state));
        self::assertSame(2, $before);
    }
}
