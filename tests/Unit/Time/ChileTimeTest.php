<?php

declare(strict_types=1);

namespace App\Tests\Unit\Time;

use App\Time\ChileTime;
use PHPUnit\Framework\TestCase;

/**
 * HU-S06 S1/S2: storage is UTC, wall time in the UI is America/Santiago.
 * These cases pin the conversion at both sides of the Chilean DST switches.
 */
final class ChileTimeTest extends TestCase
{
    public function testWinterWallTimeConvertsToUtc(): void
    {
        // July = winter, UTC-4. 23:59 Chile = 03:59 UTC next day.
        $utc = ChileTime::toUtc('2026-07-15 23:59');

        self::assertNotNull($utc);
        self::assertSame('UTC', $utc->getTimezone()->getName());
        self::assertSame('2026-07-16 03:59:00', $utc->format('Y-m-d H:i:s'));
    }

    public function testSummerWallTimeConvertsToUtc(): void
    {
        // November = summer, UTC-3. 23:59 Chile = 02:59 UTC next day.
        $utc = ChileTime::toUtc('2026-11-15 23:59');

        self::assertNotNull($utc);
        self::assertSame('2026-11-16 02:59:00', $utc->format('Y-m-d H:i:s'));
    }

    public function testDstEndAutumnKeepsWallTimeDistinct(): void
    {
        // DST ends at 24:00 on Sat 2026-04-04: 23:59 is still UTC-3.
        $before = ChileTime::toUtc('2026-04-04 23:59');
        self::assertSame('2026-04-05 02:59:00', $before?->format('Y-m-d H:i:s'));

        // From 00:00 on Sun 2026-04-05 the offset is UTC-4.
        $after = ChileTime::toUtc('2026-04-05 00:00');
        self::assertSame('2026-04-05 04:00:00', $after?->format('Y-m-d H:i:s'));
    }

    public function testDstStartSpringSkipsTheMissingHour(): void
    {
        // DST starts at 24:00 on Sat 2026-09-05: 23:59 is UTC-4.
        $before = ChileTime::toUtc('2026-09-05 23:59');
        self::assertSame('2026-09-06 03:59:00', $before?->format('Y-m-d H:i:s'));

        // From 00:00 on Sun 2026-09-06 the offset is UTC-3.
        $after = ChileTime::toUtc('2026-09-06 00:00');
        self::assertSame('2026-09-06 04:00:00', $after?->format('Y-m-d H:i:s'));
    }

    public function testRoundTripPreservesWallTime(): void
    {
        foreach (['2026-07-15 23:59', '2026-11-15 23:59', '2026-04-05 00:00'] as $wall) {
            $utc = ChileTime::toUtc($wall);
            self::assertNotNull($utc);

            $back = ChileTime::toChile($utc);
            self::assertSame('America/Santiago', $back->getTimezone()->getName());
            self::assertSame($wall, $back->format('Y-m-d H:i'));
        }
    }

    public function testToUtcAcceptsAnInstantWithoutShiftingIt(): void
    {
        // An instant is already absolute: converting it must not reinterpret it.
        $instant = new \DateTimeImmutable('2026-11-15 12:00:00', new \DateTimeZone('America/Santiago'));

        $utc = ChileTime::toUtc($instant);

        self::assertNotNull($utc);
        self::assertSame('2026-11-15 15:00:00', $utc->format('Y-m-d H:i:s'));
    }

    public function testToUtcReturnsNullForNull(): void
    {
        self::assertNull(ChileTime::toUtc(null));
        self::assertNull(ChileTime::toUtc(''));
    }

    public function testWallTimeFormatForDatetimeLocal(): void
    {
        $utc = new \DateTimeImmutable('2026-11-15 15:00:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-11-15T12:00', ChileTime::wallTime($utc));
    }

    public function testNowIsReturnedInChileTime(): void
    {
        self::assertSame('America/Santiago', ChileTime::now()->getTimezone()->getName());
    }
}
