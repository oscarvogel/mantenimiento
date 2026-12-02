# Bitácora — Deuda comercial prevista por tramo (#589)

**Fecha:** 02/12/2026 · **Issue:** [#589](https://github.com/oscarvogel/mantenimiento/issues/589)
**Rama:** `feat/589-deuda-prevista` (base `main` @ `e56344e9`) · **Contexto:** Cuenta corriente de clientes, con un puerto nuevo en Viajes.

## 1. Decisiones de Oscar (02/12/2026)

| Pregunta | Decisión |
| --- | --- |
| ¿El previsto mueve el saldo? | **Sí, sin asientos.** Saldo del cliente = formalizado + previsto, con desglose. El previsto no entra al libro (opción B; la A, con asientos y contraasientos por cada edición, se descartó por el ruido). |
| ¿Se imputan cobros al previsto? | **No.** El cobro anticipado queda a favor del cliente, descuenta del saldo total y se imputa al formalizar. |
| Política de reconocimiento | **Una sola:** al asignar cliente y flete al tramo. Sin configuración por cliente. |
| Excepción por viaje | La autoriza quien tiene `clientes.cc.formalizar`, con motivo. |

En una primera versión el previsto se mostraba aparte del saldo; Oscar aclaró que lo pedido es
que el saldo ya refleje lo cargado en el tramo, y se corrigió el mismo día.

Esto se aparta del plan de `docs/INTEGRACION_588_589_536.md` §6 (previsto como cargo con asiento
y ajuste `AJUSTE_PREVISTO`). Con el previsto fuera del libro no hay contraasientos por cada
edición del viaje, ni imputaciones que puedan quedar huérfanas.

## 2. Qué se implementó

| Capa | Pieza |
| --- | --- |
| Dominio | `LegForecast` (importes en centavos, cotización en millonésimas), `ForecastEligibility` (cuándo un tramo prevé deuda y por qué no), `ForecastChange` |
| Aplicación | `LegForecastReconciler` (vuelve a leer el tramo y decide: crear, reemplazar, cancelar o nada), `ExceptTripFromForecast` (exceptuar y levantar) |
| Puertos | `LegForecastRepository` (cuenta corriente), `TripCommercialForecast` (Viajes) |
| Infraestructura | `CodeIgniterLegForecastRepository`, `CustomerAccountsTripCommercialForecast` |
| Migración | `2026-12-02-100000_CreateCustomerLegForecasts`: `cliente_cc_previstos`, `cliente_cc_previstos_excepciones` |
| Viajes | `CreateTrip`, `AddTripLeg`, `UpdateTripLeg`, `CancelTripLeg` y `CancelTrip` avisan dentro de su transacción |
| Cuenta corriente | `FormalizeLegCharge` pasa el previsto a `FORMALIZADO`; `AnnulCustomerCharge`, `MarkLegNonCollectible` y `ReopenNonCollectibleLeg` lo recalculan |
| Lectura | `CustomerBalanceTotals` combina libro y previsto. Listado: saldo total con desglose, columnas por moneda con lo previsto incluido, tramos sin flete; un cliente con solo previsto aparece. Detalle: saldo total, tramos previstos en la tabla de documentos, panel con sin valorizar y viajes exceptuados |
| Rutas | `POST clientes/cuenta-corriente/viajes/{id}/exceptuar-previsto` y `/levantar-excepcion` (`clientes.cc.formalizar`, CSRF) |

## 3. Reglas

- Tramo con cliente y flete → previsto en la moneda original, con la cotización del viaje.
  Sin cotización en otra moneda: se guarda el importe y el equivalente en pesos queda vacío
  («sin cotización»); el consolidado no se informa como completo.
- Tramo con cliente y sin flete → **sin valorizar**: no prevé deuda, se lista aparte.
- Cambio de cliente, moneda, flete o cotización → la versión vigente pasa a `REEMPLAZADO` y la
  nueva la referencia; la auditoría guarda antes y después.
- Anular el tramo, cancelar el viaje, quitar cliente o flete, no cobrable o excepción → `CANCELADO`
  con su motivo.
- Formalizar → `FORMALIZADO` con `cargo_id`; la diferencia previsto/definitivo, en la moneda y en
  pesos, queda en la auditoría. No se crea un segundo documento ni un segundo asiento.
- Un previsto vigente por tramo: `clave_vigente` única por empresa (también ante concurrencia).
- Sin generación retroactiva: los viajes ya cargados prevén deuda recién cuando se editan.
- No toca la liquidación del chofer, el libro ni las cobranzas.

## 4. Pruebas

- Dominio: `tests/unit/Domain/CustomerAccounts/LegForecastTest.php` (14).
- Saldo total: `tests/unit/Application/CustomerAccounts/CustomerBalanceTotalsTest.php` (4),
  incluido el cobro anticipado que descuenta sin imputarse.
- Integración con SQLite (o MySQL con `CUSTOMER_ACCOUNTS_MYSQL`):
  `tests/database/CustomerLegForecastIntegrationTest.php` (20): alta, idempotencia, reemplazo,
  cambio de cliente, quitar y volver a poner flete, tramo anulado, viaje cancelado, moneda sin
  cotización, formalización sin duplicados, tramo sin previsto previo, anulación del cargo, no
  cobrable y reapertura, excepción con permiso, motivo y sucursal, otra empresa, clave única,
  `down()` con datos, listado, filtro por moneda y estado de cuenta.
- Viajes: un test por caso de uso, con un espía del puerto.
- HTTP: contrato de permisos de las rutas nuevas y servicios cableados.
- Frontend: `frontend/tests/operations/CustomerAccounts.test.js` (5 nuevos).
- Suite PHP completa: 2683 pruebas, 1 error ambiental preexistente
  (`ArchivoRespaldoBucketsTest`: `symlink()` sin permiso en Windows). Frontend: 848, sin fallos.

## 5. Pendiente

- **Verificación en staging (`fasa_189`)**: migración desde cero, y por HTTP: crear un viaje con
  flete, editarlo, formalizarlo y anularlo, mirando listado y detalle en escritorio y móvil.
- La prueba de concurrencia real (dos guardados simultáneos del mismo tramo) necesita MariaDB.
- #536 / PR #587 sigue pendiente de rebase sobre `main`. El previsto no le cambia el plan, porque
  los recibos solo imputan documentos formalizados.
