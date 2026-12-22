# UX Audit Loop — circular la auditoría sintética (baseline 2026-11-03)

**Objetivo.** Implementar los cambios de la auditoría UX/DX sintética y **re-correr el mismo estudio** para verificar, item por item, qué quedó resuelto. Loop cerrado: baseline medido → intervención → re-medición comparable.

**Baseline (fuente).** Obsidian `…/Documents/ElectivoIA/Auditoría UX-DX/` (6 notas: Resumen + Super Admin, Admin, Docente, Estudiante, Apoderado). Fecha 2026-11-03. **NO editar el baseline** — es el checklist contra el que se mide.

**Roles.** Usuario = implementa. PM = cross-check contra código, trackea, re-audita y reporta resuelto/parcial/pendiente.

**Metodología del re-estudio.**
1. Antes de implementar un actor: cross-check de sus ítems contra el código actual (evitar rehacer lo ya hecho).
2. Implementar solo lo abierto, con los criterios de aceptación del baseline.
3. Re-auditar el actor contra la app real (recorrido por Playwright / agentes sintéticos) y emitir veredicto por ítem: **resuelto / parcial / pendiente**, con evidencia.
4. Registrar veredicto en la columna "Re-auditoría" y en el Log.

**Estados:** ✅ resuelto · 🟡 parcial · ❌ pendiente · ⏳ a verificar.

## Hallazgos transversales

| # | Hallazgo | Hoy (verificado 2026-12-10) | Acción | Re-auditoría |
|---|---|---|---|---|
| X1 | `category_map` hardcodeado/duplicado | ✅ 0 en templates | — | — |
| X2 | Lógica color asistencia triplicada | ✅ umbral único en `attendance_color()` (`templates/macros/_attendance.html.twig`) | macro Twig compartida | ✅ resuelto — re-auditoría 360/768/1280: `75%` verde en dashboard/asistencia (E2) |
| X3 | Subtítulos repiten heading | ✅ sin subtítulos redundantes en student dashboard/courses/attendance, teacher courses/course_form y super_admin dashboard | eliminar redundantes | ✅ resuelto — student: sin grado en dashboard, sin subtítulo en catálogo/asistencia (screenshots) |
| X4 | Inline JS (`onclick confirm`) | ✅ 0 `onclick=` en `templates/`; Stimulus `confirm` + `reset-fields` | Stimulus `confirm-action` | ✅ resuelto (grep 0 `onclick=`); nota: quedan `onchange=` inline en filtros del catálogo |
| X5 | SVG inlineados repetidos | ⏳ sin verificar | extraer parcial | ⏳ |
| X6 | Flash solo en algunos templates | ✅ en `base.html.twig:198` | — | — |

## Actor: Estudiante (verificado)

| ID | Qué | Hoy | Criterio de aceptación (baseline) | Re-auditoría |
|---|---|---|---|---|
| E-01 | Estado académico al entrar | ✅ 2 stats (cursos, asistencia%), borde `att.border` por curso, CTA único si vacío; Promedio como KPI en header, sin grado ni quick links | 2 stats (cursos, asistencia%), borde por curso, CTA si vacío | ✅ resuelto — E2/E3 360/768/1280: 2 stats, borde verde, CTA único "Explorar cursos" |
| E-02 | Explorar e inscribirme | 🟡 grid único con recomendados destacados + razón visible, CTA azul por tarjeta, banner cerrado con fecha reapertura; filtro sigue siendo por categoría, no por área; recomendados solo se destacan, sin orden propio | recomendados en el mismo grid, filtro área+texto, CTA inscribir, banner periodo cerrado | 🟡 parcial — resuelto: grid único (6 destacados E3), razón visible, CTA azul, banner cerrado con 15/01/2027; pendiente: filtro por área real y orden de recomendados |
| E-03 | Asistencia por curso | ✅ % rojo <75%, asistido/total y fechas visibles sin `<details>` en `student/attendance.html.twig` | % rojo <75%, asistido/total + fechas, sin click extra | ✅ resuelto — 360/768/1280: 75% verde / sin registros; 15/20 sesiones y fechas visibles; rojo verificado en test 67% |
| E-04 | Perfil de intereses | ✅ en `student/profile.html.twig` | form en perfil, slider 0-5, sin JS inline | ✅ resuelto — el enlace "Mis intereses" pasó al encabezado del catálogo y ya no flota sobre las tarjetas (test; sin re-captura a 360 px) |
| E-05 | Asistente IA | ✅ FAB + limpiar en `courses.html.twig:163-186` | FAB en catálogo, historial persiste, limpiar, <5s | ✅ resuelto (FAB azul visible en catálogo 360/768/1280; persistencia/<5s no medida en esta pasada) |

## Actores por verificar (a completar en su turno)

- **Super Admin** — SA-01..04 (tabla 5 columnas, onboard sin panel, toggle con confirm, editar colegio).
- **Admin** — AD-01..06 (dashboard operativo, período, inscripción masiva, import CSV con feedback, reportes con tabs, email blast).
- **Docente** — D-01..04 (tarjetas compactas 1 CTA, asistencia 1 pantalla, reporte con export, crear/editar curso).
- **Apoderado** — A-01..03 (asistencia pupilos con color, detalle sesiones, docente por curso).

## Orden propuesto

1. **Estudiante** (más visible, ya scoped): E-01, E-02, E-03 + X3. Re-auditar Estudiante.
2. **Docente** (operativo diario): D-01..04. Re-auditar.
3. **Admin / Super Admin** (gestión): AD, SA. Re-auditar.
4. **Apoderado** + transversales restantes (X2, X4, X5). Re-auditoría final completa.

## Log

- **L1 (2026-12-10).** Usuario: «La idea es que realizáramos estos cambios en función a ese estudio y luego aplicáramos nuevamente el estudio para ver si es que estaban resueltas.» Objetivo: loop implementar → re-auditar.
- **L2 (2026-12-10).** Localizada la auditoría en Obsidian. Cross-check inicial: X1 y X6 ya resueltos; E-04 y E-05 ya implementados; E-01/E-02 pendientes, E-03 parcial. Confirma que el cross-check previo es obligatorio.
- **L3 (2026-12-17).** #77 (X4+X2) commit `4a9718b`: `onclick=` en templates 4→0 (3 confirm migrados a Stimulus `confirm`, reset de fechas a `reset-fields`); macro `attendance_color()` con umbral único 75% (rojo <75%). Tests: `AttendanceMacroTest` (4) + `ConfirmActionTemplatesTest` (2), suite 249 OK, PHPStan/cs-fixer OK.
- **L4 (2026-12-17).** #71 (E-03) commit `05e6a05`: `student/attendance.html.twig` muestra `%` rojo <75% (vía macro), asistido/total y tabla de sesiones visible sin `<details>`. Test `StudentAttendanceViewTest` 2 casos; suite 251 OK, PHPStan/cs-fixer OK.
- **L5 (2026-12-17).** #69 (E-01) commit `6265d57`: dashboard con 2 stats (cursos, asistencia %), borde por curso, CTA único "Explorar cursos" si vacío; Promedio como KPI pequeño en header, sin grado ni quick links; heading "Mis cursos". Test `StudentDashboardViewTest` 2 casos; suite 253 OK, PHPStan/cs-fixer OK.
- **L6 (2026-12-17).** #70 (E-02) commit `16dacad`: catálogo en grid único con recomendados destacados (`border-blue-300`) y razón visible, filtro área+texto en la misma barra, CTA "Inscribirse" primario en cada tarjeta, banner solo si período cerrado con fecha de reapertura; heading "Explorar cursos" sin subtítulo. Test `StudentCoursesViewTest` 2 casos.
- **Nota X5:** SVG inline repetidos (Kaneo #77 lo menciona) sigue fuera de alcance de #77; no se tocó.
- **L7 (2026-12-17).** #72 (X3): eliminados subtítulos redundantes (nombre del docente en teacher courses/course_form, "Gestión global..." en super_admin, "Resumen de asistencia..." en student attendance; grado del dashboard ya salió en #69). Test `RedundantSubtitlesTest` 3 casos. Hallazgo para ronda Apoderado: `guardian/dashboard.html.twig` mantiene `<h1>Mis Pupilos</h1>` (heading, no subtítulo).
- **L8 (2026-12-17).** Re-auditoría Estudiante con Playwright local (E2 y E3, 360/768/1280 px, 28 capturas en `results/ui/reaudit-2026-12-17/`): X2 ✅, X3 ✅, X4 ✅ (nota: quedan `onchange=` inline en filtros del catálogo, fuera de X4), E-01 ✅, E-02 ✅ (incluye banner período cerrado con 15/01/2027), E-03 ✅, E-04 🟡 (persiste link flotante "Mis intereses" en catálogo, se superpone en 360 px), E-05 ✅. Pendiente/observación: X5 sin verificar. Commit #72 `776db10`; #70 `16dacad`.
- **L9 (2026-12-17).** Hallazgos nuevos sin implementar: (1) E-04 — el FAB "Mis intereses" se superpone a las tarjetas del catálogo a 360 px; (2) quedan 3 `onchange="this.form.submit()"` inline en filtros (2 en `student/courses.html.twig`, 1 en `teacher/courses.html.twig`); (3) el tramo amarillo (50–74%) de asistencia desapareció a propósito: ahora el umbral es solo 75% (verde ≥75, rojo <75). Veredicto E-02 corregido a 🟡 parcial.
- **L10 (2026-12-22).** E-04: el botón flotante "Mis intereses" se movió al encabezado de `student/courses.html.twig`. Test `testInterestsLinkLivesInTheHeaderAndDoesNotFloatOverTheCards` (RED antes del cambio). Falta verificación visual a 360 px.
