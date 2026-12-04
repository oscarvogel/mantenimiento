# Importación del reporte de consumos de combustible — 03/12/2026

**Pedido.** Importar dentro de la ficha del viaje el «ReporteConsumos» de la
tarjeta de combustible, para no cargar cada carga de gasoil a mano.

## 1. Formato leído

El XLSX trae una fila por transacción de la tarjeta:

| Columna del reporte | Uso |
|---|---|
| `FECHA` | Fecha y hora de la carga. |
| `IDENTIFICACION TARJETA` | Patente que se compara con el tractor del viaje. |
| `ESTABLECIMIENTO` | Estación, guardada en `estacion`. |
| `PRODUCTO` | `D.DIESEL`/`GASOIL` → `TRACTOR`; `UREA`/`AdBlue` → `UREA`. |
| `LITROS UNIDADES` | Litros. |
| `IMP TOT YER` | Importe de la carga. Es el total liquidado por la tarjeta. |
| `REMITO` | Comprobante de la carga. |
| `FACTURA`, `EXTRACTO` | Referencia; no se usan como clave de duplicado. |
| `DIVISA` | `PESOS`/`ARS`; otra moneda queda para revisión. |
| `CONDUCTOR` | Se guarda en las observaciones. |
| `ODOMETRO` | **No se importa.** |

## 2. Decisiones del cliente

Respondidas antes de implementar:

| Pregunta | Respuesta |
|---|---|
| ¿Qué total es el costo de la empresa? | `IMP TOT YER`, no el PVP de surtidor. |
| ¿Se importa el odómetro? | No: viene con valores de la tarjeta (10000, 1234 repetido) y ensuciaría el consumo. |
| ¿Qué filas entran al viaje? | Sólo las del tractor del viaje y con fecha dentro del viaje. |
| ¿Cómo se importa? | Vista previa con estados y confirmación explícita. |

## 3. Reglas implementadas

- **Patente:** se compara normalizada contra la del tractor asignado. Si el
  viaje no tiene patente, no se importa.
- **Fechas:** desde la salida real (o planificada) hasta el regreso real; en un
  viaje en curso, hasta hoy. Se compara por día completo.
- **Duplicados:** por remito o por fecha+litros+importe. Una carga ya existente
  se muestra como «Ya está cargada» y no se vuelve a insertar.
- **Comprobante:** se guarda el remito. El extracto puede repetirse en dos
  cargas del mismo día (se vio en el archivo real), por eso no es clave.
- **Destino:** se infiere del producto; un producto desconocido o una moneda
  distinta de ARS se marca para revisión y no se importa.
- **Odómetro:** siempre queda nulo; el consumo se sigue calculando con el
  odómetro del viaje o con las cargas que lo tengan cargado a mano.
- **Almacenamiento:** el XLSX se guarda en
  `writable/uploads/trip-fuel-consumption/{empresa}/{viaje}/{usuario}/{token}.xlsx`
  y se borra al confirmar, cancelar o vencer (24 h).

## 4. Piezas

| Pieza | Archivo |
|---|---|
| Lector XLSX (ACL) | `app/Infrastructure/Trips/PhpSpreadsheetFuelConsumptionReportReader.php` |
| DTO de fila | `app/Application/Trips/FuelConsumptionReportRow.php` |
| Planificador puro | `app/Application/Trips/TripFuelConsumptionImportPlanner.php` |
| Vista previa | `app/Application/Trips/PreviewTripFuelConsumption.php` |
| Confirmación | `app/Application/Trips/ConfirmTripFuelConsumption.php` |
| Almacenamiento privado | `app/Infrastructure/Trips/PrivateFuelConsumptionImportFileStore.php` |
| Pantalla | `frontend/src/pages/operations/TripOperationsDetailPage.vue` |
| Rutas | `app/Config/Routes.php` (`.../combustible/importar`) |

No hay migración: se sigue usando `viaje_operativo_combustible`.

## 5. Pruebas

- `TripFuelConsumptionImportTest`: filtro por patente y fecha, duplicados,
  producto/divisa inválidos, vista previa sin guardar y confirmación
  transaccional con odómetro nulo.
- `PhpSpreadsheetFuelConsumptionReportReaderTest`: lee el formato real
  (encabezados, fecha `d/m/Y G:i:s`, importe YER, remito, extracto compartido)
  y rechaza un archivo sin las columnas requeridas.
- `OperationalTripFuelImportHttpTest`: servicios, acceso anónimo y CSRF.
- `TripOperationsDetailPage.test.js`: botón, diálogo, vista previa, estados y
  confirmación deshabilitada sin cargas nuevas.

## 6. Verificación en staging (`fasa_189`)

Se probó el flujo completo el 03/12/2026 sobre el stack
`bdqictyu4q5xkfuh6aoh7sr8` (Coolify, project `mantenimiento`, environment
`staging`, imagen `af4bd0ca`), con el usuario demo
`demo@mantenimiento.local`.

- Se inyectó temporalmente el código en el contenedor en ejecución (sin tocar
  los volúmenes) y se restauró el código de la imagen al terminar.
- Se creó un viaje de prueba en la empresa demo (camión `DEM001`) y un XLSX con
  el mismo formato del reporte real, adaptando la patente a `DEM001` para no
  tocar datos de TSA.
- La vista previa mostró **3 cargas importables**, `687,12 L` y
  `$ 1.628.886,67`, con el detalle de fecha, estación, producto, destino,
  litros, importe YER, remito y estado.
- Al confirmar se cargaron las 3 cargas en la ficha del viaje, con importe,
  remito y observaciones; el odómetro quedó vacío.
- Al volver a subir el mismo archivo, la vista previa mostró
  **0 para importar · 3 ya cargadas** y el botón de confirmación quedó
  deshabilitado.
- «Cancelar importación» descartó el archivo privado y volvió a la ficha.
- Limpieza: se borró el viaje de prueba (y sus cargas por cascada), se
  eliminaron los archivos temporales y se restauró el contenedor. `/login`
  volvió a responder 200 y la ruta de importación volvió a 404, como
  correspondía al código aún no desplegado.

La prueba anterior fue una inyección temporal. El deploy real se hizo el
04/12/2026 (sección 7).

## 7. Merge y deploy real (04/12/2026)

- **Merge:** PR #629 → `main` en `40fd7fe4`. CI `test` en verde: PHPUnit, Vitest
  y `verify:build-sync`.
- **Staging:** el recurso de Coolify apuntaba a la rama
  `fix/gerencial-viajes-filtros-visibles`, no a `main`. Se corrigió la rama y el
  commit a `40fd7fe4` y se desplegó. El contenedor quedó `healthy`, `/login`
  respondió 200 y la ruta de importación pasó de 404 a 302 (login).
- **Producción:** deploy quirúrgico con
  `scripts/deploy-assets-quirurgico.py` sobre `40fd7fe4`:
  - 18 archivos PHP de la feature,
  - 5 bundles nuevos y el manifest,
  - 22 bundles verificados con HTTP 200,
  - 11 bundles huérfanos borrados después de respaldarlos.
  - Respaldo local en `.deploy/assets-20261204-075941-40fd7fe4/`.
- **Sin migraciones** y sin cambios en `vendor/` ni `.env`.
- **Smoke producción:**
  - `/mantenimiento/login` → 200
  - `/mantenimiento/` → 302
  - `.env`, `.env.example`, `app/`, `vendor/` → 403
  - `/viajes/operativos` y la ruta de importación → 302
  - manifest de producción idéntico al local
  - el bundle servido contiene «Importar consumos».

## 8. Pendiente de producto

- Confirmar con el cliente si el remito es siempre el identificador correcto de
  la carga o si alguna tarjeta entrega otro comprobante.
- Validar con el archivo real de TSA (`AF117ZK`) sobre un viaje de esa empresa
  en producción, con una sesión real.
