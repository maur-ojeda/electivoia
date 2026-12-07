# HU-R05 · Auditoría del backlog de Release 2/3

Fecha: 2026-12-07 · Rama base: `main` `212b0ef` · Runner: inspección de código (read-only)

Objetivo: repetir el ejercicio de HU-R02 sobre las 20 HUs en To Do, para saber qué ya está
en `main` antes de construirlo de nuevo. Veredictos: HECHO / PARCIAL / AUSENTE / INFRA.

## Matriz

| HU | Veredicto | Evidencia | Qué falta |
|----|-----------|-----------|-----------|
| S01 Acceso seguro | AUSENTE | sin coincidencias para bloqueo por intentos, `mustChangePassword`, `forgot-password` | bloqueo 5/15min, cambio obligatorio, recuperación por contraseña. El magic link cubre el acceso pero no reemplaza la HU |
| S03 Avatares sin datos personales | **PARCIAL · BUG DE PRIVACIDAD** | `src/Entity/User.php:477-509` | `getAvatarUrl()` manda el **RUT** como `?username=` a `avatar.iran.liara.run`; la HU exige generación local. Ver Bug 1 |
| S04 Asistente IA apto para menores | PARCIAL | `src/Service/GeminiChatbotService.php` | el servicio no lee `getRut()`/`getName()`, pero falta el manejo de error con reintento, la meta de latencia y la igualdad de cupos IA vs página |
| S05 Credenciales y respaldos | INFRA | Kaneo #5 (password rotada) | scan del historial git, respaldo diario externo, prueba de restauración, `public/` versionado |
| S06 Zona horaria de Chile | AUSENTE | sin `America/Santiago` ni `timezone` en `config`/`src` | todo el ítem, incluido el test de horario de verano |
| S07 Errores pendientes del panel | PARCIAL | `src/Controller/AdminImportController.php` | correo de admin duplicado sin 500, línea de cada duplicado, plantilla descargable |
| U01 Límite de electivos y áreas | AUSENTE | sin `maxElectives`/`minAreas` en `src` | configuración por colegio, avance, leyenda A/B/C, restricción 3M/4M |
| U02 Lista de espera por promedio | AUSENTE | no hay entidad de lista de espera | todo el ítem |
| U03 Cursos llenos explicados | AUSENTE | sólo flash de rechazo en `StudentController.php:285` | tarjeta "Lleno · se asigna por promedio", modal, inscribir de un clic, accesibilidad |
| U04 Privacidad del desplazamiento | **PARCIAL · BUG DE PRIVACIDAD** | `src/Controller/StudentController.php:281` | el flash muestra el **nombre completo del desplazado**; el correo está bien (`templates/email/enrollment_displaced.html.twig`). Ver Bug 2 |
| U05 Estado del cupo | AUSENTE | sin "puede cambiar hasta" ni estado "Confirmado" | todo el ítem |
| U06 Aviso al desplazado | AUSENTE | sólo el correo de desplazamiento (`NotificationService.php:48`) | banner en app, puesto en lista, portal del apoderado |
| U07 Rechazos con siguiente paso | PARCIAL | `StudentController.php:285` | contacto de coordinación del colegio y "puesto N"; el mensaje actual no da siguiente paso |
| U08 Horario y choques | AUSENTE | `schedule` es texto libre (`CourseCrudController.php:121`) | vista semanal y detección de choques |
| U09 Accesibilidad y pulido | PARCIAL | `templates/student/courses.html.twig:173` (emoji en UI) | nombres accesibles, teclado, un solo logout, axe sin violaciones serias |
| U10 Cálculo de asistencia | **PARCIAL · BUG DE REGLA** | `StudentController.php:361` y `:50` | fórmula al revés: cuenta `justified` y descuenta `late`. Ver Bug 3 |
| U11 Pasar lista | PARCIAL | `TeacherController.php:121-150` | sólo registra el día de hoy; falta selector de 14 días, orden por apellido y el "actualizada" |
| U12 Vista docente | PARCIAL | `templates/teacher/course_students.html.twig:81` | asistencia junto al promedio, orden/búsqueda y columna por fecha |
| U13 Portal del apoderado | PARCIAL | `templates/guardian/dashboard.html.twig` (único template) | detalle por pupilo, aviso de desplazamiento, contacto/regla, 360px |
| U14 Asistente IA y recomendaciones | PARCIAL | `templates/student/courses.html.twig:167` | botón ya visible para todos; falta tarjeta de invitación y la razón visible en los cursos recomendados |

## Bugs encontrados

1. **S03 — RUT de menores enviado a un tercero.** `User::getAvatarUrl()` arma
   `https://avatar.iran.liara.run/public/{boy|girl}/?username=<RUT>&size=200`. Cada `<img>` del
   avatar expone el RUT al servicio externo, que es exactamente lo que S03 prohíbe. También
   explica los 502 de avatares del issue.
2. **U04 — el desplazado queda expuesto.** `StudentController.php:281`:
   `"¡Inscripción exitosa! Reemplazaste a {$lowestStudent->getFullName()}."`. Un alumno ve el
   nombre completo de otro alumno que perdió el cupo. La spec pide el mensaje sin nombre.
3. **U10 — fórmula de asistencia invertida y duplicada.** `StudentController.php:361`
   (`attendance()`) y `:50` (dashboard): `(present + justified) / total`. La spec dice
   `(present + late) / sessions`, con justificadas fuera del numerador. Consecuencia: una
   alumna con sólo atrasos aparece con **0%**, y una con justificados sube. Está en dos lugares.

## Orden recomendado

1. **U04** — una línea, fuga de nombre entre pares; test con dientes.
2. **S03** — reemplazar el avatar externo por iniciales locales; saca el RUT de la red.
3. **U10** — extraer la regla a un servicio único (mismo patrón que LowEnrollmentAlertService) y corregir la fórmula.
4. **U02** — es la HU de mayor valor funcional del backlog y no existe nada.
5. **S06** — zona horaria: barata de acotar, y hay períodos que cierran 23:59.

## No verificado en esta auditoría

axe-core, latencia real del asistente (<8s), scan del historial git, prueba de restauración de
respaldo, generación de plantilla CSV, y el detalle fino de U12/U13. Requieren ejecución, no grep.

## Estado de los fixes (2026-12-07)

- **U04** — resuelto. `StudentController::enroll()` y `EnrollmentController::enroll()` (segunda
  implementación del mismo flujo, sin uso en templates) ya no nombran ni muestran el correo del
  desplazado; el mensaje pasa a "¡Inscripción exitosa! Entraste a {curso}. El curso estaba lleno y
  tu promedio te dio prioridad." Test `DisplacementPrivacyTest` (RED mostró el texto real
  `Reemplazaste a Valentina Ocultapellido.`).
- **S03** — resuelto. `User::getAvatarUrl()` devuelve un SVG inline en base64 con las iniciales y un
  color derivado del nombre; sin RUT, sin red, sin 502. Test `tests/Unit/Entity/UserAvatarTest.php`
  (6 casos, con dientes: volver a la URL externa hace fallar 5).
- **U10** — pendiente. La fórmula sigue invertida y duplicada en `StudentController.php:50` y `:361`.
- **Deuda detectada:** el flujo de inscripción está implementado dos veces (`StudentController` y
  `EnrollmentController`) y el servicio (`EnrollmentService`) es una tercera. Consolidar es la
  próxima limpieza natural, con el patrón de `LowEnrollmentAlertService`.
