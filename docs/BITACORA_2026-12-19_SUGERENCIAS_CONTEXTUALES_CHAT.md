# Bitácora — Sugerencias rápidas adaptadas al último turno del chat

**Fecha:** 19/12/2026
**Pedido:** Oscar — los botones de abajo («Mostrame lo crítico», «Ver vencimientos pendientes», …) no se adaptaban a la conversación: tras resolver un equipo en el contexto del pago al chofer seguían ofreciendo preventivos genéricos del briefing inicial.
**PR:** [#687](https://github.com/oscarvogel/mantenimiento/pull/687) (merge `d12d5cba`, feat `0d54dc23`)
**Alcance:** chatbot (Application + SSE/JSON + widget). Sin migraciones, sin cambios de permisos ni de lógica de negocio: los chips solo envían texto como un mensaje más del usuario.

## Cambio

- Nuevo `App\Application\Chatbot\Support\FollowUpSuggestions` (puro y determinístico): deriva hasta 3 chips de las herramientas de lectura del turno.
  - Equipo resuelto (`buscar_equipo` exacto o `consultar_equipo`): «Ver planes de {equipo}», «Órdenes de trabajo de {equipo}», «Última lectura de {equipo}», omitiendo lo que el turno ya consultó.
  - `listar_equipos_por_estado_plan`: «Cruzar con las órdenes de trabajo abiertas», «Mostrame lo crítico».
  - OT (`listar_ordenes_trabajo` / `consultar_orden_trabajo`): «Ver vencimientos pendientes», «Mostrame lo crítico».
  - Prioridades/alertas/salud: «Ver mantenimientos preventivos pendientes», «Revisar las OT que requieren atención».
  - Sin derivación clara (p. ej. solo guías): lista vacía y la UI conserva los chips del briefing.
- `MessageProcessedResult` lleva el campo `suggestions`; lo calculan el camino principal y `finishDeterministic`.
- Transporte: evento SSE `suggestions` (nuevo `StreamingResponse::sendSuggestions`) y clave `suggestions` en el JSON de `mensajes`.
- Frontend: `chatSse.js` parsea el evento; `ChatWidget.vue` muestra los chips del turno sobre los del briefing, los resetea al iniciar/restaurar conversación y vuelve al briefing cuando un turno no aporta sugerencias.

## Tests

- `tests/unit/Application/Chatbot/FollowUpSuggestionsTest.php` (7 casos: equipo resuelto, sin repetir lo consultado, búsqueda sin match exacto, ejes por herramienta, fallos ignorados).
- `ChatWidget.sse.test.js`: evento `suggestions`. `ChatWidget.test.js`: los chips del turno reemplazan a los del briefing.
- Suites focalizadas en verde (PHP 24 tests con `ProcessMessageHandlerTest`, frontend 18 tests) y CI del PR en verde; `BUILD_SYNC=OK`.

## Despliegue y verificación

- **Staging** (`fasa_189_ts` / Coolify): el primer intento (`cqe2eci5…`) **falló** durante el build (el log se cortó en el paso de `apt`, sin error de código; host con recursos suficientes) y el contenedor anterior siguió sano. Reintento (`3byf9214…`) terminado: `main@d12d5cba`, contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261220T005732` healthy; clase y uso presentes en el contenedor, chunk del widget con el evento `suggestions`, `/login` 200 y privados 403, sin errores de log nuevos. PAT temporal revocado.
- **Producción:** assets + 5 PHP por `deploy-assets-quirurgico.py` (respaldo `.deploy/assets-20261219-220908-d12d5cba/`): 10 bundles nuevos, 5 PHP subidos y verificados, manifest último, huérfanos borrados. Gates: `/login` 200, `/.env` 403, `chatbot-Dm4qt0Ye.js` 200 con SHA-256 idéntico al commiteado (`77687de7…`) y bundle viejo 404.
- **Pendiente:** confirmación visual autenticada (que tras resolver un equipo los chips pasen a «Ver planes de …», etc.).

## Rollback

Manifest y archivos respaldados en `.deploy/assets-20261219-220908-d12d5cba/` del worktree `mantenimiento-main`; procedimiento de rollback en el encabezado de `deploy-assets-quirurgico.py`.
