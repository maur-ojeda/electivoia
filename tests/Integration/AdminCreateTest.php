<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A school administrator can create users and courses from the panel, and what
 * they create stays inside their school.
 *
 * Uses the usability-seed school; run app:usability:seed before this suite.
 */
final class AdminCreateTest extends WebTestCase
{
    private const RUT = '77123458-1';
    private const COURSE = 'Curso Alta Panel';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->cleanUp();
        $this->admin = $this->userByRut('30100001-4');
        $this->client->loginUser($this->admin, 'main');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testAdminCreatesATeacherInTheirSchool(): void
    {
        $this->submitNewUser(self::RUT);

        $this->em->clear();
        $created = $this->userByRut(self::RUT);
        self::assertSame($this->admin->getSchool()?->getId(), $created->getSchool()?->getId());
        self::assertContains('ROLE_TEACHER', $created->getRoles());
        self::assertTrue($created->isMustChangePassword());
    }

    public function testDuplicateRutIsAFormError(): void
    {
        $this->submitNewUser('30300001-1');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Ya existe un usuario con este RUT.');
    }

    public function testAdminCreatesACourseWithTeachersOfTheirSchoolOnly(): void
    {
        $crawler = $this->client->request('GET', '/admin/course/new');
        self::assertResponseIsSuccessful();

        $options = $crawler->filter('select[name="Course[teacher]"] option')->extract(['value']);
        $options = array_values(array_filter($options));
        self::assertNotEmpty($options);
        foreach ($options as $id) {
            $teacher = $this->em->find(User::class, (int) $id);
            self::assertContains('ROLE_TEACHER', $teacher?->getRoles() ?? []);
            self::assertSame($this->admin->getSchool()?->getId(), $teacher?->getSchool()?->getId());
        }

        $form = $crawler->filter('form[name="Course"]')->form();
        $form['Course[name]'] = self::COURSE;
        $form['Course[maxCapacity]'] = '10';
        $form['Course[teacher]'] = $options[0];
        $this->client->submit($form);

        self::assertResponseRedirects();
        $this->em->clear();
        $course = $this->em->getRepository(Course::class)->findOneBy(['name' => self::COURSE]);
        self::assertSame($this->admin->getSchool()?->getId(), $course?->getSchool()?->getId());
    }

    #[DataProvider('closedPaths')]
    public function testPathStaysClosed(string $path, int $status): void
    {
        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame($status);
    }

    /** @return iterable<string, array{string, int}> */
    public static function closedPaths(): iterable
    {
        yield 'enrollments skip the rules' => ['/admin/enrollment/new', 403];
        yield 'profiles belong to students' => ['/admin/interest-profile/new', 403];
        yield 'categories are global' => ['/admin/course-category/new', 403];
        yield 'schools are for super admins' => ['/admin/school', 403];
        yield 'unused user scaffold' => ['/admin/user2', 404];
        yield 'unused course scaffold' => ['/admin/course2', 404];
    }

    private function submitNewUser(string $rut): void
    {
        $crawler = $this->client->request('GET', '/admin/user/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="User"]')->form();
        $form['User[fullName]'] = 'Docente Alta Panel';
        $form['User[rut]'] = $rut;
        $form['User[roles]'] = ['ROLE_TEACHER'];
        $this->client->submit($form);
    }

    private function userByRut(string $rut): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['rut' => $rut]);
        self::assertNotNull($user, "User {$rut} not found — run app:usability:seed first.");

        return $user;
    }

    private function cleanUp(): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\User u WHERE u.rut = :rut')
            ->setParameter('rut', self::RUT)->execute();
        $this->em->createQuery('DELETE FROM App\Entity\Course c WHERE c.name = :name')
            ->setParameter('name', self::COURSE)->execute();
    }
}
