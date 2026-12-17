<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AttendanceMacroTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $loader = new FilesystemLoader(\dirname(__DIR__, 3).'/templates');
        $this->twig = new Environment($loader);
    }

    public function testAttendanceColorThresholdIs75(): void
    {
        self::assertSame('green', $this->render('attendance_color(75)'));
        self::assertSame('green', $this->render('attendance_color(100)'));
        self::assertSame('red', $this->render('attendance_color(74)'));
        self::assertSame('red', $this->render('attendance_color(50)'));
        self::assertSame('red', $this->render('attendance_color(0)'));
        self::assertSame('gray', $this->render('attendance_color(null)'));
    }

    public function testBorderClassFollowsAttendanceColor(): void
    {
        self::assertStringContainsString('border-green-500', $this->render('border(75)'));
        self::assertStringContainsString('border-red-500', $this->render('border(74)'));
        self::assertStringContainsString('border-gray-200', $this->render('border(null)'));
    }

    public function testTextClassFollowsAttendanceColor(): void
    {
        self::assertStringContainsString('text-green-600', $this->render('text(75)'));
        self::assertStringContainsString('text-red-600', $this->render('text(74)'));
    }

    public function testBadgeShowsPercentageAndSessions(): void
    {
        $badge = $this->render('badge(60, 3, 5)');

        self::assertStringContainsString('60%', $badge);
        self::assertStringContainsString('text-red-600', $badge);
        self::assertStringContainsString('3/5 sesiones', $badge);
    }

    private function render(string $call): string
    {
        $template = sprintf(
            "{%% import 'macros/_attendance.html.twig' as att %%}{{ att.%s }}",
            $call,
        );

        return trim($this->twig->createTemplate($template)->render([]));
    }
}
