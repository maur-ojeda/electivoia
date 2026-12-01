<?php

namespace App\Controller;

use App\Repository\UserRepository;
use App\Security\AppUserProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

class MagicLinkController extends AbstractController
{
    public function __construct(private readonly string $mailerFrom)
    {
    }

    #[Route('/magic-login', name: 'magic_login', methods: ['GET', 'POST'])]
    public function requestLink(
        Request $request,
        UserRepository $userRepository,
        LoginLinkHandlerInterface $loginLinkHandler,
        MailerInterface $mailer,
        LoggerInterface $logger,
    ): Response {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_login');
        }

        $sent = false;
        $error = null;

        if ($request->isMethod('POST')) {
            // The form asks for the RUT the way people write it (12.345.678-9),
            // but User::setRut() stores it normalized, so the raw input never
            // matches the column. Password login works because AppUserProvider
            // normalizes before loading; this lookup has to do the same.
            $rut = AppUserProvider::normalizeRut($request->request->get('rut', ''));

            $user = $userRepository->findOneBy(['rut' => $rut]);

            // Always show "sent" to prevent RUT enumeration, even on error
            if ($user && $user->getEmail()) {
                try {
                    $loginLink = $loginLinkHandler->createLoginLink($user);

                    $email = (new TemplatedEmail())
                        // Same sender as every other notification, and on the
                        // domain verified in Resend: it rejects any sender on a
                        // domain it has not verified. The envelope sender in
                        // config/packages/mailer.yaml is the safety net for a
                        // message that forgets this; setting it here keeps the
                        // author explicit at the call site.
                        ->from($this->mailerFrom)
                        ->to($user->getEmail())
                        ->subject('Tu enlace de acceso a ElectivoIA')
                        ->htmlTemplate('email/magic_link.html.twig')
                        ->context([
                            'user' => $user,
                            'loginLink' => $loginLink,
                            'expiry' => 10,
                        ]);

                    $mailer->send($email);
                } catch (\Throwable $e) {
                    // Never reveal the failure to the visitor (it would leak
                    // whether the RUT exists), but never swallow it either: an
                    // empty catch is how passwordless login stayed broken in
                    // production without a single trace.
                    $logger->error('No se pudo enviar el enlace de acceso: '.$e->getMessage(), [
                        'exception' => $e,
                    ]);
                }
            }

            $sent = true;
        }

        return $this->render('security/magic_login.html.twig', [
            'sent' => $sent,
            'error' => $error,
        ]);
    }

    /**
     * This route is intercepted by Symfony's login_link authenticator.
     * The method body is never reached on a valid link.
     */
    #[Route('/login/link-check', name: 'login_link_check')]
    public function check(): Response
    {
        // Symfony intercepts valid links before reaching here.
        // Reaching here means the link was invalid or expired.
        $this->addFlash('error', 'El enlace de acceso ha expirado o ya fue utilizado. Solicita uno nuevo.');

        return $this->redirectToRoute('magic_login');
    }
}
