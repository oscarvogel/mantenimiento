# Bitácora — Panel «Cierre del viaje» en el listado de Viajes operativos

**Fecha:** 23/12/2026
**Rama:** `feat/panel-cierre-viaje`
**Contexto:** `Trips` (Application / Infrastructure / Presentation), `CustomerAccounts` (dominio compartido y read model), `Facturacion` (retorno desde el emisor), `frontend/src/pages/operations/` y `frontend/src/pages/facturacion/`.

## Problema y pedido

Cerrar un viaje finalizado obligaba a saltar entre tres pantallas (cola de cierre comercial, emisión de factura y pago de liquidación del chofer), y el sistema no indicaba desde la lista de Viajes operativos qué le faltaba a cada viaje. El pedido fue un **panel «Cierre del viaje»** que, desde cada fila de un viaje `FINALIZADO`, permita ver y resolver en el mismo lugar los pasos de cierre con una guía clara.

## Qué se hizo

- **Endpoint de lectura del panel:** `GET /viajes/operativos/{id}/cierre` (`OperationalTrips::closingSummary`), JSON, protegido con `auth` + `viajes.ver`, y ruta declarada antes de `viajes/operativos/(:num)` para que no la capture el detalle.
- **Caso de uso `GetTripClosingSummary`:** reusa `GetOperationalTrip` (no duplica la carga del viaje ni el estado de facturación) y proyecta un payload liviano: viaje (`numero`, `estado`, sucursal, fechas, tractor, acoplados, choferes), tramos del recorrido con su facturación y su estado comercial, estado del conjunto de facturación, estado de la cuenta corriente por tramo, y el estado de la liquidación del chofer. No expone márgenes, costos ni totales sensibles.
- **Contrato entre contextos `TripClosingAccountState`** (`Application/Trips/Port`) con adaptador `CustomerAccountsTripClosingAccountState` sobre `CustomerAccountReadModel::tripLegs()`, nuevo método del read model de cuenta corriente que reutiliza el mismo `SELECT` de la cola de cierre con el filtro `AND v.id = ?`, ordenado por recorrido (`viaje_tramos.orden`, `id`).
- **Regla compartida del importe sugerido:** `Domain\CustomerAccounts\InvoiceChargeShare::suggested()` extraída del cálculo proporcional que antes vivía en `GetCommercialClosingQueue`; ahora la usan tanto la cola como el panel.
- **Permisos en el panel:** el estado comercial solo se consulta si el actor no es Superadministrador y tiene `clientes.cc.ver`; `puede_formalizar` exige además `clientes.cc.formalizar` (y solo aplica a tramos `PENDIENTE`). Sin ese permiso la sección de cuenta corriente muestra el aviso correspondiente en vez de datos inventados.
- **Liquidación del chofer:** el panel muestra si está pagada (con acción de anular), pendiente (con acción de pagar, reutilizando `TripSettlementPaymentModal`) o no disponible, explicando el motivo (múltiples choferes, falta de porcentaje, tramos sin importes).
- **Facturación desde el panel:** permite seleccionar tramos facturables (respetando un cliente por comprobante, las mismas reglas de `facturacionViaje.js`) y abre el emisor `mantenimiento/facturacion/emitir` con los tramos elegidos; cada comprobante emitido queda enlazado de vuelta al panel.
- **Facturación de un solo tramo:** link directo por tramo («Facturar este tramo») que también vuelve al panel.
- **Retorno seguro al panel (`volver`):** whitelist centralizada en `App\Presentation\TripClosingReturn::sanitize()` — solo acepta rutas que empiecen con `/viajes/operativos` con query permitida, rechazando dominios externos, el detalle `/viajes/operativos/{id}`, fragmentos y el prefijo `/mantenimiento/...`. La usan `OperationalTrips`, `CustomerAccounts` y `FacturacionComprobantes`. Al volver, cada acción regresa a `/viajes/operativos?...&cierre={id}`, y el listado **auto-abre** el panel de ese viaje limpiando el parámetro con `history.replaceState`.
- **UI del panel:** `TripClosingPanel.vue` como overlay fixed sin `Teleport`, con estados de carga/error y reintento, cabecera con número de viaje, badge de estado, recorrido primero→último, tractor y choferes, guía de pasos pendientes («El viaje está cerrado» cuando no falta nada), secciones de Facturación, Cuenta corriente y Liquidación, y acceso al detalle del viaje. Se monta desde `TripOperationsIndexPage.vue` con un botón «Cierre del viaje» visible solo en viajes `FINALIZADO`.
- **Regreso desde el emisor de facturas:** `ComprobanteFormPage.vue` usa el `back` que envía el servidor en el heading y en el banner de prefijado del viaje.
- **Componentes reutilizados:** se extrajo `FormalizeLegDialog.vue` (usado por la cola comercial y por el panel) y `cierreComercial.js` (formateo y estimación de importes), sin duplicar lógica entre pantallas; `TripSettlementPaymentModal.vue` ganó la prop `returnTo` para volver al panel.

## Decisiones

- **Una sola lógica de negocio:** el panel no replica reglas; reutiliza `GetOperationalTrip`, `GetCommercialClosingQueue` (vía read model), `InvoiceChargeShare`, `FormalizeLegCharge`, el pago/anulación de liquidación y el emisor de facturas existentes.
- **Sin nuevas capacidades del agente ni escrituras nuevas:** el panel es lectura + apertura de acciones existentes; no se agregó tool agentic, no se tocaron permisos ni migraciones, ni el esquema.
- **Payload sin información sensible:** sin márgenes, costos ni totales del viaje; solo lo necesario para decidir el próximo paso de cierre.
- **El estado de cuenta corriente es opt-in por permiso:** si no hay `clientes.cc.ver`, el caso de uso ni siquiera llama al contrato entre contextos (`TripClosingAccountState`), y el frontend muestra un aviso claro.
- **`returnTo` relativo en el listado:** el servidor devuelve `returnTo` sin el parámetro `cierre`; el frontend agrega `cierre={id}` al construir `volver`, y la whitelist del servidor acepta la query permitida (`A-Za-z0-9_=&%+.-~`). Así el retorno funciona aunque el listado tenga filtros u orden activos.

## Archivos tocados

Nuevos (backend):

- `app/Domain/CustomerAccounts/InvoiceChargeShare.php`
- `app/Application/CustomerAccounts/Port/CustomerAccountReadModel.php` (método `tripLegs`)
- `app/Application/Trips/Port/TripClosingAccountState.php`
- `app/Infrastructure/Trips/CustomerAccountsTripClosingAccountState.php`
- `app/Application/Trips/GetTripClosingSummary.php`
- `app/Presentation/TripClosingReturn.php`

Modificados (backend):

- `app/Application/CustomerAccounts/GetCommercialClosingQueue.php`
- `app/Infrastructure/CustomerAccounts/CodeIgniterCustomerAccountReadModel.php`
- `app/Controllers/OperationalTrips.php`
- `app/Controllers/CustomerAccounts.php`
- `app/Controllers/FacturacionComprobantes.php`
- `app/Config/Routes.php`
- `app/Config/Services.php`

Nuevos (frontend):

- `frontend/src/pages/operations/cierreComercial.js`
- `frontend/src/pages/operations/components/FormalizeLegDialog.vue`
- `frontend/src/pages/operations/components/TripClosingPanel.vue`

Modificados (frontend):

- `frontend/src/pages/operations/TripCommercialClosingPage.vue`
- `frontend/src/pages/operations/components/TripSettlementPaymentModal.vue`
- `frontend/src/pages/operations/TripOperationsIndexPage.vue`
- `frontend/src/pages/facturacion/ComprobanteFormPage.vue`

Tests:

- `tests/unit/Domain/CustomerAccounts/InvoiceChargeShareTest.php` (nuevo, 3 tests)
- `tests/unit/Application/Trips/GetTripClosingSummaryTest.php` (nuevo, 6 tests)
- `tests/unit/Presentation/TripClosingReturnTest.php` (nuevo, 2 tests)
- `tests/feature/OperationalTripsHttpTest.php` (wiring del servicio, anónimo redirige, regex de ruta con `viajes.ver`)
- `tests/feature/FacturacionComprobantesHttpTest.php` (`volver` válido devuelve `back`; externos/detalle/`/mantenimiento/...` se ignoran)
- `tests/database/CustomerAccountsIntegrationTest.php` (2 tests de `tripLegs`: orden del recorrido, estados, comprobante, anulados, viaje en curso, sucursal, otra empresa)
- `frontend/tests/operations/TripClosingPanel.test.js` (nuevo, 10 tests)
- `frontend/tests/operations/TripOperationsIndexPage.test.js` (+4 tests: botón solo en `FINALIZADO`, abrir/fetch, auto-apertura `?cierre=` limpiando la URL, cerrar)
- `frontend/tests/operations/TripSettlementPaymentModal.test.js` (+2 tests de `returnTo` y hidden `volver`)

Docs y build:

- `docs/CONTRATOS_ENTRE_CONTEXTOS.md` (fila nueva en el registro y sección 4.23 con la firma y el alcance de `TripClosingAccountState`)
- `docs/BITACORA_2026-12-23_PANEL_CIERRE_VIAJE.md`
- `assets/dashboard` (bundles regenerados por `npm run build`)

## Bugs encontrados durante la implementación

- No se encontró un defecto funcional preexistente en producción.
- En el entorno de pruebas: un archivo nuevo de test PHP quedó con BOM UTF-8 y PHP fallaba con `strict_types declaration must be the very first statement`. Se eliminó el BOM; no está versionado y no afecta al repo.
- En los tests del caso de uso, la combinación de arrays con `+` no sobrescribía claves existentes (`comprobante => null`, `estado_comercial => PENDIENTE`); se corrigió con `array_replace` en el fixture del test.
- En la suite completa de vitest aparece un error no manejado intermitente y **ajeno a esta entrega**: `ReferenceError: window is not defined` en `QuickReadingsPage.vue:90` (`submitSearch` con un timer que dispara después del teardown del test en `QuickReadingsPage.test.js`). Aislado, ese archivo pasa 12/12; bajo la corrida completa el timer queda colgado. Se deja anotado como pendiente de estabilizar el test, no se tocó ese archivo.

## Tests ejecutados y resultado real

- `php -l` sobre todos los PHP tocados: sin errores de sintaxis.
- PHPUnit enfocado por WSL (`InvoiceChargeShareTest`, `GetTripClosingSummaryTest`, `TripClosingReturnTest`, `OperationalTripsHttpTest`, `CustomerAccountsHttpTest`, `FacturacionComprobantesHttpTest`): **84 tests, 546 aserciones, OK**.
- `RouteResolutionTest` + `tests/unit/Application/Trips` + `tests/unit/Application/CustomerAccounts`: **359 tests, 1731 aserciones, OK**.
- `CustomerAccountsIntegrationTest` en SQLite: **22 tests, 122 aserciones, OK**.
- **MariaDB real** (contenedor temporal aislado `mariadb:11` en WSL, puerto 33907, base `cc662`, borrado al terminar; `CUSTOMER_ACCOUNTS_MYSQL=127.0.0.1:root:cc662:cc662 php -d mysqli.default_port=33907 ...`): `CustomerAccountsIntegrationTest` → **22 tests, 122 aserciones, OK**.
- Frontend enfocado (`TripClosingPanel`, `TripOperationsIndexPage`, `TripSettlementPaymentModal`, `CustomerAccounts`): **62 tests, OK** en 4 archivos.
- Suite completa de vitest (`npx vitest run`): **149 archivos, 1107 tests en verde**; exit code 1 solo por el error no manejado preexistente de `QuickReadingsPage.test.js` descrito arriba (ese archivo pasa aislado 12/12).
- `npm run build` desde `frontend/`: OK (`ENCODING_QA=OK mode=build`); regeneró `assets/dashboard` (chunk principal nuevo `main-Kj2iGJ98.js`, CSS `main-CBCeXW0C.css`).
- `npm run verify:build-sync` desde `frontend/`: `BUILD_SYNC=OK los bundles versionados coinciden con el source` (con `assets/dashboard` staged temporalmente y luego desestagiado, sin commit).

## Pendientes

- No se hizo commit, push, PR ni deploy: la entrega queda en la rama `feat/panel-cierre-viaje` a la espera de revisión y de la aprobación explícita del usuario para mergear y desplegar a producción (Ferozo).
- Estabilizar el test `QuickReadingsPage.test.js` (limpiar el timer de búsqueda en `onUnmounted` o esperar su disparo en el test) para que la suite completa de vitest termine con exit code 0.
- No hay migraciones ni cambios de datos en esta entrega.
- Queda fuera de alcance agregar nuevas capacidades agentic de escritura; el panel usa solo acciones existentes.
