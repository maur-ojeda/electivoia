<?php

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * T2 HU-R06: StudentController::enroll() delega en EnrollmentService::enroll()
 * y, como consecuencia, currentEnrollment se escribe en el camino del alumno
 * (antes de T2, el controlador nunca llamaba setCurrentEnrollment).
 */
class EnrollmentCounterTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-counter@test.local';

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

    public function testEnrollWritesCurrentEnrollmentCounter(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        // La escuela seed no tiene fechas de período → isEnrollmentOpen() devuelve true por defecto.
        $school->setEnrollmentStart(null);
        $school->setEnrollmentEnd(null);
        $this->em->flush();

        $student = $this->createStudent($school, 'alumno.contador', 'Alumno Contador', 5.5);
        $course = $this->createCourse($school, 'ZZ Counter Curso Vacio', 30);

        $this->assertSame(0, $course->getCurrentEnrollment(), 'precondición: contador en 0');

        $this->client->loginUser($student, 'main');
        $this->client->request('POST', '/student/enroll/'.$course->getId());

        $this->assertResponseRedirects('/student/courses');

        $this->em->clear();
        $refreshed = $this->em->find(Course::class, $course->getId());
        $this->assertNotNull($refreshed);
        $this->assertSame(1, $refreshed->getCurrentEnrollment(), 'T2: currentEnrollment debe ser 1 tras inscripción por alumno');
    }

    public function testUnenrollDecrementsCurrentEnrollmentCounter(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $school->setEnrollmentStart(null);
        $school->setEnrollmentEnd(null);
        $this->em->flush();

        $student = $this->createStudent($school, 'alumno.unenroll-contador', 'Alumno Unenroll', 5.5);
        $course = $this->createCourse($school, 'ZZ Unenroll Counter Curso', 30);

        // Pre-enroll via service so currentEnrollment starts at 1
        $enrollment = new \App\Entity\Enrollment();
        $enrollment->setStudent($student);
        $enrollment->setCourse($course);
        $enrollment->setEnrolledAt(new \DateTime());
        $this->em->persist($enrollment);
        $course->setCurrentEnrollment(1);
        $this->em->flush();

        $this->assertSame(1, $course->getCurrentEnrollment(), 'precondición: contador en 1');

        $this->client->loginUser($student, 'main');
        $this->client->request('POST', '/student/unenroll/'.$course->getId());

        $this->assertResponseRedirects('/student/courses');

        $this->em->clear();
        $refreshed = $this->em->find(Course::class, $course->getId());
        $this->assertNotNull($refreshed);
        $this->assertSame(0, $refreshed->getCurrentEnrollment(), 'T5: currentEnrollment debe ser 0 tras baja por alumno');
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
        }
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.email LIKE :pattern')
            ->setParameter('pattern', '%'.self::EMAIL_SUFFIX)
            ->execute();
    }

    private function createStudent(School $school, string $prefix, string $fullName, float $average): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setGrade('4M');
        $user->setFullName($fullName);
        $user->setAverageGrade($average);
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("99.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();
        $this->entitiesToDelete[] = $user;

        return $user;
    }

    private function createCourse(School $school, string $name, int $capacity): Course
    {
        $category = $this->em->getRepository(CourseCategory::class)->findOneBy(['name' => 'Artes']);
        $this->assertNotNull($category, 'Seed category "Artes" not found — run app:usability:seed first.');

        $course = new Course();
        $course->setName($name);
        $course->setMaxCapacity($capacity);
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
