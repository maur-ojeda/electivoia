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
 * E-03: student attendance by course shows the percentage in red below 75%,
 * attended/total and the session dates without an extra click.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
class StudentAttendanceViewTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-student-attendance-view@test.local';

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

    public function testLowAttendanceShowsRedPercentageAttendedTotalAndDatesWithoutExtraClick(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'e03-low');
        $course = $this->createCourse($school, 'ZZ E03 Low Attendance');
        $this->enrollStudent($student, $course);

        $this->createAttendance($student, $course, 'present', new \DateTime('2026-12-01 12:00:00'));
        $this->createAttendance($student, $course, 'present', new \DateTime('2026-12-02 12:00:00'));
        $this->createAttendance($student, $course, 'absent', new \DateTime('2026-12-03 12:00:00'));

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/attendance');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $body = (string) $this->client->getResponse()->getContent();

        $percentage = $crawler->filter('div.text-right span.text-2xl.font-bold')->first();
        $this->assertSame('67%', $percentage->text());
        $this->assertStringContainsString('text-red-600', (string) $percentage->attr('class'), 'E-03: <75% must be red.');

        $this->assertStringContainsString('2/3 sesiones', $body, 'E-03: attended/total must be visible.');
        $this->assertSame(0, $crawler->filter('details')->count(), 'E-03: session detail must not require an extra click.');
        $this->assertStringContainsString('01/12/2026', $body, 'E-03: session dates must be visible.');
        $this->assertStringContainsString('03/12/2026', $body, 'E-03: session dates must be visible.');
    }

    public function testAttendanceAt75PercentIsGreen(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'e03-75');
        $course = $this->createCourse($school, 'ZZ E03 Boundary');
        $this->enrollStudent($student, $course);

        $this->createAttendance($student, $course, 'present', new \DateTime('2026-12-01 12:00:00'));
        $this->createAttendance($student, $course, 'present', new \DateTime('2026-12-02 12:00:00'));
        $this->createAttendance($student, $course, 'present', new \DateTime('2026-12-03 12:00:00'));
        $this->createAttendance($student, $course, 'absent', new \DateTime('2026-12-04 12:00:00'));

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/attendance');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $body = (string) $this->client->getResponse()->getContent();

        $percentage = $crawler->filter('div.text-right span.text-2xl.font-bold')->first();
        $this->assertSame('75%', $percentage->text());
        $this->assertStringContainsString('text-green-600', (string) $percentage->attr('class'), 'E-03: >=75% is not red.');
        $this->assertStringContainsString('3/4 sesiones', $body);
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

    private function createStudent(School $school, string $prefix): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setGrade('4M');
        $user->setFullName('Test Alumno E03');
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("41.000.{$n}-".($n % 9 + 1));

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
