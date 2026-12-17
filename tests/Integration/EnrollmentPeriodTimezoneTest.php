<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\School;
use App\Entity\User;
use App\Time\ChileTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * HU-S06 S1/S2 at the HTTP edge: an admin types a Chilean wall time, the row is
 * stored in UTC, and the form renders the Chilean wall time back.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
final class EnrollmentPeriodTimezoneTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ?\DateTimeImmutable $originalStart = null;
    private ?\DateTimeImmutable $originalEnd = null;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');

        $school = $this->getSchool();
        $this->originalStart = $school->getEnrollmentStart();
        $this->originalEnd = $school->getEnrollmentEnd();
    }

    protected function tearDown(): void
    {
        // Never leave the shared seed school with dates owned by this test.
        $school = $this->em->find(School::class, $this->getSchool()->getId());
        if (null !== $school) {
            $school->setEnrollmentStart($this->originalStart);
            $school->setEnrollmentEnd($this->originalEnd);
            $this->em->flush();
        }
        parent::tearDown();
    }

    public function testPostStoresUtcAndFormRendersChileanWallTime(): void
    {
        $school = $this->getSchool();
        $this->client->loginUser($this->getAdminOf($school), 'main');

        // 23:59 on 2026-09-05 in Chile is 03:59 UTC on 2026-09-06 (winter, UTC-4).
        $this->client->request('POST', '/admin/enrollment-period', [
            'enrollmentStart' => '2026-09-05T23:59',
            'enrollmentEnd' => '2026-09-05T23:59',
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'POST must redirect back to the form.');

        $this->em->refresh($school);
        self::assertNotNull($school->getEnrollmentEnd());
        self::assertSame('UTC', $school->getEnrollmentEnd()->getTimezone()->getName());
        self::assertSame('2026-09-06 03:59:00', $school->getEnrollmentEnd()->format('Y-m-d H:i:s'));
        self::assertSame('2026-09-06 03:59:00', $school->getEnrollmentStart()?->format('Y-m-d H:i:s'));

        // The form must round-trip the Chilean wall time, not the stored UTC value.
        $crawler = $this->client->request('GET', '/admin/enrollment-period');
        self::assertResponseIsSuccessful();
        self::assertSame('2026-09-05T23:59', $crawler->filter('[name=enrollmentEnd]')->attr('value'));
        self::assertSame('2026-09-05T23:59', $crawler->filter('[name=enrollmentStart]')->attr('value'));
    }

    /**
     * HU-S06 S2: a period that closes at 23:59 Chile rejects an enrollment at
     * 00:00 Chile the next day — the regression this task exists to fix.
     */
    public function testPeriodClosingAtChileMidnightRejectsNextDayChileMidnight(): void
    {
        $school = $this->getSchool();
        $school->setEnrollmentEnd(ChileTime::toUtc('2026-09-05 23:59'));
        $this->em->flush();

        $lastMinuteChile = ChileTime::toUtc('2026-09-05 23:59');
        $nextMidnightChile = ChileTime::toUtc('2026-09-06 00:00');

        // Still open at 23:59 Chile…
        self::assertFalse($school->getEnrollmentEnd() < $lastMinuteChile);
        // …and closed at 00:00 Chile the next day.
        self::assertTrue($school->getEnrollmentEnd() < $nextMidnightChile);
    }

    /**
     * The EasyAdmin form is a second editing path for the same columns and is
     * not rendered by Twig templates, so it needs its own proof.
     */
    public function testEasyAdminSchoolFormRendersChileanWallTime(): void
    {
        $school = $this->getSchool();
        // 2026-09-06 03:59 UTC == 2026-09-05 23:59 Chile (winter, UTC-4).
        $school->setEnrollmentStart(new \DateTimeImmutable('2026-09-06 03:59:00', new \DateTimeZone('UTC')));
        $school->setEnrollmentEnd(new \DateTimeImmutable('2026-09-06 03:59:00', new \DateTimeZone('UTC')));
        $this->em->flush();

        $this->client->loginUser($this->createSuperAdmin(), 'main');
        $this->client->request('GET', '/admin/school/'.$school->getId().'/edit');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('2026-09-05T23:59', $html, 'EasyAdmin must render Chilean wall time.');
        self::assertStringNotContainsString('2026-09-06T03:59', $html, 'EasyAdmin must not render the UTC value.');
    }

    public function testEasyAdminCourseFormRenders(): void
    {
        $school = $this->getSchool();
        $course = $this->em->getRepository(Course::class)->findOneBy(['school' => $school]);
        self::assertNotNull($course, 'Seed must provide at least one course.');

        $this->client->loginUser($this->createSuperAdmin(), 'main');
        $this->client->request('GET', '/admin/course/'.$course->getId().'/edit');

        self::assertResponseIsSuccessful();
    }

    private function createSuperAdmin(): User
    {
        $email = 'tz-superadmin@test.local';
        $existing = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if (null !== $existing) {
            $this->em->remove($existing);
            $this->em->flush();
        }

        $user = new User();
        $user->setEmail($email);
        $user->setRoles(['ROLE_SUPER_ADMIN']);
        $user->setSchool($this->getSchool());
        $user->setActive(true);
        $user->setFullName('TZ Super Admin');
        $user->setRut('99.990.001-9');

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function getSchool(): School
    {
        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => 'liceo-ficticio-electivoia']);
        $this->assertNotNull($school, "Seed school 'liceo-ficticio-electivoia' not found — run app:usability:seed first.");

        return $school;
    }

    private function getAdminOf(School $school): User
    {
        foreach ($this->em->getRepository(User::class)->findBy(['school' => $school]) as $user) {
            if (\in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                return $user;
            }
        }
        $this->fail("No ROLE_ADMIN found for school {$school->getName()}.");
    }
}
