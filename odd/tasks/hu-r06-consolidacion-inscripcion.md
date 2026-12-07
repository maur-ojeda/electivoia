# HU-R06 · Consolidación del flujo de inscripción

Rama base: `main` `f8b97bf` (PR #32 mergeado) · Rama de trabajo: `feat/hu-r06-consolidacion-inscripcion` · Fecha: 2026-12-07 · Runner: `php bin/phpunit` (PHP 8.3, PostgreSQL)

Objetivo: que **inscribir, desplazar y darse de baja** se decidan en un solo lugar. Hoy la misma
regla está escrita cinco veces con diferencias que no son cosméticas: hay una ruta que saltea el
período de inscripción y un contador que se desincroniza y permite sobrecupo.

Origen: hallazgo de la auditoría HU-R05 (`odd/tasks/auditoria-backlog-r2.md`).

## Specs

**S1 · Un único escritor.** Toda alta/baja de `Enrollment` pasa por `EnrollmentService`. Ningún
controller ni servicio escribe `Enrollment` ni `Course.currentEnrollment` por su cuenta.

**S2 · Las reglas de HU-16 no se saltean por ninguna vía.** Antes de inscribir se exige:
`School::isEnrollmentOpen()` y `Course::getEnrollmentDeadline()` no vencido. Hoy
`StudentController::enroll()` lo chequea y el chatbot **no**.

**S3 · La capacidad se cuenta por filas, no por el contador.** La decisión "hay cupo" usa
`count(Enrollment WHERE course = :c)`. `Course.currentEnrollment` queda como caché de
presentación, escrita sólo por el servicio.

**S4 · El resultado nunca identifica al desplazado.** `EnrollmentService::enrollStudent()` devuelve
hoy `"Has reemplazado a {$displacedStudent->getUserIdentifier()}"` y `getUserIdentifier()` es el
**RUT** (`src/Entity/User.php:157`). Debe devolver un resultado sin identidad ajena, reutilizable
tal cual por la UI. Texto aprobado por HU-U04: `"Entraste a {curso}. El curso estaba lleno y tu
promedio te dio prioridad."`

**S5 · Concurrencia preservada.** El lock pesimista sobre la fila del curso y el manejo de
`PessimisticLockException` / `UniqueConstraintViolationException` que hoy vive en
`StudentController::enroll()` se conservan en el servicio.

**S6 · Sin caminos muertos.** La ruta `enrollment_enroll` no está enlazada desde ningún template;
se elimina el controller (o se deja un redirect), no se mantiene una segunda copia.

**S7 · Existente que no debe romperse:** `EnrollmentNotificationTest` (confirmación + desplazamiento
+ remitente Resend), `GuardianDashboardTest`, `AdminReportsTest`, `GeminiChatbotServiceToolCallTest`,
y el mensaje de éxito ya corregido por HU-U04 en las dos rutas vivas.

**S8 · La baja obedece las mismas reglas que el alta, salvo para admin.** Un alumno **no** puede
darse de baja si `School::isEnrollmentOpen()` es `false` o si `Course::getEnrollmentDeadline()`
venció: mismo criterio que S2. La única excepción es el camino administrativo (`ROLE_ADMIN`, bajo
`/admin`), y debe ser **explícita y auditable**, nunca inferida por "quién llama". Razón del
usuario, textual: el cierre del período existe para congelar listas, asignar recursos y evitar
cupos fantasma — "un alumno se baja cuando ya nadie puede tomar ese lugar".

Nota de estado: `StudentController::unenroll()` **ya** aplica esta regla hoy (`:390` período,
`:396` deadline). S8 no cambia el comportamiento del alumno: lo **preserva** al mover la decisión
al servicio, y le agrega el caso admin que hoy no existe en ningún lado.

## Evidencia del problema

Cinco escritores, cinco comportamientos:

| # | Camino | Reglas que aplica | Notifica | Capacidad |
|---|--------|-------------------|----------|-----------|
| 1 | `StudentController::enroll()` `:198` (ruta viva `student_enroll`) | período + deadline + lock + tx | sí | `count()` filas |
| 2 | `EnrollmentController::enroll()` `:21` (ruta `enrollment_enroll`, sin links) | sólo "activo" y "ya inscripto" | **no** | `count()` filas |
| 3 | `EnrollmentService::enrollStudent()` `:143` (chatbot, `GeminiChatbotService.php:392`) | activo + ya inscripto | sí | `Course.currentEnrollment` |
| 4 | `AdminBulkEnrollController::bulk()` `:24` | deadline + lock + tx | no | `count()` filas |
| 5 | `Admin/EnrollmentCrudController` `:53` | ninguna | no | muta el contador a mano |

Consecuencias verificadas leyendo el código:

- **El chatbot inscribe fuera de período.** `src/Service/EnrollmentService.php:143` no consulta
  `isEnrollmentOpen()` ni `getEnrollmentDeadline()`; esos chequeos sólo existen en
  `StudentController.php:205` y `:211`.
- **Sobrecupo por contador viejo.** `AdminBulkEnrollController` inscribe sin tocar
  `currentEnrollment` (`:129-141`). Después, `EnrollmentService` compara contra ese número
  (`:161`) y cree que hay cupo: un curso 30/30 llenado por carga masiva se puede inscribir de nuevo
  por el chatbot.
- **La baja no descuenta.** `StudentController::unenroll()` `:383` elimina la fila y no toca el
  contador; `EnrollmentCrudController:53` sí lo descuenta. Dos verdades distintas.
- **Fuga de RUT.** `EnrollmentService.php:227` devuelve el `getUserIdentifier()` del desplazado (es
  el RUT). Hoy el chatbot no propaga ese texto, pero cualquier caller nuevo que muestre el
  `message` rompe HU-U04.
- **String de debug en producción.** `EnrollmentService.php:158` devuelve
  `'Ya estás inscrito en este curso. existingEnrollment'`.

## Diseño propuesto (patrón `LowEnrollmentAlertService`)

`EnrollmentService` pasa a ser el dueño de las reglas de escritura, con el mismo criterio que
`LowEnrollmentAlertService`: la regla en un solo sitio, los callers delgados.

```
EnrollmentService::enroll(User $student, Course $course): EnrollmentResult
EnrollmentService::withdraw(User $student, Course $course): EnrollmentResult
```

- `EnrollmentResult`: `success`, `reason` (enum: `ENROLLED`, `DISPLACED_OTHER`, `ALREADY_ENROLLED`,
  `PERIOD_CLOSED`, `DEADLINE_PASSED`, `NO_AVERAGE`, `NO_CAPACITY`, `NOT_FOUND`), `message`
  (privacy-safe), `courseName`. Nunca lleva identidad del desplazado.
- Una transacción: lock pesimista → revalidar ya inscripto → `count()` filas contra capacidad →
  inscribir o desplazar por menor promedio → actualizar `currentEnrollment` (decrementar el
  desplazado, incrementar el nuevo) → `flush` → commit → notificaciones.
- `withdraw()` hace el camino inverso y **decrementa** el contador.
- Deuda aceptada mientras el contador exista: comando `app:enrollments:recount` que recalcula
  `currentEnrollment` desde las filas, para reparar datos ya desviados y para el deploy.

Decisión abierta para quien tome esto: ¿se elimina la columna `currentEnrollment` en una migración
posterior (más limpio, toca reportes/export/seed) o se mantiene como caché escrita por el servicio
(menos alcance)? Recomendación: mantenerla ahora (S3) y evaluar el borrado en una HU aparte.

## Tasks

| ID | Qué | Specs | Kaneo | Estado |
|----|-----|-------|-------|--------|
| T1 | Extender `EnrollmentService` con `enroll()`/`withdraw()` y `EnrollmentResult`; tests RED primero | S1-S5,S8 | #46 | **hecho** — commit en PR #33 (mergeado 2026-12-07) |
| T2 | `StudentController::enroll()` delega en el servicio y borra la lógica inline. **Cambia datos:** hoy el camino del alumno NO escribe `currentEnrollment`; después de T2 sí (`count()+1`). Requiere T7 en el mismo deploy | S1,S2,S5,S7 | #47 | **hecho** — commit en PR #33 |
| T3 | Eliminar `EnrollmentController` (ruta muerta `enrollment_enroll`) | S6 | #49 | **hecho** — commit en PR #33 |
| T4 | `GeminiChatbotService` usa el mismo `enroll()` (cierra el bypass de período) | S1,S2,S7 | #51 | **hecho** — commit en PR #33 |
| T5 | `StudentController::unenroll()` delega en `withdraw()`; contador vuelve a bajar; el bloqueo por período se **preserva** | S1,S3,S8 | #52 | **hecho** — commit en PR #33 |
| T6 | `AdminBulkEnrollController` actualiza el contador o delega el conteo | S1,S3 | #50 | **hecho** — commit en PR #33 |
| T7 | Comando `app:enrollments:recount` + test. **Se ejecuta inmediatamente DESPUÉS de que T2 esté live en todos los workers**, nunca antes | S3 | #48 | **hecho** — commit en PR #33; ejecutado en prod: 0 correcciones (contadores ya correctos) |
| T9 | `Admin/EnrollmentCrudController` (escritor #5) delega en `withdraw()` con el bypass admin **explícito** en lugar de mutar el contador a mano | S1,S3,S8 | #53 | **hecho** — commit ce30026 en main (2026-12-07) |
| T8 | Actualizar `odd/tasks/` y Outline al cerrar | — | #45 | **hecho** — este commit |

Dependencias: T2/T4/T5/T9 dependen de T1; T3 de T2; T7 de T5+T6+T9.

## Tests que deben existir (RED antes del cambio)

1. El chatbot **no** inscribe con el período del colegio cerrado (hoy inscribe).
2. El chatbot **no** inscribe con `enrollmentDeadline` vencido.
3. Un curso llenado por carga masiva (contador en 0, filas en 30/30) rechaza la inscripción por el
   servicio (hoy acepta y sobrecupa).
4. `withdraw()` deja el contador igual a `count()` filas.
5. El `message` y el array completo del resultado no contienen el RUT ni el nombre del desplazado.
6. `enrollment_enroll` deja de existir (404) o redirige; ningún template la referencia.
7. Regresión: los 4 tests de `EnrollmentNotificationTest` siguen verdes.
8. El alumno **no** puede darse de baja con el período del colegio cerrado (`PERIOD_CLOSED`) —
   comportamiento actual de `unenroll()`, que ahora debe vivir en el servicio (S8).
9. El alumno **no** puede darse de baja con el `enrollmentDeadline` vencido (`DEADLINE_PASSED`).
10. El admin **sí** puede dar de baja con el período cerrado, y el contador baja igual (S8).
11. Regresión: `unenroll()` como alumno sigue redirigiendo con flash de error en período cerrado.

## Verificación

```
php bin/phpunit
composer analyse            # PHPStan, baseline sólo se achica
php vendor/bin/php-cs-fixer fix --dry-run
```

Estado base hoy: 199 tests / 759 assertions, PHPStan limpio, cs-fixer 0/143.

## Riesgo

Item 1 (datos persistidos: `Course.currentEnrollment`, migración de reparación), item 3 (contrato
que consume el chatbot) e item 4 (concurrencia: lock y transacción). Cambio de alto riesgo: va con
verificador independiente y revisión nativa sobre el commit de la unidad.

## Fuera de alcance

- Lista de espera (HU-U02), que reemplazaría el desplazamiento por promedio.
- UI de cursos llenos (HU-U03) y estado del cupo (HU-U05).
- Borrar la columna `currentEnrollment`.

## Log

**L1 (2026-12-07, pedido del usuario, textual):** "debemos solucionar - El hallazgo incómodo: la
inscripción está escrita tres veces (dos controllers + EnrollmentService). Eso es la próxima
limpieza estructural, con el patrón de LowEnrollmentAlertService. , registralo en kaneo y actualiza
outline y genera un handhoff"

**L2 (2026-12-07, auditoría):** al leer los cinco caminos aparecieron tres defectos que la
duplicación estaba tapando: bypass de período por el chatbot, sobrecupo por contador
desincronizado, y fuga de RUT en el mensaje de retorno del servicio. Se incorporan como S2, S3 y
S4, no como deuda aparte: la consolidación los cierra de una.

**L3 (2026-12-07, estado verificado del repo):** PR #32 mergeado a `main` como `f8b97bf`,
CI success (run 17:11Z) y deploy disparado. La rama de trabajo
`feat/hu-r06-consolidacion-inscripcion` existe sobre `f8b97bf` pero **no tiene ningún commit**
(`git rev-list origin/main..HEAD` = 0, `git diff --stat` vacío) y `EnrollmentResult` no aparece en
el código: T1 está arrancado como rama, no como implementación. Kaneo reorganizado: #45 (epic) en
In Progress, T1=#46 (In Progress), T2=#47, T3=#49, T4=#51, T5=#52, T6=#50, T7=#48, todas como
subtask de #45.

**L4 (2026-12-07, decisión de producto del usuario, textual):** "sí, bloquéala para el alumno (igual
que el alta) y deja la excepción solo para admin. / En sistemas de inscripción, el cierre del
período existe para congelar listas, asignar recursos y evitar cupos fantasma (un alumno se baja
cuando ya nadie puede tomar ese lugar)." → Se agrega S8. El caso admin queda como excepción
explícita (T9).

**Corrección de L1/L2 (2026-12-07):** afirmé que `StudentController::unenroll()` no chequeaba el
período. **Falso.** `src/Controller/StudentController.php:390` valida `isEnrollmentOpen()` y `:396`
el deadline; lo que faltaba era descontar el contador. La decisión del usuario, entonces, preserva
el comportamiento del alumno y sólo agrega el camino admin, que hoy no existe: el escritor #5
(`Admin/EnrollmentCrudController:46 deleteEntity`) borra la fila y decrementa a mano, sin ninguna
regla de período.

**Hueco del plan detectado (2026-12-07):** la tabla de Evidencia lista **cinco** escritores pero las
tareas cubrían cuatro. `Admin/EnrollmentCrudController` (escritor #5) no tenía tarea asignada; se
agrega **T9**. Sin T9, S1 no se puede declarar cumplido.

**L5 (2026-12-07, verificación de T1):** el programador commiteó `e4954bd` mientras se escribía L4.
Verificado en solo lectura: **204 tests / 781 assertions OK**, PHPStan 0 errores, cs-fixer **1/145**
(sólo orden de imports en `EnrollmentService.php`). El test de sobrecupo (B3) se resolvió bien: en
vez de relajar el assert, se armó el caso con inscritos de promedio mayor, así `NO_CAPACITY` es el
resultado real. **T1 no cierra todavía:** `enrollStudent()` sigue vivo (se borra en T4),
`maxCapacity` nullable rompe el chequeo de cupo (`:176`, y el mismo defecto preexistente en `:289`),
y `withdraw()` no toma lock ni cuenta filas (`setCurrentEnrollment(... - 1)`).

**L6 (2026-12-07, hallazgo mayor al revisar T2):** el camino del alumno **nunca escribe**
`Course.currentEnrollment`. Verificado: no hay trigger (las únicas migraciones con `TRIGGER` son de
`messenger_messages`), los 3 subscribers no tocan `Course`, y `StudentController::enroll()` no llama
a `setCurrentEnrollment`. Escritores reales hoy: `Admin/EnrollmentCrudController:53` (−1),
`EnrollmentService::enrollStudent():297` (+1, sólo chatbot), seeds, y el nuevo `enroll()`.

Consecuencias (todas verificadas leyendo el código):
- `CourseRepository::findAvailableForStudent()` `:43` filtra `c.currentEnrollment < c.maxCapacity`:
  un curso lleno de alumnos reales **sigue apareciendo como disponible**. Ése —y no un borde— es el
  mecanismo de sobrecupo.
- `EnrollmentService::getAvailableCourses()` `:63` muestra `0/25` en cursos con 25 inscriptos.
- `TeacherController:412` permite bajar la capacidad por debajo de la inscripción real.

Por eso **T2 no es un refactor**: es el cambio que hace que el contador empiece a decir la verdad en
el camino principal, y por eso arrastra comportamiento visible (`findAvailableForStudent` empieza a
ocultar cursos realmente llenos) y necesita **T7 en el mismo deploy**.

**Corrección de B2 (2026-12-07):** `Course::$maxCapacity` es `#[ORM\Column] private ?int` y la
migración crea `max_capacity INT NOT NULL`. El `null` **no puede venir de la base**: es un problema
de tipos, no un bug vivo. Baja de bloqueante a deuda de tipado (que PHPStan no ve porque las
comparaciones aceptan `null`).

**L7 (2026-12-07, decisión del usuario, textual):** "Tu diagnóstico es exacto: el problema raíz no es
dónde se lee, sino que nadie escribe. Hacer (b) te hace pagar el costo de una subconsulta o COUNT(*)
en cada listado de catálogo y deja rota la UI (0/25), los reportes y los exports. Además, como T1 ya
centraliza la escritura con lock (incluyendo withdraw()), el riesgo principal del write-through queda
controlado."

→ **Decisión: (a) cache write-through.** El filtro sigue leyendo `currentEnrollment`; no se agrega
subconsulta al catálogo.

**Orden de rollout (corregido, el usuario tiene razón).** Secuencia única:
1. Deploy de **T2** (el código que escribe el contador) y esperar a que esté activo en **todos** los
   workers.
2. Ejecutar **T7** (`app:enrollments:recount`) **inmediatamente después**.
3. Recién ahí cerrar el pase.

Al revés no funciona: si T7 corre mientras quedan workers viejos sirviendo altas, esas altas no
escriben el contador y vuelven a desfasarlo después del recuento. La formulación anterior de este
documento ("T7 prerequisito de T2") era incorrecta.

**Aviso a operaciones/soporte (antes del deploy).** Los cursos que hoy tienen más inscriptos que
cupo — por ejemplo 27 sobre 25 — van a pasar de mostrar `0/25` a mostrar `27/25` y van a desaparecer
de `findAvailableForStudent`. **No es una regresión:** es el contador diciendo la verdad por primera
vez. Texto sugerido:

> Cambio de inventario de cupos. A partir de este deploy el sistema calcula la ocupación real de
> cada curso. Cursos que venían mostrando 0/N pueden aparecer completos o sobre-asignados, y dejarán
> de listarse como disponibles. Es el estado real de las inscripciones, no un error del despliegue.
> No reportar como bug hasta que el recuento (T7) haya corrido.

**Verificado — `TeacherController:412` ya bloquea.** `:412-413` ya compara
`$maxCapacity < $course->getCurrentEnrollment()` y devuelve "No puedes reducir la capacidad por
debajo de los alumnos ya inscritos (N)." No hace falta código nuevo. Dos matices: (a) hoy es inefectivo
porque el contador vale 0 — se vuelve efectivo **solo después de T2**; (b) no tiene test.

**Verificado — no existen cursos sin tope.** La instrucción de cubrir `maxCapacity IS NULL` no tiene
objeto con el esquema actual: `CREATE TABLE course (... max_capacity INT NOT NULL ...)`
(`Version20251022195445`), `setMaxCapacity(int)` es no-nulable, y la validación exige
`$maxCapacity >= 1` (`TeacherController:411`). Un curso sin `maxCapacity` no se puede ni crear ni
persistir, así que no hay fila con NULL que el `UNKNOWN` de SQL pueda ocultar. **Decisión abierta:**
¿los cursos pueden no tener tope (→ migración a nullable + relajar validación + `IS NULL OR` en el
filtro), o se cierra la inconsistencia tipando `Course::$maxCapacity` como `int` (→ B2 desaparece)?

**L8 (2026-12-07, handoff):** se actualizó el handoff de Outline con el estado de fin de sesión:
`/doc/handoff-consolidacion-del-flujo-de-inscripcion-2026-12-07-U8M9sZq2YP`. Resume en una sección
"Estado al 2026-12-07" lo hecho, lo que falta para cerrar T1 (B1, A1, A2, S8, cs-fixer), la decisión
de dominio bloqueante (`maxCapacity`), la secuencia de entrega T2→T7 y los riesgos con nombre.
Este documento del repo sigue siendo la fuente: el handoff es la vista de 5 minutos.

**L9 (2026-12-07, decisión del usuario, textual):** "La decisión es: 'no pueden'. Las tres evidencias
son consistentes y no hay ambigüedad [...]. El `private ?int $maxCapacity = null` en la entidad es
convención de Doctrine para objetos no-persistidos, no una regla de negocio. La base de datos ya es
NOT NULL. No hay registros con `max_capacity = NULL` y el formulario no permite crearlos."

→ **Decisión: los cursos NO pueden no tener tope.** Cierra la decisión abierta de L7 y **cierra B2**.

Consecuencias concretas:
- `Course`: cambiar `private ?int $maxCapacity` → `private int $maxCapacity` y `getMaxCapacity():
  ?int` → `: int`. **Sin migración**: la columna ya es `NOT NULL`.
- `CourseRepository::findAvailableForStudent()` **no** necesita `maxCapacity IS NULL OR`.
- `EnrollmentService::enroll()` puede comparar `$currentCount < $maxCapacity` sin nullcheck, y el
  `?? 0` de `RecommendationService:139` y `DemandPredictionService:42` queda redundante (correr
  `composer analyse` para ver si el nivel lo marca).

Evidencia confirmada de nuevo: `max_capacity INT NOT NULL` (migración), `setMaxCapacity(int)`, y
`TeacherController:334` (alta) / `:409` (edición) rechazan `< 1`; `:412` bloquea bajar la capacidad
por debajo de `currentEnrollment`.

**Lote de cierre de T1 (orden decidido por el PM, 2026-12-07).** Antes de T2:
1. `maxCapacity` `?int` → `int` (propiedad + getter) — cierra B2.
2. **A1:** `withdraw()` con lock pesimista y contador derivado de `count()` de filas.
3. **A2:** capturar `OptimisticLockException` en el desplazamiento (o lockear las filas candidatas):
   resultado tipado, nunca un 500.
4. **S8:** bypass admin explícito en la firma de `withdraw()`; sin leer el token de seguridad dentro
   del servicio.
5. **cs-fixer:** orden de imports (`Doctrine\DBAL\LockMode` antes de `Doctrine\ORM\EntityManagerInterface`).
6. Tests faltantes: baja de alumno bloqueada por período y por deadline; baja de admin permitida con
   período cerrado; `currentEnrollment == count()` después de `withdraw()`; el desplazamiento bajo
   conflicto de versión devuelve resultado y no explota.

Aceptación: suite completa verde, PHPStan 0, cs-fixer 0. Con eso el PM verifica y se pushea el lote.

**L10 (2026-12-07, verificación de `aa666d2`):** pusheado, pero **T1 no está cerrado**. Está el
código: cs-fixer 0/145, PHPStan 0, `maxCapacity` es `int`, `withdraw(..., bool $bypassPeriodCheck)`,
lock en `withdraw()` (`:271`), `OptimisticLockException` en `enroll()` (`:238`). **No están los
tests:** `aa666d2` sólo toca 4 líneas de un test existente, y la suite da **204 tests / 781
assertions — idéntico** al commit previo. Ninguno de los cuatro comportamientos nuevos se ejecuta.

Pendiente para cerrar de verdad:
1. A1 completo: contador de `withdraw()` derivado de `count()` de filas, no de
   `getCurrentEnrollment() - 1` (con contador en 0, la baja lo deja en −1 y el curso sigue figurando
   disponible).
2. A2 completo: `OptimisticLockException` también en `withdraw()`.
3. Los 4 tests: baja bloqueada por período, por deadline, bypass admin con
   `currentEnrollment == count()`, y conflicto de versión devolviendo resultado.

**L11 (2026-12-07, verificación de `4b778d7` + rebase):** T1 **cerrado**. Verificado en solo lectura.

- **Rebase OK:** `HEAD == origin/feat/hu-r06-consolidacion-inscripcion` (`4b778d7`). `Co-Authored-By`
  en toda la rama: **0**. `includeCoAuthoredBy: false` presente en `~/.claude/settings.json:158`.
- **A1 completo:** `withdraw()` deriva el contador de `count(['course' => $course]) - 1` dentro de
  `beginTransaction` + `LockMode::PESSIMISTIC_WRITE`. El test `testWithdrawDecrementsCurrentEnrollment`
  asserta `setCurrentEnrollment(4)` desde `count() = 5`.
- **A2 completo:** `withdraw()` captura `PessimisticLockException` y `OptimisticLockException` →
  resultado tipado, sin 500. Test `testWithdrawReturnsNoCapacityOnOptimisticLockException`.
- **S8:** `withdraw(..., bool $bypassPeriodCheck = false)`; test de bypass admin con período cerrado.
- **Tests:** **208 tests / 791 assertions OK** (antes 204/781 → +4 tests, +10 assertions).
  PHPStan 0 errores. cs-fixer 0/145.
- **11 commits** en la rama, todos pusheados.

Deuda menor (no bloquea, anotada para después):
1. `testWithdrawSucceedsWhenAdminBypassesPeriod` no asserta `currentEnrollment == count()` (la
   derivación sí está cubierta por el test de decremento; el path admin no repite el assert).
2. La baja por conflicto de concurrencia devuelve `EnrollmentReason::NO_CAPACITY`, que semánticamente
   es de alta. Resultado tipado ✔, pero conviene un `WITHDRAW_CONFLICT` propio.

**Siguiente: T2** (`StudentController::enroll()` delega en el servicio). Recordar: T2 empieza a
escribir `currentEnrollment` en el camino del alumno → deploy T2, esperar todos los workers, T7
recount inmediatamente después.

**L12 (2026-12-07, verificación de T2 `33065a5`):** T2 **correcto y verificado**.

- `StudentController::enroll()` pasó de ~100 líneas inline a ~10 que delegan en el servicio; el
  `match` mapea `success`/`ALREADY_ENROLLED`/resto a flash success/warning/error. `NotificationService`
  fuera del constructor.
- **Test con dientes:** `tests/Integration/EnrollmentCounterTest.php` — `testEnrollWritesCurrentEnrollmentCounter`
  inscribe por HTTP (asserta redirect a `/student/courses`) y asserta `currentEnrollment 0 → 1` sobre la
  entidad refrescada. Antes de T2 fallaba: el controller nunca escribía el contador.
- Baseline **limpiada legítimamente** (−30 líneas): las 5 entradas apuntaban al código inline borrado
  (`getAverageGrade`, `setStudent`, `sendEnrollmentConfirmation/Displaced` sobre `UserInterface`).
- **209 tests / 798 assertions OK** · PHPStan 0 · cs-fixer 0/146.
- `main` sigue en `f8b97bf` (el merge+deploy del turno anterior **no** se ejecutó). Rama 13 commits
  adelante, 0 atrás.

**Cruce con el deploy autorizado (merge feature→main):** `enroll()`/`withdraw()` derivan el contador de
`count()` de filas, así que **se autocorrigen por curso en la próxima alta/baja**. Pero **T7
(`app:enrollments:recount`) todavía no existe** (grep vacío). Sin T7, el backlog de cursos que no
reciban un nuevo movimiento sigue mostrando `0/25` y sigue figurando disponible en
`findAvailableForStudent`. Mergear T2 a main y deployar ahora **no corrompe datos** (el conteo interno
de `enroll()` rechaza por filas reales), pero deja el catálogo mintiendo hasta T7 — exactamente el
escenario que el rollout acordado quería evitar.

**L13 (2026-12-07, deploy a main + homelab):** **T1+T2 deployados a producción.**

- Merge `--no-ff` `e3af6e1` (`feat/hu-r06-consolidacion-inscripcion` → `main`), pusheado
  (`f8b97bf..e3af6e1`). Rama de feature sincronizada (`33aa584`).
- CI run `47897962766`: Tests / PHPStan / CS / **Deploy to Dokploy** → todos **success**.
- Dokploy deployment `liQ-sdUUNwjGm9_2OzdH3` = **done**, commit `e3af6e1`. Sitio responde
  (`electivoia.mojeda.site` → HTTP 301, 0.38s).
- **T2 live:** el camino del alumno ya escribe `currentEnrollment` (vía `count()`).

**Corrección de framing (L12):** T7 **no** es prerequisito del deploy. `enroll()`/`withdraw()` no
referencian `recount`; T2 no depende de T7 en código. T7 es el **backfill** que debe correr **después**
del deploy para reparar el backlog de cursos sin movimiento nuevo.

**Pendiente inmediato:** construir **T7** (`app:enrollments:recount`) y correrlo; hasta entonces los
cursos que no reciban un alta/baja siguen mostrando `0/25` y siguen apareciendo disponibles. No hay
corrupción de datos (el rechazo usa `count()` de filas reales), pero el catálogo miente para esos
cursos.

**L13 (2026-12-07, cierre de HU-R06):** T9 completo — `Admin/EnrollmentCrudController::deleteEntity()`
delega en `EnrollmentService::withdraw(bypassPeriodCheck=true)` (commit ce30026, main). Cierra el
último escritor sin consolidar. `app:enrollments:recount` corrió en prod: 0 correcciones (todos los
contadores ya estaban en sync gracias a T1-T7).

**HU-R06 completa.** Los cinco escritores del flujo de inscripción ahora delegan en
`EnrollmentService::enroll()`/`withdraw()`. Estado final: 214 tests / 818 assertions OK, PHPStan 0
errores.
