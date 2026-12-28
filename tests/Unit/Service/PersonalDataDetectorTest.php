<?php

namespace App\Tests\Unit\Service;

use App\Service\PersonalDataDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PersonalDataDetectorTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function personalMessages(): iterable
    {
        yield 'rut with dots' => ['mi run 21.345.678-9'];
        yield 'rut without dots' => ['es 21345678-K'];
        yield 'email' => ['escríbeme a ana.perez@gmail.com'];
        yield 'mobile' => ['llámame al +56 9 8765 4321'];
        yield 'own first name' => ['soy josé y quiero filosofía'];
        yield 'own surname without accent' => ['habla Munoz'];
        yield 'introduction' => ['Me llamo Pedro'];
        yield 'address' => ['mi dirección es Los Aromos 123'];
    }

    #[DataProvider('personalMessages')]
    public function testDetectsPersonalData(string $message): void
    {
        $this->assertTrue((new PersonalDataDetector())->detect($message, 'José del Carmen Muñoz'));
    }

    /** @return iterable<string, array{string}> */
    public static function harmlessMessages(): iterable
    {
        yield 'course question' => ['¿Qué cursos hay del área de ciencias?'];
        yield 'schedule' => ['¿Hay algo el lunes de 10:00 a 11:30?'];
        yield 'grade and seats' => ['Voy en 3M, quedan 25 cupos en 2027?'];
    }

    #[DataProvider('harmlessMessages')]
    public function testAllowsCourseQuestions(string $message): void
    {
        $this->assertFalse((new PersonalDataDetector())->detect($message, 'José del Carmen Muñoz'));
    }
}
