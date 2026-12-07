<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Settings;

use Codemonster\Cms\Modules\Settings\Services\SiteCalendar;
use Codemonster\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

final class SiteCalendarTest extends TestCase
{
    public function testResolvesTheLocalMinuteToUtcAcrossMidnightAndFractionalOffsets(): void
    {
        $calendar = new SiteCalendar('Asia/Kathmandu');

        self::assertSame(
            '2026-12-06 18:30:00',
            $calendar->resolveLocalMinute('2026-12-07T00:15')?->format(DateTime::DATABASE_FORMAT),
        );
        self::assertSame(
            '2026-12-07 06:10:00',
            (new SiteCalendar())->resolveLocalMinute('2026-12-07T06:10')?->format(DateTime::DATABASE_FORMAT),
        );
        self::assertNull($calendar->resolveLocalMinute('2026-02-29T04:30'));
        self::assertNull($calendar->resolveLocalMinute('1000-01-01T00:00'));
    }

    public function testGapsAndRepeatedMinutesAreRejectedEvenWithHalfHourTransitions(): void
    {
        $calendar = new SiteCalendar('Australia/Lord_Howe');

        self::assertNull($calendar->resolveLocalMinute('2026-10-04T02:15'));
        self::assertNull($calendar->resolveLocalMinute('2026-04-05T01:45'));
        self::assertSame(
            '2026-10-03 15:30:00',
            $calendar->resolveLocalMinute('2026-10-04T02:30')?->format(DateTime::DATABASE_FORMAT),
        );
    }

    public function testFormatsTheLocalDateAndTimeWithoutChangingTheInstant(): void
    {
        $instant = DateTime::fromFormat(DateTime::DATABASE_FORMAT, '2026-12-07 21:05:00');
        $calendar = new SiteCalendar('Asia/Novosibirsk', 'd.m.Y', 'g:i A');

        self::assertSame('08.12.2026 4:05 AM', $calendar->format($instant));
        self::assertSame('2026-12-07T21:05:00+00:00', $instant->format(DATE_ATOM));
    }

    public function testEditorWallMinuteFollowsTheServerTimeZoneDatabase(): void
    {
        $timezone = 'America/Vancouver';
        $instant = new \DateTimeImmutable('2026-11-01T12:05:33Z');
        $calendar = new SiteCalendar($timezone);

        $expected = $instant->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d\TH:i');
        self::assertSame($expected, $calendar->wallMinute($instant));
        self::assertSame('', $calendar->wallMinute(null));
        self::assertSame('2026-11-01 12:05:00', $calendar->resolveLocalMinute($expected)?->format(DateTime::DATABASE_FORMAT));
        self::assertSame('12:05:33', $instant->format('H:i:s'));
    }
}
