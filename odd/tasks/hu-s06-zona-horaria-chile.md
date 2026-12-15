# HU-S06 · Zona horaria de Chile

**Objetivo:** guardar en UTC y mostrar en America/Santiago; que un período que cierra 23:59 rechace la inscripción a las 00:00 de Chile, con test de horario de verano. **Rama:** `hu-s06-zona-horaria` · **Runner:** `php bin/phpunit` (Unit + Integration) · **Programa:** usuario. **PM:** verificación solo-lectura, docs y tracking.

## Specs

- **S1** — «Las fechas se guardan en UTC y se muestran en America/Santiago en pantallas, correos y exportaciones.»
- **S2** — «Un período que cierra a las 23:59 rechaza inscripciones a las 00:00 hora de Chile.»
- **S3** — «Un test cubre el cambio de horario de verano.»

## Tasks

- **T0 · S0 (carry S01)** — ✅ Hecho en `2b22568`: cs-fixer en `src/Controller/ChangePasswordController.php` (junta condición multilínea). Cosmético, sin comportamiento.
- **T1 · S1** — ✅ Hecho en `14dd901`: `App\Twig\ChileDateExtension` (filtro `chile_date`) aplicada en 20 templates. El único `|date(` restante es `"now"|date("Y")` del copyright (correcto: el año no necesita TZ).
- **T2 · S1,S2** — ✅ Hecho (commit de T2 en la rama):
  - Nuevo `App\Time\ChileTime` con `toUtc()` (string = hora de pared Chile; `DateTimeInterface` = instante, solo se mueve a UTC), `toChile()`, `wallTime()` (formato `datetime-local`) y `now()`. La TZ vive en un solo lugar.
  - `AdminEnrollmentPeriodController` (`enrollmentStart/End`) ahora convierte Chile→UTC.
  - `TeacherController`: create/update convierten Chile→UTC; el prefill de edición usa `ChileTime::wallTime()`, lo que **elimina el drift de 3-4 h por edición**.
  - EasyAdmin: `SchoolCrudController` (`enrollmentStart/End`, `createdAt`), `CourseCrudController` (`enrollmentDeadline`) y `EnrollmentCrudController` (`enrolledAt`) con `setTimezone('America/Santiago')` para display y `model_timezone`/`view_timezone` para el formulario.
  - Tests: `tests/Unit/Time/ChileTimeTest.php` (9 casos, DST abril y septiembre 2026 verificados con PHP) y `tests/Integration/EnrollmentPeriodTimezoneTest.php` (POST→UTC en DB, round-trip del form, S2 a medianoche Chile, y smoke de los forms de EasyAdmin).

### Detalle original de T2 (para referencia)

- Sitios: `AdminEnrollmentPeriodController:36-37` (`enrollmentStart/End`) — POST; `TeacherController:358,426` (`enrollmentDeadline`) — POST create/update; `TeacherController:443` — prefill con drift.
- **EasyAdmin también edita/muestra estas fechas** (T1 no toca templates del vendor): `SchoolCrudController:40,43`, `CourseCrudController:127`. Para el formulario: `->setFormTypeOption('model_timezone', 'UTC')->setFormTypeOption('view_timezone', 'America/Santiago')`; para index/detail: `->setTimezone('America/Santiago')` (EasyAdmin 4.26.5 lo soporta).
- **T3 · S1** — Exportaciones: `src/Controller/ExportController.php:213` (`enrollmentDeadline->format('d/m/Y')`), `src/Service/ExportService.php:65` (`enrolledAt`), y `exportDate`. Convertir a America/Santiago antes de formatear.
- **T4 · S1** — Reportes/alertas con diferencia de días: `src/Service/LowEnrollmentAlertService.php:54-64`, `src/Command/AlertLowEnrollmentCommand.php:63`. Verificar que la comparación de fechas use instantes correctos (UTC) y que el "día" se calcule en Chile.
- **T5 · S3** — Test de horario de verano: instantes fijos alrededor del cambio de Chile; un período que cierra 23:59 hora Chile rechaza 00:00 Chile del día siguiente y acepta 23:59 Chile, ambos lados del cambio de hora.
- **T6 · —** — Documentación y cierre (tabla de tareas, evidencia de verificación, Kaneo/Engram).

## Log

- **L1 (2026-12-10).** El usuario pide arrancar S06 tras confirmar S01 verde: «Cuando confirmes que pasa, arrancamos S06 (zona horaria de Chile).» Rol: usuario programa, PM verifica/documenta.
- **L2 — Estado actual verificado (2026-12-10).**
  - Sin `date.timezone` ni `America/Santiago` en config/.env/Dockerfile. App corre en **UTC** (local `date_default_timezone_get() = UTC`; imagen `dunglas/frankenphp:php8.3-alpine` default UTC).
  - Período autoritativo = `School.enrollmentStart/enrollmentEnd` (`\DateTimeImmutable`, columna `datetime` sin TZ → guardado como UTC de pared). `School::isEnrollmentOpen()` en `src/Entity/School.php:137-148` compara `new \DateTimeImmutable()` (UTC) contra start/end.
  - **Bug de entrada:** `AdminEnrollmentPeriodController:36-37` parsea `<input type="datetime-local">` con `new \DateTimeImmutable($raw)`, interpretando hora de pared de Chile como UTC. Un cierre "23:59" se guarda 23:59 UTC = 20:59/19:59 Chile → **cierra 3-4 h antes** (viola S2).
  - **Bug de display:** `|date('d/m/Y H:i')` (21 usos en 12 templates) usa TZ por defecto (UTC) → muestra UTC, no Chile (viola S1).
  - Deadline por curso (`Course.enrollmentDeadline`) mismo bug de parse en `TeacherController:358,426`, comparado en `EnrollmentService:157,257` y `AdminBulkEnrollController:68`.
  - Exportaciones (`ExportController:213`, `ExportService:65`) formatean sin convertir TZ.
- **L3 — Decisión de diseño (PM).** Mantener PHP `date.timezone = UTC` (el storage/comparación queda en UTC, correcto). Convertir SOLO en los bordes: entrada Chile→UTC, salida UTC→Chile. NO cambiar el default a America/Santiago (haría que `new \DateTimeImmutable()` guarde pared local como UTC y corrompa el storage). La lógica de `isEnrollmentOpen()` no cambia si start/end se guardan como instantes UTC correctos. Display centralizado en una extensión Twig para no repetir el TZ en 21 lugares.
- **L4 — Resuelto (2026-12-10).** El usuario aclara: «aún estamos desarrollando el producto, no hay cambios productivos, todos los datos están dentro de los fixture». No hay períodos productivos que corregir. T2 queda desbloqueado: no se necesita backfill ni reingreso; solo el fix de conversión en la entrada. Si algún fixture setea `enrollmentStart/End`, ajustarlo al nuevo modelo Chile→UTC en la misma tarea.
- **L5 — Hallazgos para T2 (2026-12-10, verificación PM).**
  - `templates/teacher/course_form.html.twig:88` usa `{{ data.enrollmentDeadline ?? '' }}`; el controlador (`TeacherController:443`) lo formatea en UTC. El `datetime-local` de edición muestra la hora corrida y, al guardar, T2 la reinterpretaría como Chile: **drift de 3-4 h por edición**. Hay que formatear la precarga en America/Santiago.
  - EasyAdmin (v4.26.5) tiene 3 `DateTimeField` editables: `SchoolCrudController:40,43` y `CourseCrudController:127`. Con `date.timezone=UTC` guardan/ muestran UTC. Fix: `setFormTypeOption('model_timezone','UTC')` + `setFormTypeOption('view_timezone','America/Santiago')` para el form, y `setTimezone('America/Santiago')` para index/detail.
  - No hay fixtures que seteen `enrollmentStart/End/Deadline`, así que no hay datos que migrar.
  - T0 y T1 ya están commiteados en la rama `hu-s06-zona-horaria` (`2b22568`, `14dd901`), 2 commits sobre `origin/main` sin push.
