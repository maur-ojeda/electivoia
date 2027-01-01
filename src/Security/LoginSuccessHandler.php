<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Redirige al usuario a una página específica después de iniciar sesión con éxito,
 * basándose en su rol.
 */
class LoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    private RouterInterface $router;

    public function __construct(RouterInterface $router)
    {
        $this->router = $router;
    }

    /**
     * Se llama cuando un intento de autenticación interactiva tiene éxito.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        $home = HomeRoute::for($token->getUser());
        $targetUrl = null === $home ? '/' : $this->router->generate($home);

        // Redirigir a la URL determinada
        return new RedirectResponse($targetUrl);
    }
}
