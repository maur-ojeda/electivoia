<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class ChileDateExtension extends AbstractExtension
{
    private const TZ = 'America/Santiago';

    public function getFilters(): array
    {
        return [
            new TwigFilter('chile_date', $this->format(...)),
        ];
    }

    public function format(\DateTimeInterface|string|null $date, string $format = 'd/m/Y'): string
    {
        if (null === $date) {
            return '';
        }
        if (is_string($date)) {
            $date = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
        }

        return \DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new \DateTimeZone(self::TZ))
            ->format($format);
    }
}
