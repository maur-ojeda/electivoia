<?php

namespace App\Tests\Unit\Service;

use App\Service\LowEnrollmentAlertService;
use PHPUnit\Framework\TestCase;

/**
 * Issue #17: a course "needs an alert" only when it is under 30% occupancy AND
 * its enrollment deadline falls within the next 7 days.
 *
 * The rule lived duplicated in the report controller and in
 * app:alert-low-enrollment, and neither looked at the deadline at all.
 *
 * Product decisions pinned here (see odd/tasks/hu-r04-alertas-baja-inscripcion.md):
 *  - "menos del 30%" is strict: exactly 30% does not alert.
 *  - "1 semana antes del cierre" is an inclusive window: today (0 days) through
 *    7 days ahead.
 *  - A deadline already in the past is not an alert: enrollment closed, the
 *    warning is no longer actionable.
 *  - A course without a deadline cannot be "1 week before closing", so it never
 *    alerts. It still shows in the report as a low-enrollment course.
 */
class LowEnrollmentAlertServiceTest extends TestCase
{
    private LowEnrollmentAlertService $service;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->service = new LowEnrollmentAlertService();
        $this->now = new \DateTimeImmutable('2026-11-28 10:00:00');
    }

    public function testUnderThirtyPercentInsideTheWindowAlerts(): void
    {
        $result = $this->service->evaluate(2, 10, $this->now->modify('+3 days'), $this->now);

        $this->assertTrue($result['below_threshold']);
        $this->assertSame(20.0, $result['pct'], '2 of 10 is 20%.');
        $this->assertSame(3, $result['days_to_deadline']);
        $this->assertTrue($result['alerting'], '20% with the deadline in 3 days must alert.');
    }

    public function testExactlyThirtyPercentDoesNotAlert(): void
    {
        $result = $this->service->evaluate(3, 10, $this->now->modify('+3 days'), $this->now);

        // 3/10 is 30% exactly, so this is the boundary of "menos del 30%".
        $this->assertSame(30.0, $result['pct']);
        $this->assertFalse($result['below_threshold'], '"menos del 30%" is strict: 30% is not below.');
        $this->assertFalse($result['alerting']);
    }

    public function testSevenDaysAheadIsStillInsideTheWindow(): void
    {
        $result = $this->service->evaluate(1, 10, $this->now->modify('+7 days'), $this->now);

        $this->assertSame(7, $result['days_to_deadline']);
        $this->assertTrue($result['alerting'], 'The window is inclusive: 7 days ahead still alerts.');
    }

    public function testEightDaysAheadIsOutsideTheWindow(): void
    {
        $result = $this->service->evaluate(1, 10, $this->now->modify('+8 days'), $this->now);

        $this->assertSame(8, $result['days_to_deadline']);
        $this->assertFalse($result['alerting'], '8 days ahead is too early to alert.');
    }

    public function testDeadlineTodayAlerts(): void
    {
        $result = $this->service->evaluate(1, 10, $this->now, $this->now);

        $this->assertSame(0, $result['days_to_deadline']);
        $this->assertTrue($result['alerting'], 'Closing today is the last chance to alert.');
    }

    public function testPastDeadlineDoesNotAlert(): void
    {
        $result = $this->service->evaluate(1, 10, $this->now->modify('-2 days'), $this->now);

        $this->assertSame(-2, $result['days_to_deadline']);
        $this->assertFalse($result['alerting'], 'Enrollment already closed: the warning is no longer actionable.');
    }

    public function testCourseWithoutDeadlineNeverAlerts(): void
    {
        $result = $this->service->evaluate(1, 10, null, $this->now);

        $this->assertNull($result['days_to_deadline']);
        $this->assertTrue($result['below_threshold'], 'It is still a low-enrollment course.');
        $this->assertFalse($result['alerting'], 'Without a deadline there is no "one week before closing".');
    }

    public function testZeroCapacityIsTreatedAsZeroPercent(): void
    {
        $result = $this->service->evaluate(0, 0, $this->now->modify('+2 days'), $this->now);

        $this->assertSame(0.0, $result['pct'], 'A course without capacity reports 0%, the behaviour the report already had.');
        $this->assertTrue($result['alerting']);
    }
}
