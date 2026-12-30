<?php

namespace App\Controller\Admin;

use App\Entity\Enrollment;
use App\Entity\User;
use App\Service\EnrollmentService;
use App\Service\TenantContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

class EnrollmentCrudController extends AbstractCrudController
{
    public function __construct(
        private TenantContext $tenantContext,
        private AdminUrlGenerator $adminUrlGenerator,
        private RequestStack $requestStack,
        private RouterInterface $router,
        private EnrollmentService $enrollmentService,
    ) {
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entity): void
    {
        if ($entity instanceof Enrollment && null === $entity->getEnrolledAt()) {
            $entity->setEnrolledAt(new \DateTime());
        }

        parent::persistEntity($entityManager, $entity);
    }

    public function deleteEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if (!$entityInstance instanceof Enrollment) {
            parent::deleteEntity($entityManager, $entityInstance);

            return;
        }

        $student = $entityInstance->getStudent();
        $course = $entityInstance->getCourse();

        if (null === $student || null === $course) {
            parent::deleteEntity($entityManager, $entityInstance);

            return;
        }

        // bypassPeriodCheck=true: admin puede dar de baja fuera del período (S8).
        // withdraw() usa count()-based para el contador, cerrando el desvío acumulado.
        $this->enrollmentService->withdraw($student, $course, true);
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $qb = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);

        if ($this->tenantContext->hasSchool() && !$this->isGranted('ROLE_SUPER_ADMIN')) {
            $qb->join('entity.course', '_enr_c')
                ->andWhere('_enr_c.school = :_tenant_school')
                ->setParameter('_tenant_school', $this->tenantContext->getCurrentSchool());
        }

        return $qb;
    }

    public static function getEntityFqcn(): string
    {
        return Enrollment::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Inscripción')
            ->setEntityLabelInPlural('Inscripciones')
            ->setPageTitle('index', 'Listado de Alumnos Inscritos')
            ->setSearchFields(['student.fullName', 'course.name'])
            ->setEntityPermission('SAME_SCHOOL');
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            // Index: columnas de solo lectura para mostrar datos legibles
            TextField::new('student.fullName', 'Nombre Alumno')->onlyOnIndex(),
            TextField::new('student.rut', 'RUT del Alumno')->onlyOnIndex(),
            TextField::new('course.name', 'Curso')->onlyOnIndex(),

            // Forms: campos de asociación para seleccionar entidades
            AssociationField::new('student', 'Alumno')
                ->onlyOnForms()
                ->setFormTypeOption('query_builder', function ($repo) {
                    $qb = $repo->createQueryBuilder('u')
                        ->where('json_array_contains(u.roles, :role) = true')
                        ->setParameter('role', 'ROLE_STUDENT')
                        ->orderBy('u.fullName', 'ASC');
                    $school = $this->tenantContext->getCurrentSchool();
                    if (null !== $school && !$this->isGranted('ROLE_SUPER_ADMIN')) {
                        $qb->andWhere('u.school = :school')->setParameter('school', $school);
                    }

                    return $qb;
                })
                ->setFormTypeOption('choice_label', function (?User $user) {
                    if (null === $user) {
                        return '';
                    }

                    return sprintf('%s (%s)', $user->getFullName() ?? 'Sin nombre', $user->getRut() ?? 'Sin RUT');
                }),
            AssociationField::new('course', 'Curso Inscrito')
                ->onlyOnForms()
                ->setFormTypeOption('query_builder', function ($repo) {
                    $qb = $repo->createQueryBuilder('c')
                        ->where('c.isActive = true')
                        ->orderBy('c.name', 'ASC');
                    $school = $this->tenantContext->getCurrentSchool();
                    if (null !== $school && !$this->isGranted('ROLE_SUPER_ADMIN')) {
                        $qb->andWhere('c.school = :school')->setParameter('school', $school);
                    }

                    return $qb;
                }),

            DateTimeField::new('enrolledAt', 'Fecha de Inscripción')
                ->setFormat('dd/MM/yyyy HH:mm')
                ->setTimezone('America/Santiago')
                ->onlyOnIndex(),
        ];
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('course', 'Curso'))
            ->add(EntityFilter::new('student', 'Alumno'));
    }

    public function configureActions(Actions $actions): Actions
    {
        $courseId = $this->getCourseFilterId();

        if (null !== $courseId) {
            $exportPdf = Action::new('exportEnrollmentsPdf', 'Exportar PDF', 'fa fa-file-pdf')
                ->linkToUrl(fn () => $this->generateExportUrl($courseId, 'pdf'));

            $exportExcel = Action::new('exportEnrollmentsExcel', 'Exportar Excel', 'fa fa-file-excel')
                ->linkToUrl(fn () => $this->generateExportUrl($courseId, 'xlsx'));

            $actions = $actions
                ->add(Crud::PAGE_INDEX, $exportPdf)
                ->add(Crud::PAGE_INDEX, $exportExcel);
        }

        return $actions
            // The generic form would skip capacity, period and counter rules.
            // Admins enroll through "Inscripción masiva".
            ->disable(Action::NEW)
            ->remove(Crud::PAGE_INDEX, Action::EDIT)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->update(Crud::PAGE_INDEX, Action::DELETE, function (Action $action) {
                return $action->setLabel('Dar de baja')->setIcon('fa fa-user-times');
            })
            ->update(Crud::PAGE_DETAIL, Action::DELETE, function (Action $action) {
                return $action->setLabel('Dar de baja')->setIcon('fa fa-user-times');
            });
    }

    private function getCourseFilterId(): ?int
    {
        $request = $this->requestStack->getCurrentRequest();
        $filters = $request->query->all('filters');

        return isset($filters['course']['value']) ? (int) $filters['course']['value'] : null;
    }

    private function generateExportUrl(int $courseId, string $format): string
    {
        return $this->router->generate('admin_export_students', [
            'id' => $courseId,
            '_format' => $format,
        ]);
    }

    public function exportEnrollments(): \Symfony\Component\HttpFoundation\Response
    {
        $courseId = $this->getCourseFilterId();

        if (null === $courseId) {
            throw $this->createNotFoundException('Seleccioná un curso para exportar.');
        }

        return $this->redirect($this->generateExportUrl($courseId, $this->requestStack->getCurrentRequest()->query->get('format', 'xlsx')));
    }
}
