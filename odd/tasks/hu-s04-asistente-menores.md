# HU-S04 · Asistente IA apto para menores

**Objetivo.** Asistente de recomendaciones de electivos seguro para menores: sin entrenamiento con sus datos, y **configurable por entorno** — gratis/local para validar, pago/ZDR para presentar.
**Rama:** `hu-s04-asistente-menores` · **Runner:** `php bin/phpunit` · **Base:** `main` (`74a8404`)

## Specs

- **S1.** Antes de implementar, presentar al usuario dos opciones de modelo con su política de datos y costo mensual estimado, y esperar su elección.
- **S2.** El modelo elegido no entrena ni retiene los mensajes; queda documentado cuál es y su política.
- **S3.** Al modelo solo se envían el primer nombre, el nivel, los intereses, las inscripciones y los cursos disponibles; nunca el RUT ni el nombre completo.
- **S4.** Ante una respuesta vacía o un error, se muestra "El asistente está ocupado. Intenta de nuevo en unos segundos" con un botón de reintento, sin bloquear el envío.
- **S5.** En 20 mensajes de prueba, el 95% responde en menos de 8 segundos.
- **S6.** Los cupos que informa el asistente coinciden con los de la página.
- **S7 (directiva del usuario).** Validar el proyecto con un **modelo gratis**: el producto todavía no se presenta como terminado, corre en un homelab y desde ahí se presentará.
- **S8 (directiva del usuario).** Opción considerada: instalar **Ollama + Gemma 4** (el más chico de todos).

## Decisión (2026-12-10)

- **Modelo de presentación/producción:** **Mistral Small 3.2 24B** vía OpenRouter (`mistralai/mistral-small-3.2-24b-instruct`), **pago + ZDR** (`provider.zdr: true`) + filtro de proveedores que no entrenan. Costo ≈ $0,075/M in · $0,20/M out ⇒ ≈ **$1/mes** a 10k mensajes.
- **Validación ahora (free, nube):** dos opciones por el **mismo cliente OpenAI-compatible** — **NVIDIA NIM** (`https://integrate.api.nvidia.com/v1`, 40 RPM / ~10k req/día) o **OpenRouter free fijo** (`google/gemma-4-26b-a4b-it:free`). NVIDIA gana por techo diario (~10k vs ~50/día). Solo con fixtures: ambos graban/entrenan.
- **Ollama + `gemma4:e2b-it-qat`: DIFERIDO.** El homelab (Mac mini Ubuntu, 4 cores, sin GPU, ~9,7 GB RAM libres, swap en uso) haría inferencia CPU muy lenta (8–20 s/respuesta) y competiría con ~30 contenedores. Se reserva para la historia de privacidad, no para la demo.
- **Regla dura:** datos reales de menores ⇒ solo el camino ZDR/Mistral. Fixtures ⇒ free fijo es aceptable.

## Diseño (el cambio de arquitectura)

Hoy `GeminiChatbotService` tiene **hardcodeados** `const AI_API_URL = 'openrouter.ai/api/v1'` y `const AI_MODEL = 'openrouter/free'`. El tier `openrouter/free` **enruta modelos gratis al azar** y exige permitir entrenamiento/logging ⇒ viola S2 y da calidad/latencia impredecibles.

**Fix:** volver URL, modelo y flags de proveedor **parámetros de entorno**, y reutilizar el mismo cliente OpenAI-compatible (`/chat/completions`) para los tres modos:

| Modo | Base URL | Modelo | Key | ZDR |
|---|---|---|---|---|
| Validación (free) — NVIDIA | `https://integrate.api.nvidia.com/v1` | `nvidia/nemotron-3.5-lightning-30b-a3b` (rápido) o `deepseek-ai/deepseek-v4.1-flash` / `google/gemma-4-31b-it` | sí | solo fixtures (NVIDIA graba/entrena) |
| Validación (free) — OpenRouter | `https://openrouter.ai/api/v1` | `google/gemma-4-26b-a4b-it:free` | sí | solo fixtures (free loguea/entrena) |
| Presentación | `https://openrouter.ai/api/v1` | `mistralai/mistral-small-3.2-24b-instruct` | sí | `provider.zdr: true` |
| Ollama (diferido) | `http://192.168.1.81:11434/v1` | `gemma4:e2b-it-qat` | — (omitir header) | local, N/A |

Parámetros nuevos en `config/services.yaml` + `.env.example`: `AI_API_URL` (default OpenRouter), `AI_MODEL` (sin default peligroso), `AI_API_KEY` (ya existe), `AI_ZDR` (bool).

**Riesgo técnico a validar primero:** el servicio usa *tool calling* (`tools`, `tool_choice`, `TOOL_DECLARATIONS`) + streaming. No todos los endpoints locales manejan *streaming tool calls* igual. Si `gemma4:e2b-it-qat` en Ollama no lo resuelve bien, se valida con el free fijo de OpenRouter y se presenta con Mistral.

## Guard de seguridad (fail-closed) — la separación se enforce, no se recuerda

La frontera **no es el entorno, es el tipo de dato**: cualquier dato real de menores ⇒ Mistral/ZDR, sin importar dónde corra. Free ⇒ solo fixtures sintéticos.

Para que nadie lo rompa por accidente:
- `APP_ENV=prod` (o cualquier entorno con datos reales) ⇒ el servicio **exige** proveedor ZDR: `AI_BASE_URL` = OpenRouter, `AI_ZDR=true`, y `AI_MODEL` **no** termina en `:free`. Si no se cumple, **lanza excepción al arrancar** (fail-closed: no sirve tráfico).
- `APP_ENV=dev`/`test` ⇒ free permitido (fixtures).
- **Secrets separados por entorno:** key NVIDIA solo en dev/local; key Mistral solo en prod. No se comparten.
- Test (T7): prod + modelo `:free` ⇒ excepción; prod + Mistral+ZDR ⇒ OK; dev + NVIDIA ⇒ OK.

## Tasks

| ID | Tarea | Spec | Ruta | Estado |
|---|---|---|---|---|
| T1 | Convertir `AI_API_URL`/`AI_MODEL` en parámetros env + args; omitir `Authorization` si no hay key; agregar `provider.zdr` condicional | S2,S7 | inline | ⏳ |
| T2 | Wiring validación: free fijo OpenRouter `google/gemma-4-26b-a4b-it:free` (con tools); documentar Ollama/e2b como opción diferida | S7 | inline | ⏳ |
| T3 | Wiring presentación: Mistral Small 3.2 + ZDR + filtro no-training; documentar política | S1,S2 | inline | ⏳ |
| T4 | Sanitizar input: solo primer nombre, nivel, intereses, inscripciones, cursos; nunca RUT/nombre completo (+ test del payload) | S3 | inline | ⏳ |
| T5 | Respuesta vacía/error ⇒ mensaje "El asistente está ocupado…" + botón reintento, sin bloquear envío (+ test) | S4 | inline | ⏳ |
| T6 | Latencia: 20 mensajes, 95% < 8 s; cupos IA = página | S5,S6 | inline | ⏳ |
| T7 | **Guard fail-closed**: en prod exige Mistral+ZDR y rechaza `:free` al arrancar; secrets separados por entorno (+ test de los 3 casos) | S2,S7 | inline | ⏳ |
| T8 | Doc final: modelo elegido + política de datos escrito | S1,S2 | inline | ⏳ |

## Log

- **L1 (2026-12-10, verbatim).** «vamos por https://openrouter.ai/es/mistralai/mistral-small-3.2-24b-instruct, pero me gustaria validar el proyecto con un modelo gratis. recuerda que aun no lo presentamos terminado, lo tenemos en un homelab y desde alli lo presentaremos, tambien pense en instalar ollama y gemma4, el mas pequeño de todos»
- **L2 (2026-12-10, evidencia).** `GeminiChatbotService` usa `openrouter.ai` + `openrouter/free` (router aleatorio, tier free con logging/entrenamiento). Precios vivos OpenRouter: Mistral Small 3.2 $0.075/$0.20 por M; Gemini Flash-Lite $0.10/$0.40; gpt-4o-mini $0.15/$0.60. `gemma4:e2b-it-qat` = 4.3 GB, 128k, local. `ai_api_key` ya cableado por env `AI_API_KEY`; faltan URL y modelo como parámetros.
- **L3 (2026-12-10, verbatim).** «free fijo de OpenRouter para validacion y no comprometemos la experiencia de usuario, y Las típicas preguntas por qué va tan lento?» ⇒ validación con free fijo (nube), Ollama diferido. La lentitud del free es de **cola/prioridad del tier**, no del modelo; se mitiga con modelo liviano + streaming + timeout/reintento y, para la demo, Mistral pago.
- **L4 (2026-12-10, chequeo homelab).** `ssh homelab`: Ubuntu 24.04, 4 cores Intel 2ª gen, GPU integrada (sin cómputo), 15 GiB RAM (9,7 libres, swap 2,5 usado), Docker 29.9.1 + Dokploy + ~30 contenedores, puerto 11434 libre, Ollama no instalado. CPU-only ⇒ e2b 8–20 s/respuesta ⇒ descartado para demo.
- **L5 (2026-12-10, NVIDIA).** NIM free (`integrate.api.nvidia.com/v1`, OpenAI-compatible): cuenta Developer + verificación por teléfono; Chile soportado. Límites: 40 RPM, ~10.000 req/día (NVIDIA no publica el diario). Política: graba input/output y puede entrenar ("to improve NVIDIA products and services"). Modelos free: `nvidia/nemotron-3.5-lightning-30b-a3b`, `deepseek-ai/deepseek-v4.1-flash`, `google/gemma-4-31b-it`, `openai/gpt-oss-20b`, `z-ai/glm-5.3-flash`, `mistralai/mistral-large-4-1t-a52b`. Solo prototipado. Claves nuevas a veces dan 404 en chat → usar IDs marcados "Free Endpoint". Solo fixtures.
- **L6 (2026-12-10, verbatim).** «Pero es solamente para validación con el cliente en producción y con datos de niños presentamos la opción de Mistral» ⇒ confirmado: free solo para validación con fixtures; cualquier dato real de menores (prod o demo) ⇒ Mistral/ZDR. Se agrega guard fail-closed (T7) para que la frontera se enforce en código, no en la memoria del operador.
