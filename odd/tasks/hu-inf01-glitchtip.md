# HU-INF01 — Reporte de errores a GlitchTip

Branch: `feat/observabilidad-glitchtip` · Delivery: ask-on-risk · Runner: `php bin/phpunit`

## Specs

S1 (GlitchTip MCP — operativo, no código): el usuario pide incorporar el MCP de
GlitchTip, que ya corre en la instancia propia. Textual: *"veo que tenemos muchos
problemas incorporemos https://glitchtip.com/documentation/mcp ya lo tenemos
corriendo en https://glitchtip.mojeda.site/"*. Requiere `GLITCHTIP_ENABLE_MCP=True`
en el servidor: hoy `GET/POST /mcp` devuelve 404. Fuera del repo: lo opera el
usuario en Dokploy.

S2 (SDK): la aplicación reporta errores a GlitchTip usando el DSN del proyecto
ElectivoIA entregado por el usuario. Verificación end-to-end: un evento emitido
por la app aparece en el proyecto.

S3 (seguridad del deploy): sin `SENTRY_DSN` en el entorno la app arranca y no
envía eventos. El bundle declara `dsn` opcional y, sin variable, el SDK no envía
nada (`Configuration.php:48-50`). Esto permite no commitear la llave y no romper
dev/test.

S4 (política de ruido): se excluyen los mismos códigos que el pipeline de logs ya
declara ruido en `config/packages/monolog.yaml` (`excluded_http_codes: [404, 405]`).
No se agregan exclusiones que el proyecto no haya declarado.

S5 (PII): `send_default_pii` explícito en `false`. La aplicación maneja datos de
alumnos menores de edad; no se envía IP, cookies ni cuerpo de request.

## Tasks

| ID | Spec | Ruta | Estado | Commit |
| -- | ---- | ---- | ------ | ------ |
| T1 | S2, S3, S4, S5 | inline | done | 94e8943 |
| T2 | S2 | inline | done | 94e8943 |
| T3 | S1 | fuera del repo | blocked | — |

## Log

L1 (2026-11-30, textual): "ya tengo la llave de resend. para glitchtip necesitas
algo Más?" + DSN del proyecto: `https://<key>@glitchtip.mojeda.site/2`.

L2 (2026-11-30): el recipe de `sentry/sentry-symfony` fue ignorado por composer
(conflicto de versiones del recipe), así que bundle y yaml se hacen a mano.

L3 (2026-11-30): DSN verificado contra el store API con un POST manual →
`HTTP 200 {"event_id": "aaaa..."}`. El proyecto acepta eventos antes de tocar código.

L4 (2026-11-30): RED del test de wiring: 4 tests, 3 errores (`sentry.client.options`
inexistente) + 1 falla (sin `ErrorListener`). GREEN tras registrar el bundle y
escribir `config/packages/sentry.yaml`: 4 tests / 8 assertions.

L5 (2026-11-30): verificación end-to-end con el cliente de la propia app:
`SENTRY_DSN=... bin/console sentry:test` → evento `57470552a2074468b9d68e646162efca`.
Consultado con la API de GlitchTip (org `agenciasur`, proyecto `electivoia`):
aparece como `ELECTIVOIA-2`. Los dos eventos de sondeo quedaron en estado
`resolved` (`PUT /api/0/issues/{id}/`; el path anidado por proyecto devuelve 404).

L6 (2026-11-30): riesgo de deploy comprobado. `cache:warmup --env=prod --no-debug`
termina `[OK]` (exit 0) **sin** `SENTRY_DSN` y **con** un DSN falso, y
`sentry.client.options` existe en el contenedor de prod en ambos casos. Un deploy
sin la variable degrada observabilidad, no el arranque.

L7 (2026-11-30): suite completa 183 tests / 694 assertions (base `main`: 179/686;
los 2 tests del filtro por grado viven en la rama `fix/course-grade-filter-dql`).
PHPStan sin errores, php-cs-fixer 0/136, `phpstan-baseline.neon` sin cambios.
Risk: item 5 (dependencias de producción).

L8 (2026-11-30, pendiente del usuario): falta `SENTRY_DSN` en Dokploy y
`GLITCHTIP_ENABLE_MCP=True` en el contenedor de GlitchTip (hoy `/mcp` → 404) para
cerrar S1.


L9 (2026-12-04): rebase sobre `main` `9506b3b` (que ya trae `symfony/resend-mailer`)
para publicar la rama. Conflictos en `.env` (se conservan ambos bloques) y
`composer.lock` (se tomó el de `main` y se agregó sentry con
`composer update sentry/sentry-symfony --with-dependencies`); `composer.json` y
`symfony.lock` auto-mergearon y el lock final contiene resend v7.3.3 y
sentry-symfony 5.17.0. Verificación: 188 tests / 713 assertions, PHPStan sin
errores, php-cs-fixer 0/138. `SENTRY_DSN` ya está cargado en Dokploy; al mergear y
desplegar, S1 queda cerrada de verdad (el evento de prueba ya se validó en local
con `ELECTIVOIA-2`).
