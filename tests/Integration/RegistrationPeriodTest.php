<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\School;
use App\Entity\User;
use App\Time\ChileTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Self-registration is only possible inside a window the school configures, and
 * is closed until it does. CSV import stays available at any time.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
final class RegistrationPeriodTest extends WebTestCase
{
    private const SLUG = 'liceo-ficticio-electivoia';
    private const RUT = '77123456-5';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testRegistrationIsClosedWithoutDates(): void
    {
        $this->client->request('GET', '/register/'.self::SLUG);

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('body', 'El registro está cerrado');
        self::assertSelectorNotExists('input[name=rut]');
    }

    #[DataProvider('closedWindows')]
    public function testPostIsRejectedOutsideTheWindow(?string $start, ?string $end): void
    {
        $this->setWindow($start, $end);

        $this->client->request('POST', '/register/'.self::SLUG, $this->form());

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->findRegistered(), 'No account may be created while registration is closed.');
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function closedWindows(): iterable
    {
        yield 'no dates' => [null, null];
        yield 'only start' => ['-1 day', null];
        yield 'only end' => [null, '+1 day'];
        yield 'already ended' => ['-2 days', '-1 day'];
        yield 'not started' => ['+1 day', '+2 days'];
    }

    public function testStudentCanRegisterInsideTheWindow(): void
    {
        $this->setWindow('-1 day', '+1 day');

        $this->client->request('POST', '/register/'.self::SLUG, $this->form());

        self::assertResponseRedirects('/login');
        self::assertContains('ROLE_STUDENT', $this->findRegistered()?->getRoles() ?? []);
    }

    public function testAdminConfiguresTheWindowWithoutTouchingEnrollmentDates(): void
    {
        $school = $this->school();
        $enrollmentEnd = $school->getEnrollmentEnd();
        $this->client->loginUser($this->adminOf($school), 'main');

        $crawler = $this->client->request('GET', '/admin/enrollment-period');
        $this->client->submit($crawler->selectButton('Guardar registro')->form([
            'registrationStart' => '2026-09-01T08:00',
            'registrationEnd' => '2026-09-05T23:59',
        ]));

        self::assertResponseRedirects('/admin/enrollment-period');
        $school = $this->school();
        // Chile is UTC-4 in early September.
        self::assertSame('2026-09-06 03:59:00', $school->getRegistrationEnd()?->format('Y-m-d H:i:s'));
        self::assertEquals($enrollmentEnd, $school->getEnrollmentEnd());
    }

    public function testAdminPostWithoutTokenChangesNothing(): void
    {
        $this->client->loginUser($this->adminOf($this->school()), 'main');

        $this->client->request('POST', '/admin/enrollment-period/registration', [
            'registrationStart' => '2026-09-01T08:00',
            'registrationEnd' => '2026-09-05T23:59',
        ]);

        self::assertNull($this->school()->getRegistrationEnd());
    }

    /** @return array<string, string> */
    private function form(): array
    {
        return [
            'fullName' => 'Alumno Registro Prueba',
            'rut' => self::RUT,
            'grade' => '3M',
            'password' => 'Clave1234',
            'confirmPassword' => 'Clave1234',
        ];
    }

    private function setWindow(?string $start, ?string $end): void
    {
        $school = $this->school();
        $school->setRegistrationStart(null === $start ? null : ChileTime::toUtc(new \DateTimeImmutable($start)));
        $school->setRegistrationEnd(null === $end ? null : ChileTime::toUtc(new \DateTimeImmutable($end)));
        $this->em->flush();
    }

    private function findRegistered(): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['rut' => self::RUT]);
    }

    private function cleanUp(): void
    {
        $this->em->clear();
        if (null !== $user = $this->findRegistered()) {
            $this->em->remove($user);
        }
        $this->school()->setRegistrationStart(null)->setRegistrationEnd(null);
        $this->em->flush();
    }

    private function school(): School
    {
        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => self::SLUG]);
        self::assertNotNull($school, 'Run app:usability:seed first.');
        $this->em->refresh($school);

        return $school;
    }

    private function adminOf(School $school): User
    {
        foreach ($this->em->getRepository(User::class)->findBy(['school' => $school]) as $user) {
            if (\in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                return $user;
            }
        }
        self::fail('No ROLE_ADMIN in the seed school.');
    }
}
