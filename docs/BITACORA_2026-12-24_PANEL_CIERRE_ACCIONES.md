# Bitácora — Acciones directas en la guía «Qué falta para cerrar el viaje»

**Fecha:** 24/12/2026
**Rama:** `feat/panel-cierre-acciones`
**Contexto:** presentación de Viajes (`frontend/src/pages/operations/components/TripClosingPanel.vue`). Sin cambios de dominio, aplicación, permisos, rutas ni base de datos.

## Problema y pedido

Al abrir el cierre de un viaje finalizado, la guía «Qué falta para cerrar el viaje» listaba los pasos pendientes como texto plano, sin ningún botón que llevara directo a la opción del sistema para continuar el trabajo (facturar, formalizar, marcar pagado, cargar el cliente). El pedido fue agregar esa acción directa por pendiente.

## Qué se hizo

Cada pendiente de la guía ahora muestra su acción al lado del texto, reutilizando las mismas acciones, reglas y permisos que el resto del panel (no se duplica lógica):

- **Facturación** (`sin_facturar`, `parcial`, `en_proceso`):
  - Si hay tramos facturables y el usuario puede emitir, botón/enlace **«Facturar»** (o «Facturar N tramos») que lleva directo al emisor `facturacion/emitir` con `viaje`, los `tramos[]` del primer cliente facturable y `volver` al panel. Respeta la regla de un cliente por comprobante con `puedeSeleccionarAhora` / `puedeSeleccionarTramo` de `facturacionViaje.js`.
  - Si no hay tramos facturables pero hay un comprobante en proceso de ARCA, enlace **«Ver comprobante»** a la ficha del comprobante.
  - Si el viaje puede emitir pero ningún tramo está seleccionable, enlace **«Revisar los tramos»** al detalle del viaje (`#viaje-tramos`).
  - Sin permiso de emisión no se muestra acción (la sección 1 ya explica la restricción).
- **Cuenta corriente — tramos pendientes de formalizar:** botón **«Formalizar»** que abre `FormalizeLegDialog` para el primer tramo pendiente con `puede_formalizar`, igual que la sección 2. Si no hay permiso (`canFormalize` o `puede_formalizar`) no se muestra botón.
- **Cuenta corriente — tramos sin cliente:** enlace **«Cargar cliente»** al detalle del viaje (`#viaje-tramos`) si el usuario puede operar viajes y hay `detailHref`.
- **Liquidación del chofer:**
  - Si está disponible y el usuario puede pagarla, botón **«Marcar pagado»** que abre `TripSettlementPaymentModal` en modo pago, igual que la sección 3.
  - Si no se puede calcular, enlace **«Revisar liquidación»** al detalle del viaje (`#viaje-liquidacion`).
  - Si está disponible pero el usuario no tiene permiso para marcarla, no se muestra acción.

Detalles de implementación:

- `pendientes` ahora devuelve `{ key, text, action }`, con `action = { label, href | run, testid, tone }`.
- Se agregó `detailWithSection()` para anclar una sección del detalle del viaje (`detailHref + '#viaje-tramos' | '#viaje-liquidacion'`).
- `TripOperationsDetailPage.vue` ahora procesa el hash al montarse (`nextTick(() => jumpTo(hashTarget))`): la pantalla se renderiza con Vue y el navegador no salta solo al ancla, así que los enlaces «Revisar los tramos», «Cargar cliente» y «Revisar liquidación» aterrizan en la sección pedida.
- Estilos compactos con `primaryButtonSm` / `secondaryButtonSm` de `helpers.js` (primario para continuar la tarea: Facturar, Formalizar, Marcar pagado; secundario para consulta/derivación: Ver comprobante, Revisar, Cargar cliente).
- Cada fila de la guía tiene `data-testid="closing-pending-{key}"` y la acción `data-testid="closing-pending-action-{key}"`.
- `openFormalize` y `openSettlement` se movieron antes de `pendientes` para que las acciones las usen en el mismo orden de definición.

## Archivos tocados

- `frontend/src/pages/operations/components/TripClosingPanel.vue`
- `frontend/src/pages/operations/TripOperationsDetailPage.vue`
- `frontend/tests/operations/TripClosingPanel.test.js`
- `frontend/tests/operations/TripOperationsDetailPage.test.js`
- `docs/BITACORA_2026-12-24_PANEL_CIERRE_ACCIONES.md`
- `assets/dashboard` (bundles regenerados por `npm run build`: chunk principal `main-BpfEGKQy.js`)

Sin migraciones, sin cambios de backend y sin nuevas capacidades del agente.

## Tests ejecutados y resultado real

- `npx vitest run tests/operations/TripClosingPanel.test.js`: **17 tests, 17 passed** (10 existentes + 7 nuevos: facturar tramos del mismo cliente con vuelta al panel, facturar solo el primer cliente facturable, enlace al comprobante en proceso de ARCA, formalizar desde la guía, sin botón de formalizar sin permiso, enlace de tramo sin cliente al viaje, marcar pagado desde la guía).
- `npx vitest run tests/operations/TripClosingPanel.test.js tests/operations/TripOperationsIndexPage.test.js tests/operations/TripSettlementPaymentModal.test.js`: **46 tests, 46 passed** en 3 archivos.
- `npx vitest run tests/operations/TripOperationsDetailPage.test.js tests/operations/TripClosingPanel.test.js`: **71 tests, 71 passed** (54 del detalle, incluido el nuevo de salto por hash, y 17 del panel).
- `npm run build` desde `frontend/`: OK (`ENCODING_QA=OK mode=build`).
- `npm run verify:build-sync` (con `assets/dashboard` staged temporalmente y luego desestagiado): `BUILD_SYNC=OK los bundles versionados coinciden con el source`.

## Pendientes

- Deploy a staging (`fasa_189`) y verificación E2E autenticada con un viaje nuevo (creado en staging para el recorrido completo de cierre: facturar, formalizar, pagar liquidación y comprobar los botones de la guía).
- Deploy a producción (Ferozo) requiere aprobación explícita del usuario.
