<?php

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\InterestProfile;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * E-02: the course catalog shows recommendations highlighted inside the same
 * grid with their reason, a primary enroll CTA per card, area + text filters in
 * the same bar, and a clear closed-period banner with the reopening date.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
class StudentCoursesViewTest extends WebTestCase
{
    private const EMAIL_SUFFIX = '-student-courses-view@test.local';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var object[] */
    private array $entitiesToDelete = [];
    private ?\DateTimeImmutable $originalStart = null;
    private ?\DateTimeImmutable $originalEnd = null;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->entitiesToDelete = [];
        $this->purgeTestUsers();

        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => 'liceo-ficticio-electivoia']);
        if (null !== $school) {
            $this->originalStart = $school->getEnrollmentStart();
            $this->originalEnd = $school->getEnrollmentEnd();
        }
    }

    protected function tearDown(): void
    {
        $school = $this->em->getRepository(School::class)->findOneBy(['slug' => 'liceo-ficticio-electivoia']);
        if (null !== $school) {
            $school->setEnrollmentStart($this->originalStart);
            $school->setEnrollmentEnd($this->originalEnd);
            $this->em->flush();
        }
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

    public function testOldProfilePageSendsToTheInterestsDialog(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'e04-student');
        $this->createInterestProfile($student, ['Artes' => 5]);

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/profile');
        $this->assertResponseRedirects('/student/courses?intereses=1');
        $crawler = $this->client->followRedirect();

        $this->assertSame('true', $crawler->filter('[data-controller="onboarding"]')->attr('data-onboarding-editing-value'));
        $this->assertSame(['Artes'], $crawler->filter('dialog input[checked]')->each(
            fn ($input): string => str_replace(['interests[', ']'], '', (string) $input->attr('name'))
        ));
    }

    public function testRecommendationsAppearInTheSameGridWithReasonAndPrimaryEnrollCta(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $student = $this->createStudent($school, 'e02-student');
        $this->createInterestProfile($student, ['Artes' => 5]);

        $recommended = $this->createCourse($school, 'ZZ E02 Recommended Artes', 'Artes');
        $other = $this->createCourse($school, 'ZZ E02 Other Ciencias', 'Ciencias');

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/courses');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $content = $crawler->filter('#contenido');
        $this->assertGreaterThan(0, $content->count());
        $html = (string) $content->html();
        $text = $content->text();

        $this->assertStringNotContainsString('Cursos recomendados para ti', $text, 'E-02: recommendations belong to the same grid.');
        $this->assertStringNotContainsString('Todos los cursos', $text, 'E-02: no separate "all courses" section.');
        $this->assertStringContainsString('ZZ E02 Recommended Artes', $text);
        $this->assertStringContainsString('ZZ E02 Other Ciencias', $text);

        // Recommended course is highlighted and its reason is visible in the same card.
        $recommendedCard = $content->filterXPath('//h3[contains(., "ZZ E02 Recommended Artes")]/ancestor::article[1]');
        $otherCard = $content->filterXPath('//h3[contains(., "ZZ E02 Other Ciencias")]/ancestor::article[1]');
        $this->assertSame(1, $recommendedCard->count());
        $this->assertSame(1, $otherCard->count());

        $recommendedHtml = (string) $recommendedCard->html();
        $otherHtml = (string) $otherCard->html();
        $this->assertStringContainsString('es-para-ti', (string) $recommendedCard->attr('class'), 'E-02: recommended course is highlighted.');
        $this->assertStringContainsString('Coincide con tu interés en Artes (nivel 5)', $recommendedHtml, 'E-02: recommendation reason is visible in the card.');
        $this->assertStringNotContainsString('es-para-ti', (string) $otherCard->attr('class'), 'E-02: regular course keeps the neutral border.');
        $this->assertStringNotContainsString('★', $otherHtml, 'E-02: regular course has no recommendation reason.');

        // Both courses expose the same primary enroll CTA.
        foreach ([$recommendedCard, $otherCard] as $card) {
            $this->assertSame(1, $card->filter('form[action^="/student/enroll/"] button.al-accion')->count(), 'E-02: enroll button is the primary CTA of each card.');
        }

        // Category filters and the search box live in the same bar.
        $bar = $content->filter('.al-filtros');
        $this->assertSame(1, $bar->filter('form[method="GET"] input[name="q"]')->count(), 'E-02: text search in the same bar.');
        $this->assertGreaterThan(1, $bar->filter('a.al-chip[href*="category="]')->count(), 'E-02: category filter in the same bar.');
        $this->assertSame('Todos', trim($bar->filter('a.al-chip')->first()->text()));
    }

    public function testStudentWithoutElectivesOrProfileIsPushedToAct(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $school->setEnrollmentStart(null);
        $school->setEnrollmentEnd(new \DateTimeImmutable('+2 days'));
        $this->em->flush();

        $this->client->loginUser($this->createStudent($school, 'e05-new'), 'main');
        $crawler = $this->client->request('GET', '/student/courses');

        $this->assertStringContainsString('Aún no tienes electivos', $crawler->filter('.al-urgente')->text());
        $this->assertSame(1, $crawler->filter('[data-controller="countdown"]')->count());
        $this->assertSame(7, $crawler->filter('dialog form[action="/student/profile"] input[type="checkbox"]')->count());
    }

    public function testEnrolledStudentWithProfileSeesNoUrgencyNorWelcome(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $school->setEnrollmentStart(null);
        $school->setEnrollmentEnd(new \DateTimeImmutable('+2 days'));
        $this->em->flush();
        $student = $this->createStudent($school, 'e05-done');
        $this->createInterestProfile($student, ['Artes' => 5]);
        $course = $this->createCourse($school, 'ZZ E05 Taken', 'Artes');

        $this->client->loginUser($student, 'main');
        $this->client->request('POST', '/student/enroll/'.$course->getId());
        $crawler = $this->client->followRedirect();

        $this->assertSame(0, $crawler->filter('.al-urgente')->count());
        $this->assertSame(0, $crawler->filter('.al-perfil-aviso')->count());
        $this->assertStringContainsString('ZZ E05 Taken', $crawler->filter('.al-mios')->text());
    }

    public function testClosedEnrollmentPeriodShowsBannerWithReopeningDate(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $school->setEnrollmentStart(new \DateTimeImmutable('2027-01-15 12:00:00', new \DateTimeZone('UTC')));
        $school->setEnrollmentEnd(new \DateTimeImmutable('2027-01-30 12:00:00', new \DateTimeZone('UTC')));
        $this->em->flush();

        $student = $this->createStudent($school, 'e02-closed');

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/courses');

        $this->assertResponseIsSuccessful();
        $content = $this->client->getCrawler()->filter('#contenido');
        $text = $content->text();

        $this->assertStringContainsString('El período de inscripción está cerrado.', $text);
        $this->assertStringContainsString('15/01/2027', $text, 'E-02: closed banner must show the reopening date.');
        $this->assertStringNotContainsString('Inscripciones abiertas hasta el', $text, 'Closed period must not show the open-period banner.');
    }

    public function testOpenEnrollmentPeriodShowsBannerWithChileanEndDate(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $end = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+10 days')->setTime(2, 30);
        $start = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-10 days');
        $school->setEnrollmentStart($start);
        $school->setEnrollmentEnd($end);
        $this->em->flush();

        $student = $this->createStudent($school, 'e02-open');

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/courses');

        $this->assertResponseIsSuccessful();
        $content = $this->client->getCrawler()->filter('#contenido');
        $text = $content->text();

        $expectedLocal = $end->setTimezone(new \DateTimeZone('America/Santiago'));
        $this->assertStringContainsString('Inscripciones abiertas hasta el', $text);
        $this->assertStringContainsString($expectedLocal->format('d/m/Y'), $text, 'Open banner must show the end date in Chilean time.');
        $this->assertStringContainsString($expectedLocal->format('H:i'), $text, 'Open banner must show the end time in Chilean time.');
        $this->assertStringNotContainsString('El período de inscripción está cerrado.', $text, 'Open period must not show the closed banner.');
    }

    public function testNoEnrollmentBannerWithoutEndDate(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');
        $school->setEnrollmentStart(null);
        $school->setEnrollmentEnd(null);
        $this->em->flush();

        $student = $this->createStudent($school, 'e02-no-end');

        $this->client->loginUser($student, 'main');
        $this->client->request('GET', '/student/courses');

        $this->assertResponseIsSuccessful();
        $content = $this->client->getCrawler()->filter('#contenido');
        $text = $content->text();

        $this->assertStringNotContainsString('El período de inscripción está cerrado.', $text);
        $this->assertStringNotContainsString('Inscripciones abiertas hasta el', $text);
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
            $this->em->createQuery('DELETE FROM App\Entity\InterestProfile p WHERE p.student IN (:ids)')
                ->setParameter('ids', $ids)
                ->execute();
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
        $user->setFullName('Test Alumno E02');
        $n = abs(crc32($prefix)) % 900 + 100;
        $user->setRut("43.000.{$n}-".($n % 9 + 1));

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user->setPassword($hasher->hashPassword($user, 'Test1234!'));

        $this->em->persist($user);
        $this->em->flush();
        $this->entitiesToDelete[] = $user;

        return $user;
    }

    /**
     * @param array<string, int> $interests
     */
    private function createInterestProfile(User $student, array $interests): void
    {
        $profile = new InterestProfile();
        $profile->setStudent($student);
        $profile->setInterests($interests);
        $this->em->persist($profile);
        $this->em->flush();
        $this->entitiesToDelete[] = $profile;
    }

    private function createCourse(School $school, string $name, string $categoryName): Course
    {
        $category = $this->em->getRepository(CourseCategory::class)->findOneBy(['name' => $categoryName]);
        $this->assertNotNull($category, "Seed category '{$categoryName}' not found — run app:usability:seed first.");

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
