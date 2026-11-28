<?php

namespace App\Service;

/**
 * Issue #17: decides when a course deserves a low-enrollment alert.
 *
 * Before this class the rule lived twice — in AdminReportController::lowEnrollment()
 * and in AlertLowEnrollmentCommand — with the same arithmetic and the same blind
 * spot: neither looked at the enrollment deadline. A course at 10% occupancy with
 * the deadline three months away is not urgent; the same course closing next week
 * is. This service owns both halves of the rule so the report, the command and the
 * scheduler cannot drift apart again.
 *
 * It is intentionally pure: it receives the numbers and the clock, so it is
 * testable without a database.
 */
class LowEnrollmentAlertService
{
    /** "menos del 30%" — strict: exactly 30% is not below. */
    public const THRESHOLD = 0.30;

    /** "1 semana antes del cierre" — inclusive: today through 7 days ahead. */
    public const WINDOW_DAYS = 7;

    /**
     * @param int                     $enrolled  how many students are enrolled
     * @param int                     $capacity  the course's max capacity
     * @param \DateTimeImmutable|null $deadline  the enrollment deadline, if the course has one
     * @param \DateTimeImmutable      $now       the reference "today"
     * @param float                   $threshold occupancy ratio below which a course is low
     *
     * @return array{
     *     pct: float,
     *     below_threshold: bool,
     *     days_to_deadline: int|null,
     *     alerting: bool
     * }
     */
    public function evaluate(
        int $enrolled,
        int $capacity,
        ?\DateTimeImmutable $deadline,
        \DateTimeImmutable $now,
        float $threshold = self::THRESHOLD,
    ): array {
        $ratio = $capacity > 0 ? $enrolled / $capacity : 0.0;
        $belowThreshold = $ratio < $threshold;

        $daysToDeadline = null;
        if (null !== $deadline) {
            // Compare calendar days, not seconds: a deadline at 23:00 tomorrow is
            // "1 day away" for a human, even though it is 1.54 days in seconds.
            $daysToDeadline = (int) $now->setTime(0, 0)->diff($deadline->setTime(0, 0))->format('%r%a');
        }

        $insideWindow = null !== $daysToDeadline
            && $daysToDeadline >= 0
            && $daysToDeadline <= self::WINDOW_DAYS;

        return [
            'pct' => round($ratio * 100, 2),
            'below_threshold' => $belowThreshold,
            'days_to_deadline' => $daysToDeadline,
            'alerting' => $belowThreshold && $insideWindow,
        ];
    }
}
