# Bitácora 9/12/2026 — Gomería sobre órdenes de trabajo

**Contexto:** Neumáticos y gomería (agente 13) + Ejecución de mantenimiento (agente 7).
**Origen:** `TAREA.md`, especificación §5.12 y §6.11, `docs/CONTRATOS_ENTRE_CONTEXTOS.md` §4.5.
**Alcance de esta entrega:** apertura de la OT de gomería. El cierre y el resultado (reparado,
recapado, vulcanizado) quedan para la siguiente.

---

## 1. Qué se hizo

Desde la ficha del neumático, el operador lo envía a gomería en un solo paso:

1. Si está colocado, se extrae con su lectura de km del equipo (origen `NEUMATICO`).
2. El neumático pasa a `EN_REPARACION` con el motivo en su bitácora.
3. WorkOrders abre una OT normal con origen `GOMERIA`, tipo de servicio Gomería, el equipo de la
   extracción y el km de ingreso.
4. Se registra el vínculo en `orden_neumaticos`.

Todo ocurre en la transacción de `SendNeumaticToGomeria`: si la OT no se abre, tampoco quedan la
extracción, la lectura ni el cambio de estado.

## 2. Decisiones tomadas

| Tema | Decisión | Motivo |
|---|---|---|
| Vínculo OT-neumático | Tabla nueva `orden_neumaticos`, propiedad de WorkOrders | No contamina `ordenes_trabajo` con una relación opcional y conserva el dueño del ciclo de vida de la orden. |
| Tipo de servicio | `tipos_servicio.codigo = 'GOMERIA'`, global (`empresa_id` NULL) | El catálogo tiene `codigo` único en todo el sistema; la migración es idempotente. |
| Estado inicial de la OT | Se crea en `BORRADOR` y el caso de uso la emite (`EMITIDA`) | Mismo patrón que la OT preventiva: la orden nace lista para que el taller la inicie. |
| Fecha de la OT | La fecha informada en el envío, no el reloj del servidor | El operador puede registrar un envío de hoy o de una planilla atrasada; la OT debe quedar en esa fecha. |
| Neumático ya extraído | La OT va al último equipo y usa `km_extraccion` | Es el único dato real disponible; no se inventa una lectura nueva. |
| Nunca colocado | Error humano, sin persistir nada | Sin equipo no hay historial al que asignar la orden. |
| Sucursal de la OT | La resuelve WorkOrders desde `equipos.sucursal_id`; la sucursal del comando no decide | El listado y el historial del equipo filtran por su sucursal; el neumático puede haberse movido a un depósito de otra sucursal. |
| Extracción compartida | `NeumaticDetachment` usado por `RemoveNeumatic` y por el envío | La lógica de extracción + lectura no se duplica. |
| Contrato entre contextos | `GomeriaOrderLauncher::launch(ActorContext, comando): GomeriaOrderResult` | El actor no se mete en el DTO y el llamador recibe id y número para el mensaje de éxito. |

## 3. Migraciones

- `2026-12-09-100000_CreateOrdenNeumaticos`: `empresa_id`, `orden_id`, `neumatico_id`, `motivo`,
  `created_at`, `created_by`; único `(orden_id, neumatico_id)`, índice `(empresa_id, neumatico_id)`
  y FKs `RESTRICT` (empresa, orden, neumático; `created_by` con `SET NULL`).
- `2026-12-09-100100_SeedTipoServicioGomeria`: inserta el tipo si falta; `down()` borra solo si
  ninguna OT, plan, tarea o material del servicio lo referencia.

## 4. Pruebas agregadas

- `tests/unit/Domain/WorkOrders/WorkOrderTest.php`: factory `createGomeria` (origen, prioridad
  MEDIA, diagnóstico, estado inicial, motivo obligatorio, referencias inválidas).
- `tests/unit/Application/WorkOrders/WorkOrderUseCasesTest.php`: `OpenGomeriaWorkOrder` (OT emitida,
  vínculo, tipo faltante, empresa, sucursal y permiso), sucursal tomada del equipo aunque difiera
  de la del neumático y equipo de otra empresa o inexistente.
- `tests/unit/Application/Neumaticos/SendNeumaticToGomeriaTest.php`: colocado, ya extraído, nunca
  colocado, transición inválida, rollback por fallo de la OT, motivo vacío, fecha futura, empresa
  fuera de scope, sin permiso, equipo que no controla km y doble envío.
- `tests/database/Neumaticos/GomeriaWorkOrderPersistenceTest.php`: seed, adaptadores de vínculo,
  launcher e historial contra las migraciones reales.
- `tests/database/Neumaticos/GomeriaWorkOrderRollbackTest.php`: caso de uso con adaptadores reales
  sobre una base real; camino feliz (extracción, lectura `NEUMATICO`, estado y OT) y rollback
  cuando falta el tipo de servicio o falla la escritura dentro de la transacción de la OT.
- `tests/feature/NeumaticGomeriaHttpTest.php`: POST autenticado con `neumaticos.operar` y mensaje
  con el número de OT, usuario con solo `neumaticos.ver` denegado y neumático de otra empresa no
  encontrado sin cambios.
- `frontend/src/pages/operations/TireDetailPage.test.js`: formulario habilitado, extraído sin km,
  bloqueo con motivo, listado de OTs y vista de solo lectura.

## 5. Riesgos y pendientes

- El cierre de la OT y el resultado de la reparación no están implementados: hoy la OT queda
  emitida y el neumático en `EN_REPARACION`. Es el siguiente paso natural.
- No se informa proveedor/taller en la apertura (fuera de alcance).
- Un equipo tipo Máquina (no controla km) sigue fallando en Medición; la regla no se cambió y el
  error se muestra al usuario.
- `PreventiveNeumaticEventPublisher` sigue sin adaptador: esta entrega no publica eventos.
