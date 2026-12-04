<?php

namespace App\Tests\Integration;

use App\Entity\Course;
use App\Entity\CourseCategory;
use App\Entity\School;
use App\Entity\User;
use App\Repository\CourseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The grade filter of CourseRepository::findAvailableForStudent() is the query a
 * student's catalog would use, and nothing exercised it against a real database:
 * EnrollmentServiceTest mocks the repository, so the DQL never ran.
 *
 * The query used JSON_CONTAINS, while the only DQL function registered in
 * config/packages/doctrine.yaml is json_array_contains. Doctrine failed with
 * "[Syntax Error] Error: Expected known function, got 'JSON_CONTAINS'" — the same
 * failure mode as the COALESCE bug fixed in HU-R02, in a different repository.
 *
 * Nobody noticed because EnrollmentService::getAvailableCourses() always passes
 * grade: null, so the broken branch was unreachable. These tests keep it honest.
 */
class CourseGradeFilterTest extends KernelTestCase
{
    private const NAME_PREFIX = 'ZZ GradeFilter ';

    private EntityManagerInterface $em;
    private CourseRepository $repository;
    /** @var object[] */
    private array $entitiesToDelete = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $repository = $this->em->getRepository(Course::class);
        $this->assertInstanceOf(CourseRepository::class, $repository);
        $this->repository = $repository;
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

    public function testTheGradeFilterSelectsOnlyCoursesTargetingThatGrade(): void
    {
        $school = $this->getSchool('liceo-ficticio-electivoia');

        $forFour = $this->createCourse($school, self::NAME_PREFIX.'Para 4M', ['4M']);
        $forOne = $this->createCourse($school, self::NAME_PREFIX.'Para 1M', ['1M']);
        $forBoth = $this->createCourse($school, self::NAME_PREFIX.'Para 4M y 1M', ['1M', '4M']);

        $ids = array_map(
            static fn (Course $course): ?int => $course->getId(),
            $this->repository->findAvailableForStudent('4M'),
        );

        $this->assertContains($forFour->getId(), $ids, 'A course targeting 4M must be returned for 4M.');
        $this->assertContains($forBoth->getId(), $ids, 'A course targeting several grades must be returned for one of them.');
        $this->assertNotContains($forOne->getId(), $ids, 'A course targeting only 1M must not be returned for 4M.');
    }

    public function testTheQueryStillRunsWithoutAGrade(): void
    {
        $courses = $this->repository->findAvailableForStudent();

        $this->assertIsArray($courses, 'The unfiltered catalog query must keep working.');
    }

    /**
     * @param string[] $targetGrades
     */
    private function createCourse(School $school, string $name, array $targetGrades): Course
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
        $course->setTargetGrades($targetGrades);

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
