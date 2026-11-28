<?php

namespace App\Tests\Integration;

use App\Command\AlertLowEnrollmentCommand;
use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\Enrollment;
use App\Entity\School;
use App\Entity\User;
use App\Service\LowEnrollmentAlertService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Issue #17: the low-enrollment command must keep listing under-threshold
 * courses (its previous behaviour) and gain the urgency half of the rule:
 * a course closing enrollment within the window is flagged, and --urgent-only
 * narrows the listing to exactly those.
 */
class AlertLowEnrollmentCommandTest extends KernelTestCase
{
    private const NAME_PREFIX = 'ZZ Alert ';

    private EntityManagerInterface $em;
    /** @var object[] */
    private array $entitiesToDelete = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->entitiesToDelete) as $entity) {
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

    public function testKeepsListingUnderThresholdCoursesAndSkipsFullOnes(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');

        $empty = $this->createCourse($school, self::NAME_PREFIX.'Vacio', null, 30);
        $full = $this->createCourse($school, self::NAME_PREFIX.'Lleno', null, 2);
        $this->enroll($this->createStudent($school, 'alumno.alert1'), $full);
        $this->enroll($this->createStudent($school, 'alumno.alert2'), $full);

        $display = $this->runCommand();

        $this->assertStringContainsString($empty->getName(), $display, 'A 0% course must still be listed.');
        $this->assertStringNotContainsString($full->getName(), $display, 'A 100% course must still be excluded.');
    }

    public function testUrgentOnlyShowsOnlyCoursesClosingInsideTheWindow(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');

        $closingSoon = $this->createCourse($school, self::NAME_PREFIX.'Cierra pronto', new \DateTimeImmutable('+2 days'));
        $farAway = $this->createCourse($school, self::NAME_PREFIX.'Cierra lejos', new \DateTimeImmutable('+30 days'));

        $display = $this->runCommand(['--urgent-only' => true]);

        $this->assertStringContainsString(
            $closingSoon->getName(),
            $display,
            'A low course closing in 2 days must be reported by --urgent-only.'
        );
        $this->assertStringNotContainsString(
            $farAway->getName(),
            $display,
            'A low course closing in 30 days is not urgent and must be filtered out.'
        );
    }

    public function testWithoutUrgentOnlyBothCoursesAreListed(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');

        $closingSoon = $this->createCourse($school, self::NAME_PREFIX.'Ambos pronto', new \DateTimeImmutable('+2 days'));
        $farAway = $this->createCourse($school, self::NAME_PREFIX.'Ambos lejos', new \DateTimeImmutable('+30 days'));

        $display = $this->runCommand();

        $this->assertStringContainsString($closingSoon->getName(), $display);
        $this->assertStringContainsString($farAway->getName(), $display);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(array $input = []): string
    {
        $command = new AlertLowEnrollmentCommand(
            $this->em,
            static::getContainer()->get(LowEnrollmentAlertService::class),
        );

        $tester = new CommandTester($command);
        $tester->execute($input);

        $this->assertSame(0, $tester->getStatusCode(), 'The alert command must exit successfully.');

        return $tester->getDisplay();
    }

    private function createCourse(
        School $school,
        string $name,
        ?\DateTimeImmutable $deadline,
        int $capacity = 30,
    ): Course {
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
        $course->setEnrollmentDeadline($deadline);

        $this->em->persist($course);
        $this->em->flush();
        $this->entitiesToDelete[] = $course;

        return $course;
    }

    private function enroll(User $student, Course $course): void
    {
        $enrollment = new Enrollment();
        $enrollment->setStudent($student);
        $enrollment->setCourse($course);
        $enrollment->setEnrolledAt(new \DateTime());

        $this->em->persist($enrollment);
        $this->em->flush();
        $this->entitiesToDelete[] = $enrollment;
    }

    private function createStudent(School $school, string $prefix): User
    {
        $email = $prefix.'-alert@test.local';

        $user = new User();
        $user->setEmail($email);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setFullName(self::NAME_PREFIX.substr(md5($email), 0, 8));
        $n = abs(crc32($email)) % 900 + 100;
        $user->setRut("97.701.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));
        $user->setGrade('4M');

        $this->em->persist($user);
        $this->em->flush();
        $this->entitiesToDelete[] = $user;

        return $user;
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
