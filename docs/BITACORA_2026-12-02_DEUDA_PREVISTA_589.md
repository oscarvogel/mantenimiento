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

## 5. Staging (`fasa_189`)

Verificación previa: host `fasa-PowerEdge-T40` (192.168.0.189); aplicación `mantenimiento-staging`
(`bdqictyu4q5xkfuh6aoh7sr8`) en el environment `staging` del proyecto `mantenimiento`;
`production` con 0 aplicaciones y 0 bases.

Despliegue con el procedimiento de `docs/BITACORA_2026-10-24_DEPLOY_STAGING_RAMA_AUTOTRAC.md`:
push de la rama, PAT temporal de Sanctum (2 h) dentro del contenedor `coolify`, `PATCH` de
`git_branch`/`git_commit_sha`, `POST /api/v1/deploy` y borrado del PAT (quedan los 6 tokens que
había; `/tmp/pat.txt` eliminado).

```text
rama       : feat/589-deuda-prevista @ 66e09aa8
deployment : brahnshlyh4jwaitnztlgmo6 (finished)
contenedor : bdqictyu4q5xkfuh6aoh7sr8-20261202T134314   salud: healthy
migración  : 2026-12-02-100000 CreateCustomerLegForecasts aplicada (batch 72), 0 pendientes
```

### Prueba funcional contra MariaDB real, con rollback total

Comando temporal `prueba:589` copiado al contenedor (no versionado, borrado al terminar). Corre
los casos de uso reales (`CreateTrip`, `AddTripLeg`, `UpdateTripLeg`, `CancelTripLeg`,
`CancelTrip`, `ExceptTripFromForecast`, `FormalizeLegCharge`, `AnnulCustomerCharge`,
`ListCustomerAccounts`, `GetCustomerStatement`) dentro de **una** transacción que se revierte al
final. Staging no tenía viajes abiertos, así que el viaje de prueba se creó con `CreateTrip` dentro
de esa transacción (empresa 7, cliente 358, USD a 1.500, tractor y chofer del último viaje).

| Paso | Resultado |
| --- | --- |
| Alta del viaje con un tramo con flete | el tramo prevé deuda |
| Alta de otro tramo USD 1.000 | previsto vigente; **saldo total del cliente +1.500.000** (5.370.000 → 6.870.000); sin asientos en el libro; el tramo figura en el estado de cuenta y el listado muestra el mismo saldo total |
| Edición del flete a 1.500 | versión anterior `REEMPLAZADO`, la nueva la referencia; el saldo sigue al flete; sin asientos |
| Guardar sin cambios | no duplica |
| Exceptuar el viaje / levantar | deja de prever / vuelve a prever |
| Anular el tramo | previsto cancelado; el saldo vuelve al inicial |
| Cancelar el viaje | cancela el previsto del otro tramo |
| Formalizar con memo un tramo de viaje finalizado | previsto `FORMALIZADO` con su `cargo_id`; un solo cargo vigente |
| Anular ese cargo | el tramo vuelve a prever deuda |
| Segundo previsto vigente del mismo tramo | MariaDB lo rechaza: `1062 Duplicate entry '7-TRAMO:12' for key 'uq_cliente_cc_previstos_vigente'` |
| Rollback | previstos 0, excepciones 0, cargos 6, movimientos 9, tramos 12, auditoría 21, viajes 5: **igual que antes** |

**20 de 20 controles en verde.**

### HTTP (sin sesión)

| Chequeo | Resultado |
| --- | --- |
| `/login` | **200** |
| `/.env` · `/app` · `/vendor` · `/writable` | **403** |
| `/clientes/cuenta-corriente`, `/clientes/cuenta-corriente/358`, `/viajes/cierre-comercial` | **302** al login |
| `POST .../viajes/1/exceptuar-previsto` y `.../levantar-excepcion` sin CSRF | **403** |
| Bundle servido (`main-Dh8bBKNW.js`, construido en la imagen) | contiene «Tramos de viajes sin formalizar», «incluye previsto», «A formalizar» y la ruta `exceptuar-previsto` |

Log del día: dos `ERROR`. Uno es de las 07:00, anterior al deploy (Wialon rechazó el token de
telemetría, ajeno a #589). El otro es el `Duplicate entry` que la prueba de clave única provocó
a propósito.

**Staging queda apuntando a `feat/589-deuda-prevista`.** No borrar la rama del remoto antes de
reapuntar la aplicación a `main` (mismo procedimiento, con `git_branch=main`).

## 6. Producción (Ferozo) — 02/12/2026

PR #616 mergeado (`main @ 5f2f4f26`); CI del PR y de `main` en verde. Producción partía de
`main @ e56344e9` (`.deploy/production.json` decía `51962941` porque el deploy quirúrgico
anterior no lo actualizaba; ya quedó en `5f2f4f26`).

**Control previo de drift (solo lectura, FTPS):** los 21 archivos de `app/` que se modifican eran
idénticos a `e56344e9` (normalizando finales de línea), los 11 nuevos y la migración no
existían, el manifest coincidía y `migrate.php` no estaba publicado.

Todo se subió desde una copia limpia de `main @ 5f2f4f26` con los finales de línea del repo
(`git -c core.autocrlf=false`).

### Pasada 1 — esquema (con el código viejo corriendo)

Se subieron la migración y el portón, se consultó el estado y se borró el portón. Comparando el
historial de producción con las migraciones del repo, la única pendiente era `2026-12-02-100000`.
Recién entonces se aplicó: `OK: migraciones aplicadas.`; portón borrado y **404**. La migración
quedó en el historial y el sitio siguió respondiendo (`/login` 200).

### Pasada 2 — código

`scripts/deploy-assets-quirurgico.py --yes --archivos <31 archivos de app/>` desde un worktree
limpio de `main`, después de un dry-run sin avisos de drift ni commits intermedios y de
`verify:build-sync` = `BUILD_SYNC=OK`.

```text
PHP subidos           : 31 (más la migración de la pasada 1)
Bundles nuevos        : main-3aP69XcX.css, main-D5PMXCIa.js, profile-BzBPJVFL.js, profile-CLjAh69r.js, profile-DndKmRY8.js
Huérfanos borrados    : main-C8zwG4zn.css, main-DUMKNSiA.js, profile-Cx2F1Mx0.js, profile-II_MrZ6y.js, profile-ZY-R3lM-.js (respaldados)
Respaldo local        : .deploy/assets-20261202-113007-5f2f4f26/
```

### Verificación posterior

| Chequeo | Resultado |
| --- | --- |
| Archivos de `app/` contra `5f2f4f26` (incluida la migración) | **32/32 idénticos** |
| Manifest remoto | idéntico al del commit; 0 bundles faltantes; 0 huérfanos |
| `Routes.php` remoto | las dos rutas nuevas con `permission:clientes.cc.formalizar` |
| `/login` · `/favicon.ico` · bundle `main-D5PMXCIa.js` | **200** |
| `/inicio`, `/clientes/cuenta-corriente`, `/clientes/cuenta-corriente/1`, `/viajes/cierre-comercial`, `/viajes/operativos` | **302** al login |
| `/.env` · `/.env.example` · `/app` · `/vendor` · `/writable` | **403** |
| `/migrate.php` | **404** |
| `POST` de las rutas nuevas sin sesión ni CSRF | **303** a la raíz, igual que `cargos/{id}/anular` |

En producción **no se creó ningún previsto ni se modificó ningún saldo**: los viajes ya cargados
empiezan a sumar al saldo cuando se editan. No se entró a la interfaz con un usuario real.

### Rollback

1. **Código:** subir el manifest de `.deploy/assets-20261202-113007-5f2f4f26/manifest.json`, los
   bundles de `huerfanos/` y los archivos de `archivos/` a su ruta (el procedimiento del script).
   Los 11 archivos nuevos pueden quedar: el código anterior no los usa.
2. **Esquema:** el `down()` se niega si ya hay previstos o excepciones. Con el código anterior las
   tablas nuevas no se leen, así que pueden quedar.

## 7. Pendiente

- **Verificación visual con sesión** (escritorio y móvil): no se inició sesión ni en staging ni
  en producción. Lo visible está cubierto por las pruebas de componentes y por el bundle servido.
- **Staging apunta a `feat/589-deuda-prevista`**: reapuntarlo a `main` antes de borrar la rama.
- #536 / PR #587 sigue pendiente de rebase sobre `main`. El previsto no le cambia el plan, porque
  los recibos solo imputan documentos formalizados.
