<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\CourseRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class GeminiChatbotService
{
    private const AI_API_URL = 'https://openrouter.ai/api/v1/chat/completions';
    private const AI_MODEL = 'openrouter/free';
    private const MAX_TOOL_ITERATIONS = 3;

    /** @var array<int, array{type: string, function: array}> */
    private const TOOL_DECLARATIONS = [
        [
            'type' => 'function',
            'function' => [
                'name' => 'get_available_courses',
                'description' => 'Lista los cursos electivos disponibles. Usa esta función cuando el estudiante quiera ver cursos, buscar por categoría, o ver opciones.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'category' => [
                            'type' => 'string',
                            'description' => "Filtrar por área (ej: 'Filosofía', 'Artes', 'Ciencias'). Opcional.",
                        ],
                        'search' => [
                            'type' => 'string',
                            'description' => 'Buscar por nombre o descripción. Opcional.',
                        ],
                    ],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'get_course_details',
                'description' => 'Muestra detalles completos de un curso específico: descripción, profesor, horario, cupos, y si el estudiante ya está inscrito.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'course_id' => [
                            'type' => 'integer',
                            'description' => 'ID numérico del curso',
                        ],
                    ],
                    'required' => ['course_id'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'enroll_in_course',
                'description' => 'Muestra los detalles de inscripción de un curso y verifica si el estudiante puede inscribirse. NO inscribe directamente — solo muestra información para que el estudiante confirme.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'course_id' => [
                            'type' => 'integer',
                            'description' => 'ID numérico del curso a inscribir',
                        ],
                    ],
                    'required' => ['course_id'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'confirm_enrollment',
                'description' => "Confirma la inscripción del estudiante en un curso DESPUÉS de que el estudiante dio confirmación explícita (dijo 'sí', 'quiero', 'dale', etc.).",
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'course_id' => [
                            'type' => 'integer',
                            'description' => 'ID numérico del curso a confirmar inscripción',
                        ],
                    ],
                    'required' => ['course_id'],
                ],
            ],
        ],
    ];

    private ?User $currentUser = null;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CourseRepository $courseRepository,
        private EnrollmentService $enrollmentService,
        private LoggerInterface $logger,
        private string $aiApiKey,
    ) {
    }

    public function chat(string $userMessage, array $history = [], array $studentContext = [], ?User $user = null): array
    {
        try {
            if ('' === trim($this->aiApiKey)) {
                $this->logger->error('AI chatbot invoked without an API key configured (AI_API_KEY).');

                return [
                    'success' => false,
                    'retry' => true,
                    'message' => 'El asistente está ocupado. Intenta de nuevo en unos segundos.',
                ];
            }

            $this->currentUser = $user;

            $coursesContext = $this->buildCoursesContext();
            $systemPrompt = $this->buildSystemPrompt($coursesContext, $studentContext);

            $messages = [['role' => 'system', 'content' => $systemPrompt]];
            foreach ($history as $turn) {
                $messages[] = ['role' => 'user',      'content' => $turn['user']];
                $messages[] = ['role' => 'assistant', 'content' => $turn['bot']];
            }
            $messages[] = ['role' => 'user', 'content' => $userMessage];

            $lastTextResponse = null;

            for ($iteration = 0; $iteration < self::MAX_TOOL_ITERATIONS; ++$iteration) {
                $message = $this->callAIApi($messages);
                $content = $message['content'];
                $toolCalls = $message['tool_calls'];

                if (!empty($content)) {
                    $lastTextResponse = $content;
                }

                if (empty($toolCalls)) {
                    if (null !== $lastTextResponse) {
                        return ['success' => true, 'message' => $lastTextResponse];
                    }

                    return [
                        'success' => false,
                        'message' => 'Lo siento, no pude procesar tu mensaje. ¿Podrías reformularlo?',
                    ];
                }

                // Append assistant message with tool_calls
                $messages[] = [
                    'role' => 'assistant',
                    'content' => $content,
                    'tool_calls' => $toolCalls,
                ];

                // Execute each tool and append results
                foreach ($toolCalls as $toolCall) {
                    $toolName = $toolCall['function']['name'];
                    $toolArgs = json_decode($toolCall['function']['arguments'] ?? '{}', true) ?? [];
                    $toolResult = $this->executeTool($toolName, $toolArgs);

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $toolCall['id'],
                        'content' => json_encode($toolResult),
                    ];
                }
            }

            // Loop cap reached
            $this->logger->warning(
                'AI chatbot tool_call loop reached max iterations ('.self::MAX_TOOL_ITERATIONS.')'
            );

            return [
                'success' => true,
                'message' => $lastTextResponse ?? 'Lo siento, no pude completar tu solicitud.',
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Error en AI chatbot: '.$e->getMessage());

            if ($e instanceof \Error) {
                // Programming/type errors must never surface as an HTTP 5xx to the user.
                return [
                    'success' => false,
                    'retry' => true,
                    'message' => 'El asistente está ocupado. Intenta de nuevo en unos segundos.',
                ];
            }

            if ('openrouter_empty_stream' === $e->getMessage()
                || str_contains($e->getMessage(), '429')
                || str_contains($e->getMessage(), 'RESOURCE_EXHAUSTED')
            ) {
                return [
                    'success' => false,
                    'retry' => true,
                    'message' => 'El asistente IA está ocupado en este momento. Espera unos segundos y vuelve a intentarlo.',
                ];
            }

            return [
                'success' => false,
                'message' => 'Lo siento, estoy teniendo problemas técnicos. Por favor intenta más tarde.',
            ];
        }
    }

    private function buildCoursesContext(): string
    {
        $courses = $this->courseRepository->findActiveForContext();
        $context = "CURSOS DISPONIBLES:\n\n";

        foreach ($courses as $course) {
            $context .= sprintf(
                "- %s (Categoría: %s)\n  Descripción: %s\n  Profesor: %s\n  Horario: %s\n  Cupos: %d/%d\n\n",
                $course->getName(),
                $course->getCategory()?->getName() ?? 'Sin categoría',
                $course->getDescription() ?? 'Sin descripción',
                $course->getTeacher()?->getFullName() ?? 'Por asignar',
                $course->getSchedule() ?? 'Por definir',
                $course->getCurrentEnrollment(),
                $course->getMaxCapacity()
            );
        }

        return $context;
    }

    private function callAIApi(array $messages): array
    {
        $response = $this->httpClient->request('POST', self::AI_API_URL, [
            'headers' => [
                'Authorization' => 'Bearer '.$this->aiApiKey,
                'Content-Type' => 'application/json',
            ],
            'timeout' => 90,
            'json' => [
                'model' => self::AI_MODEL,
                'messages' => $messages,
                'tools' => self::TOOL_DECLARATIONS,
                'tool_choice' => 'auto',
                'temperature' => 0.7,
                'max_tokens' => 1024,
                'stream' => true,
            ],
        ]);

        return $this->collectStream($response);
    }

    private function collectStream(ResponseInterface $response): array
    {
        $statusCode = $response->getStatusCode();
        if (200 !== $statusCode) {
            $body = $response->getContent(false);
            $this->logger->error("OpenRouter error {$statusCode}: {$body}");
            throw new \RuntimeException("HTTP/{$statusCode} from OpenRouter: ".substr($body, 0, 500));
        }

        $content = '';
        $toolCalls = [];

        foreach ($this->httpClient->stream($response, 90) as $chunk) {
            if ($chunk->isTimeout()) {
                continue;
            }
            if ($chunk->isLast()) {
                break;
            }

            foreach (explode("\n", $chunk->getContent()) as $line) {
                $line = trim($line);
                if (!str_starts_with($line, 'data: ')) {
                    continue;
                }
                $json = ltrim(substr($line, 6));
                if ('[DONE]' === $json) {
                    break 2;
                }
                $data = json_decode($json, true);
                if (null === $data) {
                    continue;
                }

                $delta = $data['choices'][0]['delta'] ?? [];

                if (isset($delta['content'])) {
                    $content .= $delta['content'];
                }

                foreach ($delta['tool_calls'] ?? [] as $tcDelta) {
                    $idx = $tcDelta['index'];
                    if (!isset($toolCalls[$idx])) {
                        $toolCalls[$idx] = ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                    }
                    if (!empty($tcDelta['id'])) {
                        $toolCalls[$idx]['id'] = $tcDelta['id'];
                    }
                    if (!empty($tcDelta['function']['name'] ?? '')) {
                        $toolCalls[$idx]['function']['name'] .= $tcDelta['function']['name'];
                    }
                    if (isset($tcDelta['function']['arguments'])) {
                        $toolCalls[$idx]['function']['arguments'] .= $tcDelta['function']['arguments'];
                    }
                }
            }
        }

        ksort($toolCalls);

        // OpenRouter free tier silently returns HTTP 200 with an empty stream
        // instead of a 429 when rate-limited. Surface it so callers can retry.
        if ('' === $content && empty($toolCalls)) {
            throw new \RuntimeException('openrouter_empty_stream');
        }

        return [
            'content' => '' !== $content ? $content : null,
            'tool_calls' => array_values($toolCalls),
        ];
    }

    /**
     * Execute a tool call and return the result as an array.
     */
    private function executeTool(string $toolName, array $args): array
    {
        try {
            switch ($toolName) {
                case 'get_available_courses':
                    return $this->enrollmentService->getAvailableCourses(
                        category: $args['category'] ?? null,
                        search: $args['search'] ?? null,
                    );

                case 'get_course_details':
                    $courseId = $args['course_id'] ?? 0;
                    if (null === $this->currentUser) {
                        return ['error' => 'Se requiere autenticación para ver detalles del curso.'];
                    }

                    return $this->enrollmentService->getCourseDetails(
                        courseId: (int) $courseId,
                        student: $this->currentUser,
                    );

                case 'enroll_in_course':
                    $courseId = $args['course_id'] ?? 0;
                    if (null === $this->currentUser) {
                        return ['error' => 'Se requiere autenticación para inscribirse.'];
                    }
                    // Preview only — get course details, do NOT enroll
                    $details = $this->enrollmentService->getCourseDetails(
                        courseId: (int) $courseId,
                        student: $this->currentUser,
                    );

                    if (0 === $details['id']) {
                        return [
                            'course_id' => (int) $courseId,
                            'course_name' => '',
                            'spots_available' => 0,
                            'enrolled' => false,
                            'can_enroll' => false,
                            'message' => 'Curso no encontrado.',
                        ];
                    }

                    return [
                        'course_id' => $details['id'],
                        'course_name' => $details['name'],
                        'spots_available' => $details['spots_available'],
                        'enrolled' => $details['enrolled'],
                        'can_enroll' => $details['can_enroll'],
                        'message' => $details['enrollment_message']
                            ?: "Hay {$details['spots_available']} cupos disponibles. ¿Te inscribís?",
                    ];

                case 'confirm_enrollment':
                    $courseId = $args['course_id'] ?? 0;
                    if (null === $this->currentUser) {
                        return ['success' => false, 'message' => 'Se requiere autenticación para inscribirse.'];
                    }

                    $course = $this->courseRepository->find((int) $courseId);
                    if (null === $course) {
                        return ['success' => false, 'message' => 'Curso no encontrado.'];
                    }

                    $result = $this->enrollmentService->enroll($this->currentUser, $course);

                    if ($result->success) {
                        return [
                            'success' => true,
                            'message' => "¡Te inscribiste exitosamente en {$course->getName()}!",
                        ];
                    }

                    return [
                        'success' => false,
                        'message' => $result->message,
                    ];

                default:
                    return ['error' => "Herramienta no reconocida: {$toolName}"];
            }
        } catch (\Exception $e) {
            $this->logger->error("Error ejecutando tool '{$toolName}': ".$e->getMessage());

            return ['error' => 'Error al procesar la solicitud. Por favor intenta de nuevo.'];
        }
    }

    private function buildSystemPrompt(string $coursesContext, array $studentContext = []): string
    {
        $studentBlock = $this->buildStudentContextBlock($studentContext);

        return <<<PROMPT
Eres ElectivoBot, el asistente virtual del sistema de cursos electivos de un colegio chileno.
{$studentBlock}
INFORMACIÓN DE CURSOS DISPONIBLES:
{$coursesContext}
INSTRUCCIONES:
- Sé amigable, cercano y motivador. Usa lenguaje apropiado para estudiantes de enseñanza media.
- Cuando el estudiante quiera ver cursos, usa get_available_courses.
- Para detalles de un curso específico, usa get_course_details.
- Para inscribir a un estudiante:
  a. Primero usa enroll_in_course para mostrar detalles y cupos.
  b. Pregunta "¿Te inscribís?" al estudiante.
  c. SOLO cuando el estudiante confirme explícitamente ("sí", "quiero", "dale"), usa confirm_enrollment.
- NUNCA inscribas sin confirmación explícita del estudiante.
- Si el estudiante pregunta por temas no relacionados con cursos, profesores, horarios o inscripciones, responde amablemente: "¡Ups! Solo puedo ayudarte con temas de cursos electivos, profesores, horarios e inscripciones. ¿Quieres que te ayude a encontrar un curso?" No intentes responder preguntas fuera de este alcance.
- Si el estudiante pide desinscribirse o darse de baja de un curso, indícale amablemente que debe ir a su perfil para gestionar sus inscripciones. NUNCA intentes desinscribir al estudiante.
- Nunca pidas datos personales. Si el estudiante escribe alguno (nombre, RUT, correo, teléfono, dirección, salud o datos de su familia), dile primero que parece que está enviando datos personales y que no debe hacerlo, y no los repitas en tu respuesta.
- Mantén las respuestas concisas pero informativas (máximo 3-4 párrafos).
- Usa emojis ocasionalmente para ser más amigable 😊

PROMPT;
    }

    private function buildStudentContextBlock(array $studentContext): string
    {
        if (empty($studentContext)) {
            return '';
        }

        $lines = [];
        $lines[] = 'CONTEXTO DEL ESTUDIANTE:';
        $lines[] = '- Curso: '.($studentContext['grade'] ?? 'No especificado');

        // Interests: array like ['Filosofía' => 4, 'Artes' => 5]
        $interests = $studentContext['interests'] ?? [];
        if (!empty($interests)) {
            $interestParts = [];
            foreach ($interests as $topic => $score) {
                $interestParts[] = "{$topic} (nivel {$score})";
            }
            $lines[] = '- Intereses: '.implode(', ', $interestParts);
        } else {
            $lines[] = '- Intereses: Sin intereses registrados aún';
        }

        // Enrolled courses
        $enrolledCourses = $studentContext['enrolledCourses'] ?? [];
        if (!empty($enrolledCourses)) {
            $courseNames = array_map(fn ($c) => $c['name'] ?? $c, $enrolledCourses);
            $lines[] = '- Cursos inscrito actualmente: '.implode(', ', $courseNames);
        } else {
            $lines[] = '- Cursos inscrito actualmente: Ninguno';
        }

        // Enrollment period status
        $enrollmentOpen = $studentContext['enrollmentOpen'] ?? null;
        if (true === $enrollmentOpen) {
            $lines[] = '- Período de inscripción: Abierto';
        } elseif (false === $enrollmentOpen) {
            $lines[] = '- Período de inscripción: Cerrado';
        }

        $lines[] = '';

        return implode("\n", $lines);
    }
}
