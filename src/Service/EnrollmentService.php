<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\Enrollment;
use App\Entity\User;
use App\Enum\EnrollmentReason;
use App\Repository\CourseRepository;
use App\Repository\EnrollmentRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

class EnrollmentService
{
    private $entityManager;
    private $courseRepository;
    private $enrollmentRepository;
    private $userRepository;

    public function __construct(
        EntityManagerInterface $entityManager,
        CourseRepository $courseRepository,
        EnrollmentRepository $enrollmentRepository,
        UserRepository $userRepository,
        private NotificationService $notificationService,
    ) {
        $this->entityManager = $entityManager;
        $this->courseRepository = $courseRepository;
        $this->enrollmentRepository = $enrollmentRepository;
        $this->userRepository = $userRepository;
    }

    /**
     * Returns available courses with real-time capacity and enrollment status per student.
     *
     * @param string|null $category Filter by category name
     * @param string|null $search   Search term for name or description
     *
     * @return array{courses: array<int, array{id: int, name: string, category: string|null, teacher: string, schedule: string|null, capacity: string, spots_available: int, enrolled: bool}>, total: int}
     */
    public function getAvailableCourses(?string $category = null, ?string $search = null): array
    {
        $courses = $this->courseRepository->findAvailableForStudent(
            grade: null,
            category: $category,
            search: $search,
        );

        $result = [];
        foreach ($courses as $course) {
            $spotsAvailable = $course->getMaxCapacity() - $course->getCurrentEnrollment();
            $teacher = $course->getTeacher();
            $cat = $course->getCategory();

            $result[] = [
                'id' => $course->getId(),
                'name' => $course->getName(),
                'category' => $cat?->getName(),
                'teacher' => $teacher ? $teacher->getFullName() : '',
                'schedule' => $course->getSchedule(),
                'capacity' => $course->getCurrentEnrollment().'/'.$course->getMaxCapacity(),
                'spots_available' => $spotsAvailable,
            ];
        }

        return [
            'courses' => $result,
            'total' => count($result),
        ];
    }

    /**
     * Returns full details for one course + enrollment status for a specific student.
     *
     * @return array{id: int, name: string, description: string|null, category: string|null, teacher: string, schedule: string|null, capacity: string, spots_available: int, enrolled: bool, can_enroll: bool, enrollment_message: string}
     */
    public function getCourseDetails(int $courseId, User $student): array
    {
        $course = $this->courseRepository->find($courseId);

        if (null === $course) {
            return [
                'id' => 0,
                'name' => '',
                'description' => null,
                'category' => null,
                'teacher' => '',
                'schedule' => null,
                'capacity' => '0/0',
                'spots_available' => 0,
                'enrolled' => false,
                'can_enroll' => false,
                'enrollment_message' => 'Curso no encontrado.',
            ];
        }

        $enrolled = $this->isEnrolled($student, $course);
        $spotsAvailable = $course->getMaxCapacity() - $course->getCurrentEnrollment();
        $teacher = $course->getTeacher();
        $cat = $course->getCategory();

        $canEnroll = false;
        $enrollmentMessage = '';

        if (!$course->isActive()) {
            $enrollmentMessage = 'El curso no está disponible.';
        } elseif ($enrolled) {
            $enrollmentMessage = 'Ya estás inscrito en este curso.';
        } elseif ($spotsAvailable <= 0) {
            $enrollmentMessage = 'No hay cupos disponibles.';
        } else {
            $canEnroll = true;
        }

        return [
            'id' => $course->getId(),
            'name' => $course->getName(),
            'description' => $course->getDescription(),
            'category' => $cat?->getName(),
            'teacher' => $teacher ? $teacher->getFullName() : '',
            'schedule' => $course->getSchedule(),
            'capacity' => $course->getCurrentEnrollment().'/'.$course->getMaxCapacity(),
            'spots_available' => $spotsAvailable,
            'enrolled' => $enrolled,
            'can_enroll' => $canEnroll,
            'enrollment_message' => $enrollmentMessage,
        ];
    }

    /**
     * Checks if a student is enrolled in a specific course.
     */
    public function isEnrolled(User $student, Course $course): bool
    {
        $enrollment = $this->enrollmentRepository->findOneBy([
            'student' => $student,
            'course' => $course,
        ]);

        return null !== $enrollment;
    }

    public function enroll(User $student, Course $course): EnrollmentResult
    {
        if (!$course->isActive()) {
            return new EnrollmentResult(false, EnrollmentReason::NOT_FOUND, 'El curso no está disponible.', $course->getName());
        }

        $school = $student->getSchool();
        if (null !== $school && !$school->isEnrollmentOpen()) {
            return new EnrollmentResult(false, EnrollmentReason::PERIOD_CLOSED, 'El período de inscripción del colegio está cerrado.', $course->getName());
        }

        $now = new \DateTimeImmutable();
        if ($course->getEnrollmentDeadline() && $now > $course->getEnrollmentDeadline()) {
            return new EnrollmentResult(false, EnrollmentReason::DEADLINE_PASSED, 'La inscripción para este curso ya está cerrada.', $course->getName());
        }

        $existing = $this->enrollmentRepository->findOneBy(['student' => $student, 'course' => $course]);
        if ($existing) {
            return new EnrollmentResult(false, EnrollmentReason::ALREADY_ENROLLED, 'Ya estás inscrito en este curso.', $course->getName());
        }

        $this->entityManager->beginTransaction();
        try {
            $this->entityManager->createQuery('SELECT c FROM App\Entity\Course c WHERE c.id = :id')
                ->setParameter('id', $course->getId())
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getSingleResult();

            $currentCount = $this->enrollmentRepository->count(['course' => $course]);
            $maxCapacity = $course->getMaxCapacity();

            if ($currentCount < $maxCapacity) {
                $enrollment = new Enrollment();
                $enrollment->setStudent($student);
                $enrollment->setCourse($course);
                $enrollment->setEnrolledAt(new \DateTime());
                $this->entityManager->persist($enrollment);
                $course->setCurrentEnrollment($currentCount + 1);
                $this->entityManager->flush();
                $this->entityManager->commit();

                $this->notificationService->sendEnrollmentConfirmation($student, $course);

                return new EnrollmentResult(true, EnrollmentReason::ENROLLED, '¡Inscripción exitosa!', $course->getName());
            }

            $studentGrade = $student->getAverageGrade();
            if (null === $studentGrade) {
                $this->entityManager->rollback();

                return new EnrollmentResult(false, EnrollmentReason::NO_AVERAGE, 'No puedes inscribirte en un curso lleno sin un promedio de notas registrado.', $course->getName());
            }

            $enrollmentsInCourse = $this->enrollmentRepository->findEnrollmentsByCourseOrderedByGradeAsc($course);
            $displacedEnrollment = null;
            foreach ($enrollmentsInCourse as $enrollment) {
                $enrolledGrade = $enrollment->getStudent()->getAverageGrade() ?? 0.0;
                if ($studentGrade > $enrolledGrade) {
                    $displacedEnrollment = $enrollment;
                    break;
                }
            }

            if (null === $displacedEnrollment) {
                $this->entityManager->rollback();

                return new EnrollmentResult(false, EnrollmentReason::NO_CAPACITY, 'No hay cupo y tu promedio no es suficiente.', $course->getName());
            }

            $displacedStudent = $displacedEnrollment->getStudent();
            $this->entityManager->remove($displacedEnrollment);

            $newEnrollment = new Enrollment();
            $newEnrollment->setStudent($student);
            $newEnrollment->setCourse($course);
            $newEnrollment->setEnrolledAt(new \DateTime());
            $this->entityManager->persist($newEnrollment);
            $this->entityManager->flush();
            $this->entityManager->commit();

            $this->notificationService->sendEnrollmentDisplaced($displacedStudent, $student, $course);
            $this->notificationService->sendEnrollmentConfirmation($student, $course);

            return new EnrollmentResult(
                true,
                EnrollmentReason::DISPLACED_OTHER,
                "Entraste a {$course->getName()}. El curso estaba lleno y tu promedio te dio prioridad.",
                $course->getName(),
            );
        } catch (\Doctrine\ORM\PessimisticLockException $e) {
            $this->entityManager->rollback();

            return new EnrollmentResult(false, EnrollmentReason::NO_CAPACITY, 'Otro proceso está inscribiendo en este curso. Inténtalo de nuevo.', $course->getName());
        } catch (\Doctrine\ORM\OptimisticLockException $e) {
            $this->entityManager->rollback();

            return new EnrollmentResult(false, EnrollmentReason::NO_CAPACITY, 'Conflicto de concurrencia. Inténtalo de nuevo.', $course->getName());
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $e) {
            $this->entityManager->rollback();

            return new EnrollmentResult(false, EnrollmentReason::ALREADY_ENROLLED, 'Ya estás inscrito en este curso (detectado concurrentemente).', $course->getName());
        }
    }

    public function withdraw(User $student, Course $course, bool $bypassPeriodCheck = false): EnrollmentResult
    {
        if (!$bypassPeriodCheck) {
            $school = $student->getSchool();
            if (null !== $school && !$school->isEnrollmentOpen()) {
                return new EnrollmentResult(false, EnrollmentReason::PERIOD_CLOSED, 'El período de inscripción del colegio está cerrado.', $course->getName());
            }

            if ($course->getEnrollmentDeadline() && new \DateTimeImmutable() > $course->getEnrollmentDeadline()) {
                return new EnrollmentResult(false, EnrollmentReason::DEADLINE_PASSED, 'La fecha límite de inscripción ya pasó. No es posible darse de baja.', $course->getName());
            }
        }

        $enrollment = $this->enrollmentRepository->findOneBy(['student' => $student, 'course' => $course]);
        if (null === $enrollment) {
            return new EnrollmentResult(false, EnrollmentReason::NOT_ENROLLED, 'No estás inscrito en este curso.', $course->getName());
        }

        $this->entityManager->beginTransaction();
        try {
            $this->entityManager->createQuery('SELECT c FROM App\Entity\Course c WHERE c.id = :id')
                ->setParameter('id', $course->getId())
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getSingleResult();

            // Usar count() de filas para que el contador converja aunque viniera desviado
            $newCount = $this->enrollmentRepository->count(['course' => $course]) - 1;
            $this->entityManager->remove($enrollment);
            $course->setCurrentEnrollment($newCount);
            $this->entityManager->flush();
            $this->entityManager->commit();
        } catch (\Doctrine\ORM\PessimisticLockException $e) {
            $this->entityManager->rollback();

            return new EnrollmentResult(false, EnrollmentReason::NO_CAPACITY, 'Otro proceso está modificando este curso. Inténtalo de nuevo.', $course->getName());
        } catch (\Doctrine\ORM\OptimisticLockException $e) {
            $this->entityManager->rollback();

            return new EnrollmentResult(false, EnrollmentReason::NO_CAPACITY, 'Conflicto de concurrencia al darse de baja. Inténtalo de nuevo.', $course->getName());
        }

        return new EnrollmentResult(true, EnrollmentReason::WITHDRAWN, 'Te has dado de baja del curso.', $course->getName());
    }

}
