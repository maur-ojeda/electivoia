# HU-R04 · Alertas de baja inscripción (#17)

Feature branch: `feat/hu-r04-alertas-baja-inscripcion`
Delivery: PR único, merge lo decide el usuario.
Runner: `php bin/phpunit` (PHPUnit 12.4.1).

## Specs

- **S1** — "menos del 30%" es **estricto**: un curso con exactamente 30% de ocupación **no** es baja inscripción.
- **S2** — La alerta considera la **fecha límite de inscripción** (`Course::getEnrollmentDeadline()`). La ventana "1 semana antes del cierre" es **inclusiva**: desde hoy (0 días) hasta 7 días inclusive.
- **S3** — Una fecha límite ya **vencida** no alerta: la inscripción cerró y el aviso ya no es accionable.
- **S4** — Un curso **sin** fecha límite nunca está "a una semana de cerrar", así que nunca alerta por urgencia. Sigue siendo un curso de baja inscripción y sigue apareciendo en el reporte.
- **S5** — El reporte `/admin/reports/low-enrollment` mantiene su comportamiento previo: lista **todos** los cursos activos bajo el umbral del colegio del admin (excluye los llenos, no filtra por fecha), y ahora **marca** los urgentes con su días restantes.
- **S6** — El comando `app:alert-low-enrollment` conserva `--threshold` (0-100, default 30) y suma `--urgent-only` (solo los que cierran dentro de la ventana).
- **S7** — La regla vive en **un solo lugar**: `App\Service\LowEnrollmentAlertService::evaluate()`. El controlador y el comando la consumen; no se reimplementa.
- **S8** — Capacidad 0 se reporta como 0% de ocupación (comportamiento previo del reporte) y cuenta como baja inscripción.

### Fuera de alcance de esta HU

- **Envío real del email**. Está bloqueado por la decisión de proveedor SMTP: hoy producción tiene `MAILER_DSN=smtp://mailpit:1025` y `MESSENGER_TRANSPORT_DSN=sync://`, así que el correo no sale a ningún lado. El aviso in-app y el comando quedan listos para cuando el transporte exista.

## Tasks

| ID | Specs | Ruta | Estado | Evidencia |
|----|-------|------|--------|-----------|
| T1 | S1-S4, S7, S8 | inline | done | `LowEnrollmentAlertServiceTest` 8/8 (RED: clase inexistente) |
| T2 | S5 | inline | done | `AdminReportsTest` 6/6 (nuevo test de la marca "Urgente", verificado con dientes) |
| T3 | S6 | inline | done | `AlertLowEnrollmentCommandTest` 3/3 (verificado con dientes) |
| T4 | todas | inline | done | 179 tests / 686 assertions, PHPStan limpio, cs-fixer 0/135 |

## Log

- **L1** — Pedido del usuario: `ok inicia` (aceptando la propuesta de la respuesta anterior: cerrar la decisión de email o entregar #17 como alerta verificable sin SMTP).
- **L2** — Propuesta aceptada, textual: *"Mi recomendación: cerrar la decisión de email antes de #17, porque #17 sin entrega real de correo es una feature que no se puede verificar. Decime qué proveedor querés usar (o si preferís que #17 salga como alerta in-app en vez de email) y arrancamos por ahí."* El usuario respondió `ok inicia` → se entrega la parte verificable (regla + reporte + comando) sin depender del SMTP.
- **L3** — Decisión de producto fijada en S1: umbral **estricto** (`3/10 = 30%` no alerta).
- **L4** — Decisión de producto fijada en S2/S3/S4: ventana inclusiva 0..7 días, vencida no alerta, sin fecha no alerta por urgencia.
- **L5** — Decisión de implementación: el reporte **no** filtra por fecha (S5). El test de integración existente crea cursos con `deadline = null` y exige que aparezcan; filtrar habría roto comportamiento ya fijado.
- **L6** — Decisión de implementación: el controlador pasó de una query por curso a `getEnrollmentCounts()` (una sola query agregada que ya existía en la clase).
- **L7** — Error propio detectado y corregido: el primer borrador del test unitario usaba `3/10` (30%) en `testUnderThirtyPercentInsideTheWindowAlerts` esperando `below_threshold = true`, contradiciendo S1. Se cambió a `2/10` (20%).
- **L8** — Verificación de dientes del test del comando: se neutralizó el filtro `--urgent-only` y el test falló (`A low course closing in 30 days is not urgent and must be filtered out.`), luego se restauró. Sin esto el test no probaba la opción nueva.
- **L9** — Verificación de dientes del test de la página: se quitó el badge "Urgente" de la plantilla y el test falló (`Only the course closing within the window may be flagged as urgent.`), luego se restauró.
- **L10** — El seed nunca setea `enrollmentDeadline`, así que en una base limpia solo los cursos creados por el test pueden ser urgentes. Eso permite asertar `substr_count($body, 'Urgente') === 1` sin fragilidad.
- **L11** — Resultado final: 179 tests / 686 assertions (antes 167/640), PHPStan `[OK] No errors`, php-cs-fixer 0/135, baseline sin cambios en 45 entradas, sin `@phpstan-ignore`.

`Risk: item 3 (contrato que otros consumen: la salida del comando y la página del reporte) y item 6 (regla con fecha límite sin test previo). Ambos cubiertos: `--threshold` se conserva, el reporte mantiene su listado y hay tests unitarios + de integración.`
