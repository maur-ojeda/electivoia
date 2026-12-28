<?php

namespace App\Tests\Integration;

use App\Controller\ChatbotController;
use App\Entity\User;
use App\Repository\EnrollmentRepository;
use App\Service\GeminiChatbotService;
use App\Service\TenantContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

class ChatbotControllerTest extends TestCase
{
    private Request $controllerRequest;

    public function testUnauthenticatedRequestReturns401(): void
    {
        $controller = $this->createController(user: null);

        $request = new Request([], [], [], [], [], [], json_encode(['message' => 'Hola', 'consent' => true]));
        $request->headers->set('Content-Type', 'application/json');

        $response = $controller->chat($request, $this->createMock(GeminiChatbotService::class));

        $this->assertEquals(401, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['success']);
        $this->assertStringContainsString('iniciar sesión', $data['message']);
    }

    public function testEmptyMessageReturns400(): void
    {
        $controller = $this->createController();

        $request = new Request([], [], [], [], [], [], json_encode(['message' => '']));
        $request->headers->set('Content-Type', 'application/json');

        $response = $controller->chat($request, $this->createMock(GeminiChatbotService::class));

        $this->assertEquals(400, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['success']);
    }

    public function testValidRequestCallsChatbotService(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getFullName')->willReturn('Juan Pérez');
        $user->method('getGrade')->willReturn('3B');

        $controller = $this->createController(user: $user);

        $chatbotService = $this->createMock(GeminiChatbotService::class);
        $chatbotService
            ->expects($this->once())
            ->method('chat')
            ->with(
                $this->equalTo('¿Qué cursos hay?'),
                $this->anything(),
                $this->callback(function ($context) {
                    return !array_key_exists('name', $context)
                        && '3B' === $context['grade'];
                }),
                $this->identicalTo($user)
            )
            ->willReturn(['success' => true, 'message' => 'Tenemos varios cursos.']);

        $request = new Request([], [], [], [], [], [], json_encode(['message' => '¿Qué cursos hay?', 'consent' => true]));
        $request->headers->set('Content-Type', 'application/json');

        $response = $controller->chat($request, $chatbotService);

        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertEquals('Tenemos varios cursos.', $data['message']);
    }

    public function testMessageWithoutConsentNeverReachesTheAssistant(): void
    {
        $controller = $this->createController(user: $this->createMock(User::class));
        $chatbotService = $this->createMock(GeminiChatbotService::class);
        $chatbotService->expects($this->never())->method('chat');

        $request = new Request([], [], [], [], [], [], json_encode(['message' => '¿Qué cursos hay?']));
        $response = $controller->chat($request, $chatbotService);

        $this->assertStringContainsString('aceptar', json_decode($response->getContent(), true)['message']);
    }

    public function testPersonalDataIsBlockedAndNotStored(): void
    {
        $controller = $this->createController(user: $this->createMock(User::class));
        $chatbotService = $this->createMock(GeminiChatbotService::class);
        $chatbotService->expects($this->never())->method('chat');

        $request = new Request([], [], [], [], [], [], json_encode(['message' => 'mi rut es 21.345.678-9', 'consent' => true]));
        $response = $controller->chat($request, $chatbotService);

        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['success']);
        $this->assertStringContainsString('datos personales', $data['message']);
        $this->assertEmpty($this->controllerRequest->getSession()->get('chatbot_history'));
    }

    public function testHistoryIsStoredInSession(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getFullName')->willReturn('Test User');
        $controller = $this->createController(user: $user);

        $chatbotService = $this->createMock(GeminiChatbotService::class);
        $chatbotService
            ->method('chat')
            ->willReturn(['success' => true, 'message' => 'Respuesta 1']);

        // First message
        $request1 = new Request([], [], [], [], [], [], json_encode(['message' => 'Hola', 'consent' => true]));
        $request1->headers->set('Content-Type', 'application/json');
        $controller->chat($request1, $chatbotService);

        // Verify history stored
        $session = $this->controllerRequest->getSession();
        $history = $session->get('chatbot_history', []);
        $this->assertCount(1, $history);
        $this->assertEquals('Hola', $history[0]['user']);
        $this->assertEquals('Respuesta 1', $history[0]['bot']);
    }

    public function testClearHistoryRemovesSessionData(): void
    {
        $controller = $this->createController();

        // Add some history first
        $session = $this->controllerRequest->getSession();
        $session->set('chatbot_history', [['user' => 'Hola', 'bot' => 'Hola!']]);

        $response = $controller->clearHistory();

        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['success']);

        $this->assertEmpty($session->get('chatbot_history'));
    }

    public function testStudentContextIncludesEnrollmentOpen(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getFullName')->willReturn('María');

        $school = $this->createMock(\App\Entity\School::class);
        $school->method('isEnrollmentOpen')->willReturn(true);

        $tenantContext = $this->createMock(TenantContext::class);
        $tenantContext->method('getCurrentSchool')->willReturn($school);

        $controller = $this->createController(user: $user, tenantContext: $tenantContext);

        $capturedContext = null;
        $chatbotService = $this->createMock(GeminiChatbotService::class);
        $chatbotService
            ->expects($this->once())
            ->method('chat')
            ->willReturnCallback(function ($message, $history, $context) use (&$capturedContext) {
                $capturedContext = $context;

                return ['success' => true, 'message' => 'Ok'];
            });

        $request = new Request([], [], [], [], [], [], json_encode(['message' => 'Hola', 'consent' => true]));
        $request->headers->set('Content-Type', 'application/json');
        $controller->chat($request, $chatbotService);

        $this->assertTrue($capturedContext['enrollmentOpen']);
    }

    public function testStudentContextWithNoEnrollments(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getFullName')->willReturn('Pedro');

        $enrollmentRepo = $this->createMock(EnrollmentRepository::class);
        $enrollmentRepo->method('findBy')->willReturn([]);

        $controller = $this->createController(user: $user, enrollmentRepo: $enrollmentRepo);

        $capturedContext = null;
        $chatbotService = $this->createMock(GeminiChatbotService::class);
        $chatbotService
            ->expects($this->once())
            ->method('chat')
            ->willReturnCallback(function ($message, $history, $context) use (&$capturedContext) {
                $capturedContext = $context;

                return ['success' => true, 'message' => 'Ok'];
            });

        $request = new Request([], [], [], [], [], [], json_encode(['message' => 'Hola', 'consent' => true]));
        $request->headers->set('Content-Type', 'application/json');
        $controller->chat($request, $chatbotService);

        $this->assertEmpty($capturedContext['enrolledCourses']);
    }

    private function createController(
        ?User $user = null,
        ?TenantContext $tenantContext = null,
        ?EnrollmentRepository $enrollmentRepo = null,
    ): ChatbotController {
        $requestStack = new RequestStack();
        $this->controllerRequest = new Request();
        $this->controllerRequest->setSession(new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()
        ));
        $requestStack->push($this->controllerRequest);

        if (null === $tenantContext) {
            $tenantContext = $this->createMock(TenantContext::class);
            $tenantContext->method('getCurrentSchool')->willReturn(null);
        }

        if (null === $enrollmentRepo) {
            $enrollmentRepo = $this->createMock(EnrollmentRepository::class);
            $enrollmentRepo->method('findBy')->willReturn([]);
        }

        $controller = new ChatbotController($requestStack, $tenantContext, $enrollmentRepo);

        // AbstractController::getUser() requires a container — always set one.
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        if (null !== $user) {
            $token = $this->createMock(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            $tokenStorage->method('getToken')->willReturn($token);
        }
        $controller->setContainer($this->createContainerWithTokenStorage($tokenStorage));

        return $controller;
    }

    private function createContainerWithTokenStorage(TokenStorageInterface $tokenStorage)
    {
        $container = new \Symfony\Component\DependencyInjection\Container();
        $container->set('security.token_storage', $tokenStorage);

        return $container;
    }
}
