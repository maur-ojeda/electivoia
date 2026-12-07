<?php

namespace App\Tests\Integration;

use App\Controller\Admin\EnrollmentCrudController;
use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\Enrollment;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * T9 HU-R06: Admin/EnrollmentCrudController::deleteEntity() delega en
 * EnrollmentService::withdraw() con bypass admin explícito.
 *
 * Invariantes verificados:
 * - El contador usa count()-based, no $current-1 (corrección del desvío).
 * - El admin puede dar de baja con el período del colegio cerrado (S8 bypass).
 */
class EnrollmentAdminDeleteTest extends KernelTestCase
{
    private const EMAIL_SUFFIX = '-admin-delete@test.local';

    private EntityManagerInterface $em;
    /** @var object[] */
    private array $entitiesToDelete = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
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

    public function testAdminDeleteDecrementsCounterViaCountNotSimpleDecrement(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'student-t9-a');
        $course = $this->createCourse($school, 'ZZ T9 Admin Delete A', 30);

        $enrollment = $this->createEnrollment($student, $course);

        // Desvío: el contador dice 5 pero solo hay 1 inscripción real.
        $course->setCurrentEnrollment(5);
        $this->em->flush();
        $this->em->clear();

        $freshCourse = $this->em->find(Course::class, $course->getId());
        $freshEnrollment = $this->em->find(Enrollment::class, $enrollment->getId());
        $this->assertSame(5, $freshCourse->getCurrentEnrollment(), 'precondición: contador desviado en 5');

        $controller = self::getContainer()->get(EnrollmentCrudController::class);
        $controller->deleteEntity($this->em, $freshEnrollment);

        $this->em->clear();
        $afterDelete = $this->em->find(Course::class, $course->getId());
        $this->assertSame(0, $afterDelete->getCurrentEnrollment(), 'T9: debe usar count()-based (0), no $current-1 (4)');
        $this->assertNull(
            $this->em->find(Enrollment::class, $enrollment->getId()),
            'T9: la inscripción debe haber sido eliminada',
        );
    }

    public function testAdminDeleteBypassesPeriodCheckAndDecrementsCounter(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $schoolId = $school->getId();

        // Período cerrado: inscripción estudiantil bloqueada.
        $school->setEnrollmentStart(new \DateTimeImmutable('-60 days'));
        $school->setEnrollmentEnd(new \DateTimeImmutable('-30 days'));
        $this->em->flush();

        $student = $this->createStudent($school, 'student-t9-b');
        $course = $this->createCourse($school, 'ZZ T9 Admin Delete B', 30);
        $enrollment = $this->createEnrollment($student, $course);

        $course->setCurrentEnrollment(1);
        $this->em->flush();
        $this->em->clear();

        // Período sigue cerrado en DB. deleteEntity() debe funcionar igualmente (bypassPeriodCheck).
        $freshCourse = $this->em->find(Course::class, $course->getId());
        $freshEnrollment = $this->em->find(Enrollment::class, $enrollment->getId());

        $controller = self::getContainer()->get(EnrollmentCrudController::class);
        $controller->deleteEntity($this->em, $freshEnrollment);

        $this->em->clear();
        $afterDelete = $this->em->find(Course::class, $course->getId());
        $this->assertSame(0, $afterDelete->getCurrentEnrollment(), 'T9/S8: admin debe poder dar de baja con período cerrado');
        $this->assertNull(
            $this->em->find(Enrollment::class, $enrollment->getId()),
            'T9: la inscripción debe haber sido eliminada',
        );

        // Restaurar el período del seed school para no contaminar otros tests.
        // Re-fetch porque el em fue cleared y $school quedó detached.
        $managedSchool = $this->em->find(School::class, $schoolId);
        $managedSchool->setEnrollmentStart(null);
        $managedSchool->setEnrollmentEnd(null);
        $this->em->flush();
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

    private function createStudent(School $school, string $prefix): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setGrade('4M');
        $user->setFullName('Test Alumno');
        $user->setAverageGrade(5.5);
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("77.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get('security.user_password_hasher');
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

    private function createEnrollment(User $student, Course $course): Enrollment
    {
        $enrollment = new Enrollment();
        $enrollment->setStudent($student);
        $enrollment->setCourse($course);
        $enrollment->setEnrolledAt(new \DateTime());
        $this->em->persist($enrollment);
        $this->em->flush();

        return $enrollment;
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
