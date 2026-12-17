<?php

namespace App\Tests\Integration;

use App\Entity\Attendance;
use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\Enrollment;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * E-01: the student dashboard shows exactly two stats (enrolled courses and
 * attendance %), a colored border per course, the average grade as a small KPI
 * (no redundant grade subtitle, no quick links) and a single CTA when empty.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
class StudentDashboardViewTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-student-dashboard-view@test.local';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var object[] */
    private array $entitiesToDelete = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->entitiesToDelete = [];
        $this->purgeTestUsers();
    }

    protected function tearDown(): void
    {
        $this->purgeTestUsers();
        foreach (array_reverse($this->entitiesToDelete) as $entity) {
            if (null === $entity->getId()) {
                continue;
            }
            if ($entity instanceof Course) {
                $this->em->createQuery('DELETE FROM App\Entity\Enrollment e WHERE e.course = :course')
                    ->setParameter('course', $entity->getId())
                    ->execute();
                $this->em->createQuery('DELETE FROM App\Entity\Attendance a WHERE a.course = :course')
                    ->setParameter('course', $entity->getId())
                    ->execute();
            }
            $refreshed = $this->em->find($entity::class, $entity->getId());
            if (null !== $refreshed) {
                $this->em->remove($refreshed);
            }
        }
        if ([] !== $this->entitiesToDelete) {
            $this->em->flush();
        }
        $this->entitiesToDelete = [];
        parent::tearDown();
    }

    public function testDashboardShowsTwoStatsColoredBordersAndAverageKpi(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'e01-with-courses', '4M', 5.8);

        $greenCourse = $this->createCourse($school, 'ZZ E01 Green Course');
        $this->enrollStudent($student, $greenCourse);
        $this->createAttendance($student, $greenCourse, 'present', new \DateTime('2026-12-01 12:00:00'));
        $this->createAttendance($student, $greenCourse, 'present', new \DateTime('2026-12-02 12:00:00'));

        $redCourse = $this->createCourse($school, 'ZZ E01 Red Course');
        $this->enrollStudent($student, $redCourse);
        $this->createAttendance($student, $redCourse, 'present', new \DateTime('2026-12-01 12:00:00'));
        $this->createAttendance($student, $redCourse, 'absent', new \DateTime('2026-12-02 12:00:00'));

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/dashboard');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $content = $crawler->filter('div[class*="lg:ml-64"]');
        $this->assertGreaterThan(0, $content->count());
        $contentBody = $content->text();

        $this->assertStringContainsString('Cursos inscritos', $contentBody);
        $this->assertStringContainsString('Asistencia', $contentBody);
        $this->assertStringNotContainsString('Áreas de interés', $contentBody, 'E-01: only 2 stats are allowed.');
        $this->assertStringNotContainsString('4M', $contentBody, 'X3: grade subtitle must not repeat the user context.');
        $this->assertStringContainsString('Promedio', $contentBody, 'X3: average grade stays as a small KPI.');
        $this->assertStringNotContainsString('Mis intereses', $contentBody, 'E-01: redundant quick links must be removed.');
        $this->assertStringNotContainsString('Estado de mis cursos', $contentBody, 'Heading unified to "Mis cursos".');
        $this->assertStringContainsString('Mis cursos', $contentBody);

        $this->assertStringContainsString('border-green-500', (string) $content->html(), 'E-01: course border reflects attendance.');
        $this->assertStringContainsString('border-red-500', (string) $content->html(), 'E-01: course border reflects attendance.');
    }

    public function testEmptyDashboardShowsSingleExploreCta(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'e01-empty', '4M', null);

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/dashboard');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $content = $crawler->filter('div[class*="lg:ml-64"]');
        $this->assertGreaterThan(0, $content->count());

        $exploreLinks = $content->filter('a[href="/student/courses"]');
        $this->assertSame(1, $exploreLinks->count(), 'E-01: a single "Explorar cursos" CTA when there are no courses.');
        $this->assertStringContainsString('Explorar cursos', $exploreLinks->text());
        $this->assertStringNotContainsString('Mis intereses', $content->text());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function purgeTestUsers(): void
    {
        $ids = array_column(
            $this->em->createQuery('SELECT u.id FROM App\Entity\User u WHERE u.email LIKE :pattern')
                ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
                ->getScalarResult(),
            'id'
        );
        if ([] !== $ids) {
            $this->em->createQuery('DELETE FROM App\Entity\Enrollment e WHERE e.student IN (:ids)')
                ->setParameter('ids', $ids)
                ->execute();
            $this->em->createQuery('DELETE FROM App\Entity\Attendance a WHERE a.student IN (:ids)')
                ->setParameter('ids', $ids)
                ->execute();
        }
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.email LIKE :pattern')
            ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
            ->execute();
    }

    private function createStudent(School $school, string $prefix, string $grade, ?float $averageGrade): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setGrade($grade);
        $user->setAverageGrade($averageGrade);
        $user->setFullName('Test Alumna E01');
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("42.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();
        $this->entitiesToDelete[] = $user;

        return $user;
    }

    private function createCourse(School $school, string $name): Course
    {
        $category = $this->em->getRepository(CourseCategory::class)->findOneBy(['name' => 'Artes']);
        $this->assertNotNull($category, 'Seed category "Artes" not found — run app:usability:seed first.');

        $course = new Course();
        $course->setName($name);
        $course->setMaxCapacity(30);
        $course->setCurrentEnrollment(0);
        $course->setIsActive(true);
        $course->setSchool($school);
        $course->setTeacher($this->getTeacherOf($school));
        $course->setCategory($category);
        $course->setTargetGrades(['4M']);

        $this->em->persist($course);
        $this->em->flush();
        $this->entitiesToDelete[] = $course;

        return $course;
    }

    private function enrollStudent(User $student, Course $course): void
    {
        $enrollment = new Enrollment();
        $enrollment->setStudent($student);
        $enrollment->setCourse($course);
        $enrollment->setEnrolledAt(new \DateTime());

        $this->em->persist($enrollment);
        $this->em->flush();
    }

    private function createAttendance(User $student, Course $course, string $status, \DateTime $date): void
    {
        $attendance = new Attendance();
        $attendance->setStudent($student);
        $attendance->setCourse($course);
        $attendance->setStatus($status);
        $attendance->setDate($date);

        $this->em->persist($attendance);
        $this->em->flush();
    }

    private function getSchool(string $slug): School
    {
        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => $slug]);
        $this->assertNotNull($school, "Seed school '{$slug}' not found — run app:usability:seed first.");

        return $school;
    }

    private function getTeacherOf(School $school): User
    {
        foreach ($this->em->getRepository(User::class)->findBy(['school' => $school]) as $user) {
            if (in_array('ROLE_TEACHER', $user->getRoles(), true)) {
                return $user;
            }
        }
        $this->fail("No ROLE_TEACHER found for school {$school->getName()}.");
    }
}
