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
 * HU-U04: nobody may learn another student's name or average through the
 * enrollment flow.
 *
 * The displacement path used to flash "¡Inscripción exitosa! Reemplazaste a
 * {nombre completo}", which tells a student exactly whose seat they took. The
 * school is a closed group of minors, so that is the one piece of information
 * the flow must never reveal. The message the HU asks for names the course and
 * the reason (average priority), not the person.
 *
 * The highest-value assertion is the negative one: the displaced student's name
 * and email must not appear anywhere in the response body.
 */
class DisplacementPrivacyTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-privacy@test.local';
    private const DISPLACED_NAME = 'Valentina Ocultapellido';
    private const DISPLACER_NAME = 'Matías Postulante';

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

    public function testTakingASeatDoesNotNameTheDisplacedStudent(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');

        $displaced = $this->createStudent($school, 'alumna.desplazada', self::DISPLACED_NAME, 4.0);
        $displacer = $this->createStudent($school, 'alumno.desplazante', self::DISPLACER_NAME, 6.5);
        $course = $this->createCourse($school, 'ZZ Privacy Curso Lleno', 1);
        $this->enrollExisting($displaced, $course);

        $this->client->loginUser($displacer, 'main');
        $this->client->request('POST', '/student/enroll/'.$course->getId());

        $this->assertResponseRedirects('/student/courses');

        $body = (string) $this->client->getResponse()->getContent();
        $session = $this->client->getRequest()->getSession();
        $flash = implode(' | ', $session->getFlashBag()->get('success'));

        $this->assertStringContainsString('Entraste a '.$course->getName(), $flash, 'The message must name the course the student entered.');
        $this->assertStringContainsString('promedio te dio prioridad', $flash, 'The message must explain why the seat was granted.');
        $this->assertStringNotContainsString(self::DISPLACED_NAME, $flash, 'HU-U04: the displaced student must never be named.');
        $this->assertStringNotContainsString(self::DISPLACED_NAME, $body, 'HU-U04: the displaced student must not appear in the response.');
        $this->assertStringNotContainsString($displaced->getEmail(), $flash, 'HU-U04: nor their email.');
        $this->assertStringNotContainsString($displaced->getEmail(), $body, 'HU-U04: nor their email in the response.');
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
        $user->setRut("98.900.{$n}-".($n % 9 + 1));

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

    private function enrollExisting(User $student, Course $course): void
    {
        $enrollment = new Enrollment();
        $enrollment->setStudent($student);
        $enrollment->setCourse($course);
        $enrollment->setEnrolledAt(new \DateTime());
        $course->setCurrentEnrollment($course->getCurrentEnrollment() + 1);

        $this->em->persist($enrollment);
        $this->em->flush();
        $this->entitiesToDelete[] = $enrollment;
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
