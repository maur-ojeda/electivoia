# HU-INF02 — Entrega real de email con Resend

Branch: `feat/email-resend` · Delivery: ask-on-risk · Runner: `php bin/phpunit`

## Specs

S1 (remitente): todo email que sale de la aplicación lleva `From` en el dominio
verificado en Resend, `electivoia.mojeda.site`. Resend rechaza cualquier remitente
de un dominio que no esté verificado en la cuenta. El valor vive en un solo lugar
(`mailer_from` / `MAILER_FROM`), con fallback `noreply@electivoia.mojeda.site`.

S2 (magic link — lookup): el formulario pide el RUT como lo escribe la gente
(`12.345.678-9`) y la columna guarda el valor normalizado (`12345678-9`), así que
el controller normaliza la entrada con `AppUserProvider::normalizeRut()` — el
mismo normalizador que usa el login por contraseña.

S3 (magic link — silencio): un fallo al enviar no se traga. Se registra `error`
con la excepción y el visitante sigue viendo "enviado", para no revelar si el RUT
existe.

S4 (transporte): el email se envía en el mismo request (`sync`). El deploy es una
aplicación de Dokploy que construye la imagen del Dockerfile y corre solo
`frankenphp run` (`.github/workflows/ci.yml:167-192`); `compose.prod.yaml`, con su
worker `messenger`, es herencia de la era Coolify y no corre. Rutear el correo a
`async` (doctrine) dejaría cada mensaje en `messenger_messages` sin worker que lo
drene.

S5 (seguridad): la API key de Resend no se versiona. `MAILER_DSN` real vive en
Dokploy; `.env.production` conserva `null://null`.

S6 (build): `ext-curl` está declarado en el Dockerfile. Sin él, `HttpClient`
lanza y `HttpTransport` atrapa la excepción → evento perdido en silencio.

## Tasks

| ID | Spec | Ruta | Estado | Commit |
| -- | ---- | ---- | ------ | ------ |
| T1 | S1, S5 | inline | done | — |
| T2 | S2 | inline | done | — |
| T3 | S3 | inline | done | — |
| T4 | S4, S6 | inline | done | — |
| T5 | S1 (entrega real) | inline | done | — |

## Log

L1 (2026-12-01, reconstruido — el texto literal del pedido no está disponible en
esta sesión): cerrar la entrega real de email con Resend sobre
`electivoia.mojeda.site`. El magic link es la única vía de acceso de la mayoría de
los usuarios y en producción no enviaba nada.

L2 (2026-12-01): dominio verificado en Resend (region `sa-east-1`, domain id
`31a500d1-95c9-472c-b910-22f6e9689dab`). Bridge `symfony/resend-mailer:7.3.*`
instalado → v7.3.3. El DSN es `resend+api://API_KEY@default`: la key va en la parte
*user* (`vendor/symfony/resend-mailer/Transport/ResendTransportFactory.php:28`).

L3 (2026-12-01): el bug del `From` es de clase, no de un email.
`Message::getPreparedHeaders()` lanza `An email must have a "From" or a "Sender"
header.` antes de tocar la red; `MagicLinkController` construía el mensaje sin
`->from()` y su `catch (\Throwable)` vacío convertía el fallo en un no-op. Se
corrige con `->from($this->mailerFrom)` (igual que `NotificationService`) y un
`envelope.sender` global como red de seguridad para correo futuro.

L4 (2026-12-01): trampa verificada. `envelope.sender: '%mailer_from%'` **no
funciona**: el parámetro resuelve a la cadena literal
`%env(default:default_mailer_from:MAILER_FROM)%`, el config layer intenta
resolverla como un parámetro llamado `env(default:...)`, no existe, y el valor
queda en `null`; `EnvelopeListener` entonces no hace nada, en silencio. Con el
literal funcionaba y con `%mailer_from%` no, mismo test. La forma correcta es el
`%env()` directo en el nodo. Verificado: con el `env()` y **sin** el `->from()`
explícito el test sigue verde, o sea el mecanismo global funciona por sí solo.

L5 (2026-12-01): el test del magic link no podía usar
`assertEmailCount`/`MessageLoggerListener`. `Mailer::send()` despacha el evento con
`queued=true` cuando hay bus y otra vez desde el transporte, y `MessageLoggerListener`
implementa `ResetInterface`: `KernelBrowser` resetea los servicios después de cada
request, así que el listener siempre está vacío cuando el test mira. Se lee el
collector `mailer` del profiler (`$client->enableProfiler()`).

L6 (2026-12-01): RED→GREEN con dientes de las dos reglas.
- RUT formateado: RED `actual size 0 matches expected size 1`; quitando
  `normalizeRut()` vuelve a fallar.
- Remitente: RED `An email must have a "From" or a "Sender" header.`; quitando
  `->from()` vuelve a fallar con el mismo mensaje.

L7 (2026-12-01): suite completa 188 tests / 713 assertions. PHPStan sin errores.
php-cs-fixer 0/138. `phpstan-baseline.neon` sin cambios.
Risk: item 5 (dependencia de producción nueva: `symfony/resend-mailer`).

L8 (2026-12-01): entrega real comprobada, no simulada. `MAILER_DSN` real +
`delivered@resend.dev` → message id `01a2319a-a5d3-7272-a647-fdacb306e0a2`.
Consultado en la API de Resend: `last_event: delivered`, `from:
noreply@electivoia.mojeda.site`.

L9 (2026-12-01, pendiente del usuario): falta `MAILER_DSN` en Dokploy. Sin esa
variable producción sigue en `null://null` y no sale ningún email.

L10 (2026-12-01): el deploy **no** usa `compose.prod.yaml`.
`.github/workflows/ci.yml:167-192` dispara una aplicación de Dokploy
(`applicationId`), que construye la imagen del Dockerfile y corre solo
`frankenphp run`; el servicio `messenger` del compose es herencia de Coolify.
Kaneo #24 (cerrado) registra producción con `MESSENGER_TRANSPORT_DSN=sync://` y
`MAILER_DSN=smtp://mailpit:1025`, mientras el `.env` versionado dice
`doctrine://default?auto_setup=0`: los datos se contradicen y no se pueden
verificar desde el repo. No cambia la decisión: con `SendEmailMessage: sync`
explícito el correo sale en el request en ambos escenarios, y el problema real
—sin proveedor de entrega— lo resuelve Resend.

L11 (2026-12-02): el merge de `feat/email-resend` (`9506b3b`) disparó el deploy
`4CHfy1vRQBeDJNDoHlXtr` y producción quedó con 500 en toda ruta que instancie el
mailer: `/magic-login`, `/student/*` y `/super-admin*`. `/login`, `/admin/*`
(EasyAdmin) y `/teacher/courses` seguían en 200. El log del contenedor da
`InvalidArgumentException: The mailer DSN must contain a scheme.`
(`vendor/symfony/mailer/Transport/Dsn.php:38`): `MAILER_DSN` en Dokploy no tiene
esquema. No es regresión del código: `StudentController` y `SuperAdminController`
ya inyectaban `NotificationService` (mailer) desde sprint-3, así que el DSN
inválido ya rompía esas páginas antes del merge; el merge solo sumó
`/magic-login` al alcance. Fragilidad real: el mailer se construye eager en el
constructor del controller, así que una variable de entorno mal formada derriba
páginas que no envían correo. Fix operativo: `MAILER_DSN=smtp://192.168.1.81:1025`
y redeploy. Pendiente evaluar: no bloquear la app entera por un DSN inválido
(transporte lazy o guard en arranque).

L12 (2026-12-02): causa raíz confirmada y producción restablecida. El valor real
en Dokploy era `MAILER_DSN=MAILER_DSN=smtp://192.168.1.81:1025`: la clave
duplicada dentro del valor hacía que `parse_url()` no encontrara esquema. Se
corrigió la variable y se disparó el deploy manual `T64P5-3NhW9ptklkqKsgL`
(done). Verificado en producción: `/magic-login` 200; `/student/courses` 200
autenticado como alumno `26926162-5`; correo `Tu enlace de acceso a ElectivoIA`
entregado desde producción a `relleno.31500122@electivoia.test` y visible en
Mailpit (14:31:56); el link del correo responde 302 → `/student/courses` 200 con
sesión válida. Kaneo #40 pasa a Done con esta evidencia. Alcance: producción
entrega por Mailpit (sink LAN, aceptado para demo); para buzones externos falta
`MAILER_DSN=resend+api://KEY@default` y `MAILER_FROM` en el dominio verificado.
Deuda abierta: un DSN de mailer mal formado no debería tumbar la app entera (el
mailer se construye eager en el constructor del controller).

L13 (2026-12-04): este documento se publica junto con la rama
`fix/course-grade-filter-dql` (rebasada sobre `main` `9506b3b`) para no disparar
un deploy por documentación sola. Verificación de la rama: 184 tests / 711
assertions, PHPStan sin errores, php-cs-fixer 0/137.

L14 (2026-12-07): deuda abierta cerrada. Un `MAILER_DSN` mal formado derribaba
las páginas que sólo inyectaban el mailer, porque el transporte se construye al
instanciarse y ahí se parsea el DSN. `App\Mailer\LazyMailer` implementa
`MailerInterface` y resuelve `mailer.mailer` desde un service locator recién en
`send()`; `config/services.yaml` redefine el alias `MailerInterface` para que la
inyección nunca construya el transporte. RED→GREEN con dientes: con el DSN roto
`/magic-login` devolvía 500 (`The mailer DSN must contain a scheme.`), con el
alias vuelve a 200; quitando el alias el test falla otra vez. Un DSN inválido
ahora sólo rompe el envío, que el caller registra en el log (S3), y no la página.
Verificación: 190 tests / 715 assertions, PHPStan sin errores, php-cs-fixer
0/140, `cache:warmup --env=prod` con DSN roto termina OK.
