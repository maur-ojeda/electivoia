# Simplificación y cierre de huecos UI/UX

Fecha: 2026-12-16 · Rama: `hu-s06-zona-horaria`

## Alcance

- Una instalación por colegio (app + base de datos propias).
- Sin bundle, sin SQLFilter, sin RLS. El código de tenancy actual se mantiene y no se amplía.
- UI/UX: solo ítems del baseline del 2026-11-03 (ver `ux-audit-loop.md`). Lo nuevo que aparezca se anota, no se implementa.

## Fase 0 — Simplificar (sin código productivo)

| ID | Tarea | Listo cuando |
|----|-------|--------------|
| P0-1 | Actualizar `docs/adr/ADR-003-why-multitenancy.md`: una instalación por colegio; revisar al acercarse a 10 | ADR refleja la decisión y su costo |
| P0-2 | Checklist de alta de colegio: deploy, base, variables, migraciones, School, admin, backup | Se levanta una instalación limpia siguiéndolo |
| P0-3 | Integrar la rama `hu-s06-zona-horaria` a `main` (despliega a prod: confirmar antes) | CI verde y deploy verificado |

## Fase 1 — Estudiante

Antes de cada fase: cruzar los ítems contra el código actual. El último cruce es del 2026-12-10.

| ID | Tarea | Listo cuando |
|----|-------|--------------|
| E-01 | Dashboard: cursos, % asistencia, borde por curso | CTA visible si no hay cursos |
| E-02 | Recomendados y catálogo en un solo grid | Filtro por área y texto, aviso de período cerrado |
| E-03 | % de asistencia por curso | Rojo bajo 75%, con asistido/total y fechas |
| X3 | Quitar subtítulos redundantes | Ninguno repite el encabezado |

## Fase 2 — Docente

| ID | Tarea |
|----|-------|
| D-01..04 | Tarjetas con un CTA, asistencia en una pantalla, reporte exportable, crear/editar curso |

## Fase 3 — Admin y Super Admin

| ID | Tarea |
|----|-------|
| AD-01..06 | Dashboard, período, inscripción masiva, import CSV con feedback, reportes, email blast |
| SA-01..04 | Con una instalación por colegio, revisar cuáles siguen teniendo sentido antes de implementar |

## Fase 4 — Apoderado y transversales

| ID | Tarea |
|----|-------|
| A-01..03 | Asistencia con color, detalle de sesiones, docente por curso |
| X2, X4, X5 | Macro de color de asistencia, quitar JS inline, parcial para SVG repetidos |

## Cierre de cada fase

Re-auditar el actor con Playwright y marcar cada ítem como resuelto, parcial o pendiente en `ux-audit-loop.md`. No se abre la fase siguiente antes.
