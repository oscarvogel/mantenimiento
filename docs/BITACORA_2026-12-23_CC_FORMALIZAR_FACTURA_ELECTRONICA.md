# Bitácora — Cuenta corriente: formalizar con factura electrónica vinculada (#662)

**Fecha:** 23/12/2026
**Rama:** `feat/cc-formalizar-con-factura-electronica`
**Contexto:** `CustomerAccounts` (Domain / Application / Infrastructure) y pantalla `frontend/src/pages/operations/TripCommercialClosingPage.vue`.

## Qué se hizo

- La cola `/viajes/cierre-comercial` consulta `comprobantes_venta_viajes` y `comprobantes_venta` cuando existen (chequeo cacheado). Si un tramo está vinculado a un comprobante `AUTORIZADO`, no anulado y con número, cada fila incluye `comprobante` con los datos ya mapeados a Cuenta corriente.
- `GetCommercialClosingQueue` completa `comprobante.importe_sugerido` con la regla de aplicación de la parte proporcional.
- La UI ofrece «Formalizar con factura electrónica», prellena el formulario existente, muestra el aviso del comprobante y envía `comprobante_id` como campo oculto solo mientras la modalidad sea `FACTURA_EMITIDA`.
- `FormalizeLegCharge` revalida en servidor el `comprobante_id` dentro de la transacción antes de crear el cargo; `CustomerAccounts::formalize` parsea el campo opcional y `Services::formalizeLegCharge` cablea el nuevo adaptador.

## Decisiones

- **Parte proporcional del total:** con varios tramos vinculados al mismo comprobante, el importe sugerido es `round(imp_total * importe_facturado_tramo / suma_importe_facturado_del_comprobante, 2)` (half-up). Con un solo tramo coincide con `imp_total`. El operador puede editar el importe antes de confirmar. Si los netos no son positivos, el caso borde usa `imp_total`.
- **Revalidación en servidor con `comprobante_id`:** el servidor no confía en los datos precargados: verifica que el vínculo siga `AUTORIZADO`, no anulado y con número, y que modalidad, tipo, número de documento, fecha, moneda y cotización coincidan. Cualquier diferencia rechaza sin crear cargo ni auditoría.
- **Tramos sin vínculo:** mantienen exactamente el circuito manual actual con memo/factura/cierre; no se ofrece la opción con factura electrónica si falta tipo o moneda mapeable, número, total positivo o cotización en moneda no ARS.
- **Mapeo compartido:** `AuthorizedInvoiceMapping` concentra el mapeo y validación usados por el read model y por `CodeIgniterLegAuthorizedInvoiceLookup` para evitar divergencias. No se modificó el esquema ni los permisos de #530.
- **Sin cobertura agéntica nueva:** esta tarea no agrega capacidades al agente.

## Archivos tocados

Nuevos:

- `app/Application/CustomerAccounts/LegAuthorizedInvoice.php`
- `app/Application/CustomerAccounts/Port/LegAuthorizedInvoiceLookup.php`
- `app/Infrastructure/CustomerAccounts/AuthorizedInvoiceMapping.php`
- `app/Infrastructure/CustomerAccounts/CodeIgniterLegAuthorizedInvoiceLookup.php`
- `docs/BITACORA_2026-12-23_CC_FORMALIZAR_FACTURA_ELECTRONICA.md`

Modificados:

- `app/Infrastructure/CustomerAccounts/CodeIgniterCustomerAccountReadModel.php`
- `app/Application/CustomerAccounts/GetCommercialClosingQueue.php`
- `app/Application/CustomerAccounts/FormalizeLegCharge.php`
- `app/Application/CustomerAccounts/FormalizeLegChargeCommand.php`
- `app/Controllers/CustomerAccounts.php`
- `app/Config/Services.php`
- `frontend/src/pages/operations/TripCommercialClosingPage.vue`
- `frontend/tests/operations/CustomerAccounts.test.js`
- `tests/database/CustomerAccountsIntegrationTest.php`
- `tests/database/CustomerAccountsMultimonedaIntegrationTest.php`
- `tests/database/CustomerLegForecastIntegrationTest.php`
- `tests/database/CustomerReceiptsIntegrationTest.php`
- `docs/CUENTA_CORRIENTE_CLIENTES.md`
- `docs/CONTRATOS_ENTRE_CONTEXTOS.md`
- `assets/dashboard` (bundles regenerados por `npm run build`)

## Bugs encontrados durante la implementación

- No se encontró un bug funcional preexistente en producción.
- El esquema espejo de la prueba de integración no tenía `comprobantes_venta` ni `comprobantes_venta_viajes`; se agregaron con los tipos reales y la clave única (`empresa_id`, `tramo_id`), incluidas en la lista de `DROP` de MySQL.
- `verify:build-sync` compara cambios no staged por diseño; para verificarlo se dejaron temporalmente los bundles en el índice y se volvió a desestagiar después, sin commit.
- **Defecto preexistente del arnés MySQL** (encontrado al validar #662 contra MariaDB real): el schema espejo de pruebas declaraba `viajes_operativos` sin la clave única `(empresa_id, id)` que exige la FK compuesta de `cliente_cc_previstos_excepciones` (`CreateCustomerLegForecasts`, #589). En SQLite pasaba; en MariaDB fallaba con `errno: 150 "Foreign key constraint is incorrectly formed"` antes de cualquier test. Se agregó la clave única en `CustomerAccountsIntegrationTest`, `CustomerAccountsMultimonedaIntegrationTest`, `CustomerLegForecastIntegrationTest` y `CustomerReceiptsIntegrationTest`. No afecta el esquema de producción ni la aplicación.

## Tests ejecutados y resultado real

- `php -l` sobre todos los archivos PHP tocados: sin errores de sintaxis.
- PHPUnit enfocado por WSL (`CustomerAccountsIntegrationTest`, `CustomerAccountsMultimonedaIntegrationTest`, `CustomerAccountsHttpTest`, `CustomerAccountsMultimonedaHttpTest`): **54 tests, 247 aserciones, OK** (1 test omitido por entorno, ya existente: prueba de concurrencia MySQL).
- Frontend `npx vitest run tests/operations/CustomerAccounts.test.js`: **23 tests pasaron** (incluye los nuevos casos de botón, prellenado, aviso, importe proporcional y retiro del hidden al cambiar modalidad).
- `npm run build` desde `frontend/`: OK; regeneró `assets/dashboard`.
- `npm run verify:build-sync` desde `frontend/`: `BUILD_SYNC=OK` (con bundles staged temporalmente para que el script no interpretara el cambio como drift no staged); no aparecieron archivos de `assets/dashboard` modificados solo por CRLF.
- **MariaDB real** (contenedor temporal aislado `mariadb:11` en WSL, puerto 33907, base `cc662`, borrado al terminar; `CUSTOMER_ACCOUNTS_MYSQL=127.0.0.1:root:cc662:cc662 php -d mysqli.default_port=33907 ...`, después del fix de fixture): `CustomerAccountsIntegrationTest` + `CustomerAccountsMultimonedaIntegrationTest` → **46 tests, 216 aserciones, OK** (incluye la prueba de concurrencia real que en SQLite queda omitida). Antes del fix de fixture ambos archivos fallaban en `setUp` con errno 150.
- Re-ejecución local en SQLite tras el fix de fixture (`CustomerAccountsIntegrationTest`, `CustomerAccountsMultimonedaIntegrationTest`, `CustomerLegForecastIntegrationTest`, `CustomerReceiptsIntegrationTest`, `CustomerAccountsHttpTest`, `CustomerAccountsMultimonedaHttpTest`): **99 tests, 441 aserciones, OK** (1 omitido preexistente de concurrencia MySQL).

## Pendientes

- No se hizo commit ni push por indicación de la tarea.
- No hay migraciones ni cambios de datos en esta entrega.
- Queda fuera de alcance la formalización automática sin confirmación y cualquier ampliación del alcance de #530; tampoco se agregaron capacidades al agente.
