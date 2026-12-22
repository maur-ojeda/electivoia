<?php

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\Enrollment;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * X4: no inline onclick handlers in templates; destructive actions use the
 * Stimulus confirm controller and the enrollment-period reset uses a small
 * Stimulus controller.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
class ConfirmActionTemplatesTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-confirm-action@test.local';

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

    public function testUnenrollActionsUseStimulusConfirmWithoutInlineOnclick(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'x4-student');
        $course = $this->createCourse($school, 'ZZ X4 Course');
        $this->enroll($student, $course);

        $this->client->loginUser($student, 'main');

        foreach (['/student/courses', '/student/enrollments'] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseIsSuccessful();
            $body = (string) $this->client->getResponse()->getContent();

            $this->assertStringNotContainsString('onclick=', $body, "{$path} must not contain inline onclick handlers.");
            $crawler = $this->client->getCrawler();
            $this->assertGreaterThan(
                0,
                $crawler->filter('form[data-controller="confirm"]')->count(),
                "{$path} must use the Stimulus confirm controller for the unenroll form."
            );
        }
    }

    public function testEnrollmentPeriodResetUsesStimulusControllerWithoutInlineOnclick(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $admin = $this->createAdmin($school, 'x4-admin');

        $this->client->loginUser($admin, 'main');
        $this->client->request('GET', '/admin/enrollment-period');

        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('onclick=', $body);

        $crawler = $this->client->getCrawler();
        $button = $crawler->filter('button[data-controller="reset-fields"][data-action="click->reset-fields#clear"]');
        $this->assertSame(1, $button->count(), 'Reset dates button must use the Stimulus reset-fields controller.');
        $this->assertSame('enrollmentStart enrollmentEnd', $button->attr('data-reset-fields-fields-value'));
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
        $user->setFullName('Test Alumno X4');
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("31.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();
        $this->entitiesToDelete[] = $user;

        return $user;
    }

    private function createAdmin(School $school, string $prefix): User
    {
        $user = new User();
        $user->setEmail($prefix.self::EMAIL_SUFFIX);
        $user->setRoles(['ROLE_ADMIN']);
        $user->setSchool($school);
        $user->setActive(true);
        $user->setFullName('Test Admin X4');
        $n = abs(crc32($prefix.'a')) % 900 + 100;
        $user->setRut("32.000.{$n}-".($n % 9 + 1));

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

    private function enroll(User $student, Course $course): void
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
