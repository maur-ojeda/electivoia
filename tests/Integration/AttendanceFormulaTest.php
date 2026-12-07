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
 * U10 HU: La fórmula de asistencia es (presentes + atrasos) / sesiones.
 * Justificadas NO suman; atrasos SÍ suman.
 *
 * Tests spec:
 * - Alumno con solo 1 atraso en 1 sesión → 100%, no 0%.
 * - Alumno 15P + 3A(usentes) + 2J en 20 sesiones → 75%, no 85%.
 *
 * Consistencia requerida: student/attendance y guardian/dashboard.
 */
class AttendanceFormulaTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-attendance-formula@test.local';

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

    /**
     * U10: una alumna con solo 1 atraso en 1 sesión debe mostrar 100%, no 0%.
     * El bug actual cuenta (present + justified) → (0+0)/1 = 0%.
     * La fórmula correcta es (present + late) → (0+1)/1 = 100%.
     */
    public function testLateOnlyStudentHas100PercentAttendance(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'u10-late-only');
        $course = $this->createCourse($school, 'ZZ U10 Late Only');

        $this->enrollStudent($student, $course);
        $this->createAttendance($student, $course, 'late', new \DateTime('2026-12-01'));

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/attendance');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();

        // El template renderiza dentro de <div class="text-right">:
        // <span class="text-2xl font-bold {{ att.text(percentage) }}">{{ percentage }}%</span>
        $percentageSpan = $crawler->filter('div.text-right span.text-2xl.font-bold')->first();
        $this->assertGreaterThan(0, $percentageSpan->count(), 'Debe existir un span de porcentaje dentro de div.text-right.');
        $this->assertSame('100%', $percentageSpan->text(), 'U10: alumna con solo atraso debe tener 100%, no 0%.');
    }

    /**
     * U10: Matías con 15P + 3 ausentes + 2 justificadas en 20 sesiones → 75%.
     * Bug actual: (present + justified) / total = (15+2)/20 = 85%.
     * Correcto:   (present + late) / total = (15+0)/20 = 75%.
     */
    public function testMatiasMixedAttendanceIs75Percent(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'u10-matias');
        $course = $this->createCourse($school, 'ZZ U10 Matias 75pct');

        $this->enrollStudent($student, $course);

        $base = new \DateTime('2026-11-01');
        for ($i = 0; $i < 15; ++$i) {
            $date = clone $base;
            $date->modify("+{$i} days");
            $this->createAttendance($student, $course, 'present', $date);
        }
        for ($i = 0; $i < 3; ++$i) {
            $date = clone $base;
            $date->modify('+'.($i + 15).' days');
            $this->createAttendance($student, $course, 'absent', $date);
        }
        for ($i = 0; $i < 2; ++$i) {
            $date = clone $base;
            $date->modify('+'.($i + 18).' days');
            $this->createAttendance($student, $course, 'justified', $date);
        }

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/attendance');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();

        $percentageSpan = $crawler->filter('div.text-right span.text-2xl.font-bold')->first();
        $this->assertGreaterThan(0, $percentageSpan->count(), 'Debe existir un span de porcentaje dentro de div.text-right.');
        $this->assertSame('75%', $percentageSpan->text(), 'U10: 15P+3A+2J en 20 sesiones → 75%, no 85%.');
    }

    /**
     * U10: consistencia en portal del apoderado — el mismo porcentaje del alumno.
     * Alumno con 1 late en 1 sesión → apoderado ve 100%.
     */
    public function testGuardianSeesCorrectAttendanceFormula(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $pupil = $this->createStudent($school, 'u10-guardian-pupil');
        $guardian = $this->createGuardian($school, 'u10-guardian');
        $guardian->addGuardianStudent($pupil);
        $this->em->flush();

        $course = $this->createCourse($school, 'ZZ U10 Guardian Late');
        $this->enrollStudent($pupil, $course);
        $this->createAttendance($pupil, $course, 'late', new \DateTime('2026-12-01'));

        $this->client->loginUser($guardian, 'main');
        $this->client->request('GET', '/guardian/dashboard');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();

        // guardian/dashboard usa att.badge() que renderiza: <span class="font-bold text-lg ...">{{ percentage }}%</span>
        $percentageSpan = $crawler->filter('span.font-bold.text-lg')->first();
        $this->assertGreaterThan(0, $percentageSpan->count(), 'Debe existir un span de porcentaje en el dashboard del apoderado.');
        $this->assertSame('100%', $percentageSpan->text(), 'U10: apoderado debe ver 100% para alumno con solo atraso.');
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
        $user->setFullName('Test Alumno '.strtoupper($prefix));
        $user->setAverageGrade(5.5);
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("11.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();
        $this->entitiesToDelete[] = $user;

        return $user;
    }

    private function createGuardian(School $school, string $prefix): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_GUARDIAN']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setFullName('Test Apoderado '.strtoupper($prefix));
        $n = abs(crc32($prefix.'g')) % 900 + 100;
        $user->setRut("22.000.{$n}-".($n % 9 + 1));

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
