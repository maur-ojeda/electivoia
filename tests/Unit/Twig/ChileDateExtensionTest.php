<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\ChileDateExtension;
use PHPUnit\Framework\TestCase;

final class ChileDateExtensionTest extends TestCase
{
    private ChileDateExtension $ext;

    protected function setUp(): void
    {
        $this->ext = new ChileDateExtension();
    }

    public function testConvertsUtcToSantiago(): void
    {
        // 2026-03-15 03:00 UTC = 2026-03-15 00:00 Chile (UTC-3 verano)
        $utc = new \DateTimeImmutable('2026-03-15 03:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('15/03/2026', $this->ext->format($utc, 'd/m/Y'));
        $this->assertSame('00:00', $this->ext->format($utc, 'H:i'));
    }

    public function testConvertsUtcToSantiagoWinter(): void
    {
        // 2026-07-15 04:00 UTC = 2026-07-15 00:00 Chile (UTC-4 invierno)
        $utc = new \DateTimeImmutable('2026-07-15 04:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('15/07/2026', $this->ext->format($utc, 'd/m/Y'));
        $this->assertSame('00:00', $this->ext->format($utc, 'H:i'));
    }

    public function testDatetimeLocalFormat(): void
    {
        $utc = new \DateTimeImmutable('2026-11-15 06:00:00', new \DateTimeZone('UTC'));
        // UTC-3 en verano: 03:00 Chile
        $this->assertSame('2026-11-15T03:00', $this->ext->format($utc, 'Y-m-d\TH:i'));
    }

    public function testNullReturnsEmptyString(): void
    {
        $this->assertSame('', $this->ext->format(null));
    }

    public function testStringInput(): void
    {
        $this->assertSame('', $this->ext->format(null, 'd/m/Y'));
    }

    public function testFilterRegistered(): void
    {
        $filters = array_map(fn ($f) => $f->getName(), $this->ext->getFilters());
        $this->assertContains('chile_date', $filters);
    }

    public function testDstTransitionSummer(): void
    {
        // Chile cambia a horario de verano a las 00:00 del primer sábado de septiembre
        // 2026-09-05 04:00 UTC (antes del cambio, UTC-4) = 2026-09-05 00:00 Chile
        $before = new \DateTimeImmutable('2026-09-05 04:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('05/09/2026 00:00', $this->ext->format($before, 'd/m/Y H:i'));
    }
}
