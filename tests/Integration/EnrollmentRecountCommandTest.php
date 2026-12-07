<?php

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\Enrollment;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * T7 HU-R06: app:enrollments:recount corrige currentEnrollment de todos los cursos activos.
 */
class EnrollmentRecountCommandTest extends KernelTestCase
{
    private const EMAIL_SUFFIX = '-recount@test.local';

    private EntityManagerInterface $em;
    /** @var object[] */
    private array $entitiesToDelete = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::bootKernel();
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

    public function testRecountFixesStaleCounter(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $course = $this->createCourse($school, 'ZZ Recount Test Curso', 30);

        // Manually insert 2 enrollments without touching currentEnrollment
        $student1 = $this->createStudent($school, 'recount-s1', 'Recount S1', 6.0);
        $student2 = $this->createStudent($school, 'recount-s2', 'Recount S2', 5.5);
        $this->enrollDirect($course, $student1);
        $this->enrollDirect($course, $student2);

        // Counter is intentionally stale — still 0
        $this->assertSame(0, $course->getCurrentEnrollment(), 'precondición: contador desincronizado en 0');

        // Run the command
        $application = new Application(static::$kernel);
        $command = $application->find('app:enrollments:recount');
        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());

        $this->em->clear();
        $refreshed = $this->em->find(Course::class, $course->getId());
        $this->assertNotNull($refreshed);
        $this->assertSame(2, $refreshed->getCurrentEnrollment(), 'T7: recount debe corregir currentEnrollment a 2');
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
        $user->setRut("97.000.{$n}-".($n % 9 + 1));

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

    private function enrollDirect(Course $course, User $student): void
    {
        $enrollment = new Enrollment();
        $enrollment->setStudent($student);
        $enrollment->setCourse($course);
        $enrollment->setEnrolledAt(new \DateTime());
        $this->em->persist($enrollment);
        $this->em->flush();
    }

    private function getSchool(string $slug): School
    {
        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => $slug]);
        $this->assertNotNull($school, "Seed school '{$slug}' not found.");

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
