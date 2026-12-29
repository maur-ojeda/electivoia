<?php

namespace App\Controller;

use App\Service\TenantContext;
use App\Time\ChileTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/enrollment-period', name: 'admin_enrollment_period')]
#[IsGranted('ROLE_ADMIN')]
class AdminEnrollmentPeriodController extends AbstractController
{
    public function __construct(private TenantContext $tenantContext)
    {
    }

    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        $school = $this->tenantContext->getCurrentSchool();

        if (null === $school) {
            $this->addFlash('error', 'No hay colegio asignado a tu cuenta.');

            return $this->redirectToRoute('admin_user_index');
        }

        if ($request->isMethod('POST')) {
            $startRaw = $request->request->get('enrollmentStart');
            $endRaw = $request->request->get('enrollmentEnd');

            // The datetime-local input carries Chilean wall time; store it in UTC.
            $school->setEnrollmentStart(ChileTime::toUtc(\is_string($startRaw) ? $startRaw : null));
            $school->setEnrollmentEnd(ChileTime::toUtc(\is_string($endRaw) ? $endRaw : null));

            $em->flush();
            $this->addFlash('success', 'Período de inscripción actualizado.');

            return $this->redirectToRoute('admin_enrollment_period');
        }

        return $this->render('admin/enrollment_period.html.twig', [
            'school' => $school,
        ]);
    }

    #[Route('/registration', name: '_registration', methods: ['POST'])]
    public function registration(Request $request, EntityManagerInterface $em): Response
    {
        $school = $this->tenantContext->getCurrentSchool();

        if (null === $school) {
            $this->addFlash('error', 'No hay colegio asignado a tu cuenta.');

            return $this->redirectToRoute('admin_user_index');
        }

        if (!$this->isCsrfTokenValid('registration_period', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'La sesión del formulario venció. Intenta de nuevo.');

            return $this->redirectToRoute('admin_enrollment_period');
        }

        $startRaw = $request->request->get('registrationStart');
        $endRaw = $request->request->get('registrationEnd');
        $start = ChileTime::toUtc(\is_string($startRaw) ? $startRaw : null);
        $end = ChileTime::toUtc(\is_string($endRaw) ? $endRaw : null);

        if (null !== $start && null !== $end && $end <= $start) {
            $this->addFlash('error', 'El cierre del registro debe ser posterior al inicio.');

            return $this->redirectToRoute('admin_enrollment_period');
        }

        $school->setRegistrationStart($start);
        $school->setRegistrationEnd($end);
        $em->flush();
        $this->addFlash('success', 'Período de registro actualizado.');

        return $this->redirectToRoute('admin_enrollment_period');
    }
}
