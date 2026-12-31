<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The logo points at "/": someone already signed in must land on their own
 * screen, not on the sign-in form. Uses the usability-seed accounts.
 */
final class HomeRedirectTest extends WebTestCase
{
    public function testAnonymousVisitorsGoToSignIn(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseRedirects('/login', 302);
    }

    #[DataProvider('accounts')]
    public function testSignedInUsersGoHome(string $rut, string $home): void
    {
        $client = static::createClient();
        $user = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)->findOneBy(['rut' => $rut]);
        self::assertNotNull($user, 'Run app:usability:seed first.');
        $client->loginUser($user, 'main');

        // Browsers that cached the old permanent redirect still ask for /login.
        foreach (['/', '/login'] as $path) {
            $client->request('GET', $path);
            self::assertResponseRedirects($home, 302);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function accounts(): iterable
    {
        yield 'student' => ['30600001-2', '/student/courses'];
        yield 'teacher' => ['30300001-1', '/teacher/courses'];
        yield 'guardian' => ['31100001-2', '/guardian/dashboard'];
    }
}
