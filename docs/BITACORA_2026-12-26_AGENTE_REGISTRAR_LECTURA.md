# Bitácora 2026-12-26 — Agente: registrar lectura (LEC-01, primera escritura confirmable)

**Rama:** `feat/chatbot-registrar-lectura`. **Contextos:** Interfaz agéntica (17) y Medición (4). **Issues:** #114 y #10 (parcial).

## Alcance implementado

La etapa 1 agregó la capacidad confirmable `registrar_lectura` (`RegisterReadingCapability`), su definición separada (`AgentWriteCapabilities`) y las pruebas unitarias/integración de la capacidad. La etapa 2 integró el orquestador:

- `ProcessMessageHandler` acepta un puerto opcional `AgentWriteProposer`. Sin él (interruptor apagado), el comportamiento de solo lectura no cambia.
- Las llamadas del modelo a `registrar_lectura` nunca pasan por `executeRead` ni por `ToolExecutor`: solo crean una propuesta persistida en el servidor.
- Los argumentos del modelo se validan estrictamente y se resuelven con `RegisterReadingCapability::resolveArguments()` antes de `propose()`. La sucursal la deriva el servidor desde el equipo y el alcance del actor (`CodeIgniterAgentWriteProposer`); nunca viene del modelo ni del cliente.
- Al crear la propuesta se corta el ciclo con el texto fijo **«Revisá los datos y confirmá para guardar la lectura.»** y se devuelve en `pendingToolCalls`; no se vuelve a consultar al modelo.
- Máximo una propuesta por turno. Si el modelo pide registrar más de una lectura, no se crea ninguna y se responde que las cargue de a una.
- Errores de validación o dominio no crean propuesta y responden el mensaje útil. Un equipo inexistente o no autorizado (404 de la capacidad) se traduce a **«No encontré ese equipo entre los que podés usar.»**, sin revelar si existe. Los errores inesperados no exponen detalles.
- El mensaje `tool` persistido no contiene `confirmation_id`.
- El atajo determinista de consulta (`tryHandleExplicitMeasurementLookup`) se conserva para preguntas como «¿Cuántos km tiene el AB589ZB?» o «¿Cuántos km registra el AB589ZB?» y sus seguimientos elípticos. Una pregunta con cuánto/cuántos/cuál/qué nunca se toma como pedido de carga. Con la acción disponible para el actor, los pedidos de carga («registrá/registrar», «cargá/cargale», «anotá/anotale», «poné/ponele», «actualizá», «el AB589ZB tiene 189234 km», incluidos verbos con pronombre como «registrame», «cargámelo» o «actualizale», con o sin tilde) llegan al modelo. Si el pedido anterior del usuario era una carga, su seguimiento («AB589ZB», «189234 km», «son 189234 km») también llega al modelo; una pregunta explícita posterior sigue usando el atajo. Con el interruptor apagado, todo sigue como antes.
- El prompt de sistema de solo lectura se reemplaza únicamente cuando la acción está disponible para el actor: puede proponer lecturas, nunca afirmar que guardó, resolver primero el equipo con `buscar_equipo`, preguntar ante varias coincidencias y ante duda entre km u horas. Incluye la fecha actual para interpretar «ayer».
- Al confirmar con éxito, `ConfirmationService` agrega un mensaje `assistant` con el `summary` a la conversación dentro de la misma transacción. Reconfirmar el mismo identificador devuelve el resultado guardado sin duplicar la lectura ni el mensaje; un fallo de auditoría revierte también el mensaje.
- `RegisterReadingCapability::resultSummary()` omite «No quedaron planes vencidos.» cuando `preventive.evaluated` es 0.

## Contrato e interruptor

- **Capacidad:** `registrar_lectura`, versión `1`, permiso `lecturas.cargar`, tipo `write`, confirmación obligatoria. Vive en el registro separado `AgentWriteCapabilities`; `StaticToolRegistry`, `ReadToolPolicy`, `ReadCapabilitySelector` y `ReadCapabilityManifest` quedan intactos (13 lecturas).
- **Interruptor:** `ai.agentWritesEnabled`, **`false` por defecto** en `.env.example`. Apagado: la herramienta no se ofrece al modelo, el orquestador no recibe el puerto de propuesta, el atajo y el prompt conservan el comportamiento actual, y `Services::chatConfirmation` queda sin capacidades, de modo que una propuesta previa tampoco se puede ejecutar.
- **Propuesta:** `ConfirmationService::propose()` persiste argumentos canónicos (`equipment_id`, `recorded_at`, km/horas opcionales), hash de argumentos, hash de la vista previa determinista, actor, empresa, sucursal, conversación, versión, permiso, vencimiento e idempotencia. La vista previa incluye equipo, lectura actual, lectura nueva, diferencia, fecha y advertencias (incluido salto kilométrico implausible).
- **Confirmación:** `POST /mantenimiento/chatbot/confirmar` con `confirmation_id` opaco de 64 hex y `action` `confirm`/`cancel`/`correct`. Respuestas previstas: 403 sin permiso, 404 propuesta inexistente/ajena/equipo no disponible, 409 propuesta vencida/cancelada/equipo modificado o sucursal cambiada, 422 entrada inválida. El cliente nunca envía nombre de herramienta ni argumentos definitivos.
- **Historial:** el `summary` confirmado queda como mensaje `assistant` en `mensajes` y se muestra al recargar; el modelo lo ve en el turno siguiente. Los mensajes `tool` de propuesta se guardan con estado `PENDIENTE` seguro, sin `confirmation_id` y con los argumentos tal como los envió el modelo (`equipment_id`, `kilometers`, `hours`, `date`); a `propose()` siguen yendo los canónicos con `recorded_at`.
- **Ubicación:** `app/Application/Chatbot/Confirmation/RegisterReadingCapability.php`, `app/Application/Chatbot/Port/AgentWriteProposer.php`, `app/Infrastructure/Chatbot/Confirmation/CodeIgniterAgentWriteProposer.php`, `app/Infrastructure/Chatbot/Tools/AgentWriteCapabilities.php`, `app/Application/Chatbot/Handler/ProcessMessageHandler.php`, `app/Application/Chatbot/Confirmation/ConfirmationService.php` y `app/Config/Services.php`.

## Evidencia de pruebas

- Suite PHPUnit completa — 4033 pruebas, 0 fallos, 55 omitidas (base: 3991, con las mismas omitidas).
- `tests/unit/Application/Chatbot` — 113 pruebas, 1482 aserciones, en verde.
- `tests/integration/Chatbot` — 23 pruebas, 186 aserciones, 1 omitida (concurrencia MariaDB preexistente), en verde.
- `tests/feature/ChatbotRegisterReadingHttpTest.php` — 5 pruebas, 51 aserciones, en verde (proponer/confirmar/replay, 403, 404, 409, equipo inexistente o no autorizado sin revelar existencia).
- `tests/feature/ChatbotSecurityHttpTest.php` — 14 pruebas, 70 aserciones, en verde.
- Las pruebas de integración con SQLite replican los tipos reales (`equipos.estado` es `VARCHAR`). La paridad entre `RegisterReadingAndReevaluate` y el agente verifica iguales valores, equipo, avisos y planes.

## Pendientes

- Validar en MariaDB real (desde cero y sobre esquema existente), concurrencia InnoDB, rollback y la prueba de confirmaciones solapadas con `CHATBOT_TEST_DB`. **No está validado en MariaDB todavía.**
- Validar en el stack aislado de staging `fasa_189` (HTTP real, widget en escritorio y móvil, auditoría e historial). **No se declaró cerrada la validación en staging ni se desplegó.**
- Mantener `ai.agentWritesEnabled=false` en todos los entornos hasta completar esas validaciones y la aprobación correspondiente.
- El resto de las escrituras (correcciones, lotes, solicitudes, OT, fotos y voz) sigue fuera de alcance y con las reglas P0 vigentes.
- La bóveda compartida no se tocó en esta tarea.
