# Bitácora — Sugerencias desde las guías relacionadas del chat

**Fecha:** 19/12/2026
**Pedido:** Oscar — tras desplegar #687, los botones de abajo no cambiaban en su caso real: preguntas solo-guía («¿cómo registro un neumático?», «¿cómo emito una factura?») seguían mostrando los chips genéricos del briefing.
**PR:** [#688](https://github.com/oscarvogel/mantenimiento/pull/688) (merge `437ad19e`, feat `61e9fe41`)
**Alcance:** chatbot (Application + wiring). Sin frontend nuevo, sin migraciones, sin cambios de permisos.

## Causa

La derivación de #687 cubría equipos y listados; para turnos de solo guía (`consultar_guia_de_uso`) devolvía `[]` y la UI volvía a los chips del briefing.

## Cambio

`FollowUpSuggestions` ahora también deriva chips desde las **guías relacionadas** de la guía consultada: toma `related_keys` del resultado y los nombra con los títulos del catálogo real (frases en infinitivo → chip «¿Cómo …?»). El `ProcessMessageHandler` recibe el `UsageGuideCatalog` por el composition root (`Services::processMessage`) y cachea el mapa clave→título. Claves desconocidas, auto-relaciones y títulos vacíos se ignoran; sin derivación, `[]` (fallback al briefing, como antes). Prioridad: equipo resuelto > guías relacionadas > ejes genéricos.

## Tests

4 casos nuevos en `FollowUpSuggestionsTest` (neumáticos→colocación, facturación→consultar comprobantes, prioridad de guía sobre eje genérico, clave desconocida/auto-relación). Suite focalizada PHP en verde (22 tests); CI del PR en verde. Sin cambios de frontend en esta tanda (el mecanismo de chips de #687 ya estaba desplegado).

## Despliegue y verificación

- **Staging** (`fasa_189_ts` / Coolify, PAT temporal revocado): `main@437ad19e`, contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261220T011614` healthy; `guideChips`, el uso en el handler y el catálogo en `Services` presentes en el contenedor; `/login` 200, `/.env` `/app` 403.
- **Producción:** solo 3 PHP por `deploy-assets-quirurgico.py` (respaldo `.deploy/assets-20261219-222756-437ad19e/`): `FollowUpSuggestions.php`, `ProcessMessageHandler.php` y `Services.php`, los tres subidos y verificados por hash; 0 bundles (sin cambios de frontend). Gates: `/login` 200, `/.env` `/app` 403, 24 bundles HTTP 200.
- **Pendiente:** confirmación visual autenticada — tras «¿cómo registro un neumático?» el chip debería pasar a «¿Cómo colocar, extraer un neumático y enviarlo a gomería?» (Ctrl+F5).

## Rollback

Archivos previos respaldados en `.deploy/assets-20261219-222756-437ad19e/archivos/` del worktree `mantenimiento-main`.
