<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Uses the usability-seed accounts. */
final class TeacherAttendanceViewTest extends WebTestCase
{
    public function testTakeAttendanceOpensTheFormAndEveryOptionIsNamed(): void
    {
        $client = static::createClient();
        $teacher = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)->findOneBy(['rut' => '30300001-1']);
        self::assertNotNull($teacher, 'Run app:usability:seed first.');
        $client->loginUser($teacher, 'main');

        $crawler = $client->request('GET', '/teacher/courses');
        self::assertGreaterThan(0, $crawler->filter('.al-desplegable a[href$="/students"]')->count(), 'The student list stays reachable from the menu.');

        $crawler = $client->click($crawler->selectLink('Pasar lista')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Libro de Asistencia');

        $options = $crawler->filter('input[type="radio"]');
        self::assertGreaterThan(0, $options->count());
        self::assertSame($options->count(), $crawler->filter('input[type="radio"][aria-label*=": "]')->count());
    }
}
