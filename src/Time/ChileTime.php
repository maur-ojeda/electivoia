<?php

declare(strict_types=1);

namespace App\Time;

/**
 * HU-S06: the application stores every date in UTC and only converts at the
 * edges — wall time typed by a Chilean user on the way in, wall time rendered
 * to a Chilean user on the way out.
 *
 * Centralising the conversion here keeps the two DST switches of Chile in one
 * testable place instead of repeating the timezone name across controllers.
 */
final class ChileTime
{
    public const TZ = 'America/Santiago';
    public const STORAGE_TZ = 'UTC';

    private function __construct()
    {
    }

    /**
     * Interprets a wall time typed in Chile and returns the same instant in UTC.
     *
     * A string is treated as a Chile wall time (the value of a `datetime-local`
     * input carries no offset). A DateTimeInterface is already an absolute
     * instant, so it is only moved to UTC, never reinterpreted.
     */
    public static function toUtc(string|\DateTimeInterface|null $value): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        if (\is_string($value)) {
            $value = trim($value);
            if ('' === $value) {
                return null;
            }

            return (new \DateTimeImmutable($value, new \DateTimeZone(self::TZ)))
                ->setTimezone(new \DateTimeZone(self::STORAGE_TZ));
        }

        return \DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new \DateTimeZone(self::STORAGE_TZ));
    }

    /**
     * Converts any instant to the Chilean timezone for display.
     */
    public static function toChile(\DateTimeInterface $value): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new \DateTimeZone(self::TZ));
    }

    /**
     * Formats an instant for a `datetime-local` input: Chilean wall time, no offset.
     */
    public static function wallTime(\DateTimeInterface $value): string
    {
        return self::toChile($value)->format('Y-m-d\TH:i');
    }

    /**
     * Current instant, expressed in Chilean time.
     */
    public static function now(): \DateTimeImmutable
    {
        return self::toChile(new \DateTimeImmutable('now', new \DateTimeZone(self::STORAGE_TZ)));
    }
}
