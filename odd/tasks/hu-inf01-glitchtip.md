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
| T1 | S2, S3, S4, S5 | inline | pending | — |
| T2 | S2 | inline | pending | — |

## Log

L1 (2026-11-30, textual): "ya tengo la llave de resend. para glitchtip necesitas
algo Más?" + DSN del proyecto: `https://<key>@glitchtip.mojeda.site/2`.

L2 (2026-11-30): el recipe de `sentry/sentry-symfony` fue ignorado por composer
(conflicto de versiones del recipe), así que bundle y yaml se hacen a mano.

L3 (2026-11-30): DSN verificado contra el store API con un POST manual →
`HTTP 200 {"event_id": "aaaa..."}`. El proyecto acepta eventos antes de tocar código.
