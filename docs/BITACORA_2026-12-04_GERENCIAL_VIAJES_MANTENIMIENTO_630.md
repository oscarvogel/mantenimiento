# Bitácora — Gerencial: resultado de viajes con mantenimiento (#630)

**Fecha:** 04/12/2026
**Rama:** `feat/gerencial-viajes-mantenimiento-630`
**PR:** https://github.com/oscarvogel/mantenimiento/pull/631
**Staging:** `fasa_189` · Coolify `mantenimiento-staging`
**URL:** https://mantenimiento.staging.186.5.245.12.sslip.io/
**Producción:** desplegada el 04/12/2026 (ver §7).

## 1. Qué se implementó

- `Gerencial → Resultado de viajes` conserva el margen de viajes existente y agrega el costo de las OT
  `FINALIZADA` del período, cruzado por **empresa + ID de equipo tractor**.
- Se incluyen camiones con OT y sin viajes cerrados.
- La regla de costo vive en `App\Domain\WorkOrders`:
  - `SIN_MONTO`: cero persistido, que el modelo no puede distinguir de un importe omitido;
  - `SIN_CONVERSION`: moneda extranjera sin `importe_ars` histórico congelado;
  - repuestos: solo se restan con desglose ARS verificable; sin desglose se mantiene el total documentado y
    el resultado se marca parcial.
- La opción **Incluir repuestos** está activa por defecto. El contador de OT sin monto no cambia al desmarcarla.
- Con filtro por cliente o chofer el mantenimiento se muestra como dato informativo y no se resta del margen
  filtrado.
- Los contadores abren un listado filtrado por período y equipo, con enlace a la OT.
- No hay vínculo verificable entre gastos de viaje y OT: no se deduplica por fecha/importe y la pantalla declara
  la limitación. Neumáticos queda fuera.

## 2. Cambio adicional necesario para staging

`GetPlatformModuleCatalog` habilitaba el módulo Gerencial solo con `gerencial.costo_km.ver` o
`gerencial.flota.ver`. Un usuario con `viajes.ver` + `viajes.economico.ver` veía la pantalla en la ruta, pero el
portal mostraba **Gerencial: Próximamente**. Se agregó la condición del resultado de viajes y el landing
`gerencial/viajes` cuando es la única entrada disponible. Pruebas en
`GetPlatformModuleCatalogTest` y `GetAppShellContextTest`.

La captura con **Gerencial: Próximamente** correspondía a un usuario con `viajes.ver` pero **sin**
`viajes.economico.ver` (rol Responsable de mantenimiento). Ese usuario sigue sin ver el módulo: el resultado
económico exige `viajes.economico.ver` y no se debe filtrar por la vista. Para la demo se usa
`demo@mantenimiento.local`, que sí tiene el permiso.

## 3. Datos de demo cargados en staging

Empresa `7` (Flota Demo), sucursal `13`. Se agregaron cinco OT `QR630-*` para el período 01–30/11/2026:

| OT | Equipo | Escenario | Costo total | Moneda / ARS |
|---|---|---|---|---|
| `QR630-01` | 106 DEM002 | monto con desglose (mano de obra 600, repuestos 300, otros 100) | 1.000,00 | ARS |
| `QR630-02` | 106 DEM002 | cero ambiguo | 0,00 | ARS |
| `QR630-03` | 106 DEM002 | BRL sin conversión histórica | 100,00 BRL | sin ARS |
| `QR630-04` | 109 DEM003 | monto sin desglose | 500,00 | ARS |
| `QR630-05` | 103 DEM001 | mantenimiento sin viajes en el período | 800,00 | ARS |

Viajes cerrados de la empresa 7 en noviembre: #2 (equipo 106, clientes 358/359) y #3 (equipo 109, cliente 358),
ambos con chofer 79. Son datos de demo; no se modificó ningún viaje.

## 4. Resultados reales en staging

Período `2026-11-01` a `2026-11-30`, usuario `demo@mantenimiento.local` (empresa 7).

| Concepto | Valor |
|---|---:|
| Facturación de viajes | 11.431.000,00 |
| Costo operativo de viajes | 2.227.065,00 |
| Margen de viajes (previo) | 9.203.935,00 |
| Mantenimiento con repuestos | 2.300,00 |
| Margen después de mantenimiento | 9.201.635,00 |

- La suma del margen del detalle de viajes coincide con el total (`9.203.935,00`): el resultado histórico de
  Viajes no cambió.
- Camión 106: margen 7.250.660,00; mantenimiento 1.000,00; margen después 7.249.660,00; 1 OT sin monto y 1 sin
  conversión.
- Camión 109: margen 1.953.275,00; mantenimiento 500,00; margen después 1.952.775,00.
- Camión 103: sin viajes cerrados; mantenimiento 800,00; no produce margen ni porcentaje.
- **Incluir repuestos desactivado:** mantenimiento 1.700,00; margen después 9.202.235,00; margen de viajes
  sigue en 9.203.935,00; resultado parcial por 1 OT sin desglose.
- **Cliente 359:** margen filtrado 7.250.660,00; mantenimiento del camión 1.000,00 informativo; margen después
  `No atribuible`; el mantenimiento no se descontó.
- **Chofer 79:** `attribution_blocked = true`; margen después `No atribuible`.
- **Listados:** `sin_monto` → `QR630-02`; `sin_conversion` → `QR630-03`; `sin_desglose` (con repuestos
  desactivados) → `QR630-04`.
- **Navegación:** la fila de `QR630-02` abre `/mantenimiento/ordenes/179/imprimir` con HTTP 200 y el número de
  OT en el detalle.

## 5. Pruebas automatizadas

- Backend: **2815 tests, 10655 assertions, 52 skipped**, sin fallos.
- Frontend: **891 tests en 132 archivos**, sin fallos.
- Incluye dominio puro, caso de uso con puertos falsos, read model SQLite con tipos reales, feature HTTP y
  pruebas de componente.
- `RouteResolutionTest`: 7 tests, 451 assertions.

## 6. Demo de dos minutos

1. Entrar con `demo@mantenimiento.local` / `Demo12345` y abrir **Gerencial**. El módulo figura operativo.
2. Abrir **Resultado de viajes**, período 01–30/11/2026.
3. Mostrar el total: margen de viajes 9.203.935,00, mantenimiento 2.300,00 y margen después 9.201.635,00.
4. Bajar a **Resultado por camión**: comparar el camión 106 (con viajes) y el 103 (solo mantenimiento).
5. Desmarcar **Incluir repuestos** y aplicar: mantenimiento 1.700,00, margen después 9.202.235,00, aviso de
   resultado parcial.
6. Volver a incluir repuestos, tocar el contador **1 revisar** del camión 106 y abrir `QR630-02`.
7. Mostrar la OT sin monto y volver al listado; opcionalmente mostrar `QR630-03` (sin conversión).

## 7. Staging final y módulo Gerencial

- Contenedor final: `bdqictyu4q5xkfuh6aoh7sr8-20261204T120702`.
- Imagen / `SOURCE_COMMIT`: `721ec1386a45d051094ab8662c67e2ffd393745f`.
- `GET /login`: 200. `/.env`, `/app` y `/vendor`: 403. Contenedor `healthy`.
- Catálogo ejecutado contra el código desplegado:
  - actor con `viajes.ver` + `viajes.economico.ver` → Gerencial `available`, landing
    `gerencial/viajes`;
  - actor con `gerencial.*` → Gerencial `available`, landing `gerencial/costo-teorico-km`;
  - actor con solo `viajes.ver` (Responsable sin permiso económico) → `Próximamente`, como
    corresponde para no filtrar datos económicos.
- `/gerencial/viajes` devuelve la navegación con **Resultado de viajes** activo.

## 7 bis. Merge y deploy a producción

- PR #631 mergeado a `main` con merge commit `249d35d103cb01c313eefe3879cd1227413b51e8`
  (2026-12-04T12:41Z).
- Deploy incremental Ferozo: `FROM af4bd0ca7375e5edfd781b3dcf21082c7f57df53`
  `TO 249d35d103cb01c313eefe3879cd1227413b51e8`, 2026-12-04T12:53Z.
- Publicados 42 archivos runtime y 23 archivos de `assets/dashboard`; 0 migraciones.
  Incluye además #629 (importación de consumos), ya validado en staging.
- Backup previo en `dist/backup-249d35d1/app` (1467 archivos) y
  `dist/backup-249d35d1/assets` (489 archivos). No se versiona.
- Smoke del orquestador: login 200, favicon 200, `.env`/`app`/`vendor`/`writable` 403,
  `migrate.php` 404.
- Verificación con navegador real: la página de login de producción carga, y el
  `manifest.json` y `main-CNzniiqk.js` responden 200; el bundle contiene
  `trips-result-missing-amount` y “Margen después de mantenimiento”.
- Limitación: los clientes HTTP automatizados reciben el challenge “One moment, please...”
  de Ferozo; el navegador real lo supera. No se inició sesión con una cuenta de producción
  porque no se dispone de sus credenciales.

### 7 bis.1 Hotfix de la tarjeta Mantenimiento

Después del deploy se detectó que la tarjeta **Mantenimiento** mostraba «Sin datos» aunque
el período tuviera OT valorizadas: leía `maintenance.cost` del objeto superior del payload,
que solo contiene contadores y enlaces. El costo vive en `summary.maintenance`.

- PR #632 mergeado a `main` en `67448e7c52274f6246318d743bd6be206bade7db`.
- El fix hace que la tarjeta lea `summary.maintenance.cost`, muestra los repuestos
  identificados y aclara en los gráficos que son solo del costo operativo de viajes.
- Staging validado con el bundle nuevo: tarjeta `$ 2.300` con repuestos y `$ 1.700` sin
  repuestos, con el texto “$ 600 en repuestos identificados”.
- Redeploy Ferozo: `FROM 249d35d103cb01c313eefe3879cd1227413b51e8`
  `TO 67448e7c52274f6246318d743bd6be206bade7db`; solo `assets/dashboard`, 0 migraciones.
- Producción sirve `main-CXXfuTfj.js` con el fix. El backup previo de assets sigue en
  `dist/backup-249d35d1/assets`.

### 7 bis.2 Puente visible de mantenimiento en los gráficos

Los gráficos de viajes seguían sin mostrar la resta del mantenimiento. Se agregó el bloque
**“Del margen de viajes al margen después de mantenimiento”** dentro del área de gráficos:

- margen de viajes, mantenimiento y margen después;
- barra de resta y porcentaje sobre el margen;
- desglose preventivo/correctivo y repuestos identificados;
- contadores de OT sin monto/sin conversión;
- con filtro por cliente o chofer, margen después **No atribuible**.

Backend: `MaintenanceCostSummary` agrega `preventive_cost`, `corrective_cost` y
`other_origin_cost`. PR #633 mergeado en `ef0658be358bdc2ba4446f3110e326fe890fa251`.

Validación en staging:

| Concepto | Con repuestos | Sin repuestos |
|---|---:|---:|
| Margen de viajes | 9.203.935,00 | 9.203.935,00 |
| Mantenimiento | 2.300,00 | 1.700,00 |
| — Preventivo | 1.300,00 | 1.000,00 |
| — Correctivo | 1.000,00 | 700,00 |
| — Repuestos identificados | 600,00 | 600,00 |
| Margen después | 9.201.635,00 | 9.202.235,00 |

Deploy producción: `FROM 67448e7c52274f6246318d743bd6be206bade7db`
`TO ef0658be358bdc2ba4446f3110e326fe890fa251`; 0 migraciones; bundle
`main-DUn30RT9.js`. Backup del dashboard anterior en `dist/backup-67448e7c/dashboard`.

Pendiente:

- Aceptación visual final con una cuenta real de producción, escritorio y móvil.
- Las OT `QR630-*` son solo de staging; no se cargaron en producción.

## 8. Datos de demo

Las OT `QR630-*` quedan en la base de staging para la demo. No se cargaron en producción. Para retirarlas:
`DELETE FROM ordenes_trabajo WHERE empresa_id = 7 AND numero LIKE 'QR630-%';` (solo staging).
