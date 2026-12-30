<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ChangePasswordController extends AbstractController
{
    #[Route('/change-password', name: 'app_change_password', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(
        Request $request,
        UserPasswordHasherInterface $hasher,
        EntityManagerInterface $em,
    ): Response {
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        if ('POST' !== $request->getMethod()) {
            return $this->render('security/change_password.html.twig');
        }

        $newPassword = (string) $request->request->get('new_password', '');
        $confirm = (string) $request->request->get('confirm_password', '');

        // Compared without the check digit: that number alone is the initial
        // password of a CSV import. Separators are stripped from both sides so
        // "12.345.678" does not slip through.
        $rutBody = explode('-', $user->getRut() ?? '')[0];
        $compact = preg_replace('/[.\-\s]/', '', $newPassword);

        $error = match (true) {
            strlen($newPassword) < 8 => 'La contraseña debe tener al menos 8 caracteres.',
            $newPassword !== $confirm => 'Las contraseñas no coinciden.',
            strlen($rutBody) >= 7 && str_contains($compact, $rutBody) => 'La contraseña no puede contener tu RUT.',
            default => null,
        };

        if (null !== $error) {
            return $this->render('security/change_password.html.twig', ['error' => $error]);
        }

        $user->setPassword($hasher->hashPassword($user, $newPassword));
        $user->setMustChangePassword(false);
        $em->flush();

        $this->addFlash('success', 'Contraseña actualizada correctamente.');

        return $this->redirectToRoute('app_login');
    }
}
