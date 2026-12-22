<?php

namespace App\Tests\Integration;

use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * X3: pages must not render subtitles that repeat the heading or the navbar
 * context (teacher full name, generic super-admin description, attendance
 * summary under "Mi Asistencia").
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
class RedundantSubtitlesTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-redundant-subtitles@test.local';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeTestUsers();
    }

    protected function tearDown(): void
    {
        $this->purgeTestUsers();
        parent::tearDown();
    }

    public function testTeacherPagesDoNotRepeatTheTeacherNameUnderTheHeading(): void
    {
        $teacher = $this->createUser('x3-teacher', ['ROLE_TEACHER'], 'Test Docente X3', $this->getSchool());
        $this->client->loginUser($teacher, 'main');

        foreach (['/teacher/courses', '/teacher/courses/new'] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseIsSuccessful($path);
            $content = $this->client->getCrawler()->filter('div[class*="lg:ml-64"]');
            $this->assertGreaterThan(0, $content->count());
            $this->assertStringNotContainsString('Test Docente X3', $content->text(), "{$path} must not repeat the teacher name under the heading.");
        }
    }

    public function testSuperAdminDashboardHasNoDescriptiveSubtitle(): void
    {
        $superAdmin = $this->createUser('x3-superadmin', ['ROLE_SUPER_ADMIN'], 'Test Super Admin X3', null);
        $this->client->loginUser($superAdmin, 'main');

        $this->client->request('GET', '/super-admin');
        $this->assertResponseIsSuccessful();
        $content = $this->client->getCrawler()->filter('div[class*="lg:ml-64"]');

        $this->assertStringNotContainsString('Gestión global de colegios en la plataforma', $content->text());
    }

    public function testStudentAttendanceHasNoSummarySubtitle(): void
    {
        $student = $this->createUser('x3-student', ['ROLE_STUDENT'], 'Test Alumno X3', $this->getSchool());
        $student->setGrade('4M');
        $this->em->flush();
        $this->client->loginUser($student, 'main');

        $this->client->request('GET', '/student/attendance');
        $this->assertResponseIsSuccessful();
        $content = $this->client->getCrawler()->filter('div[class*="lg:ml-64"]');

        $this->assertStringNotContainsString('Resumen de asistencia por curso inscrito.', $content->text());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function purgeTestUsers(): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.email LIKE :pattern')
            ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
            ->execute();
    }

    private function createUser(string $prefix, array $roles, string $fullName, ?School $school): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles($roles);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setFullName($fullName);
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("44.000.{$n}-".($n % 9 + 1));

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
}
