# Especificación: circuito de viajes, tramos, cuenta corriente y liquidación

**Estado:** Fase 1 implementada y verificada. Especificación vigente del circuito.
**Fecha:** 24/10/2026 (revisión de estado sobre la versión del 21/10/2026).
**Base:** descripción de Carlos Secre TSA del 21/10/2026, pantallas del sistema legacy y estado actual del módulo Viajes en la rama `codex/dashboard-detalle-viajes` (commit `1802960f`).
**Objetivo:** documentar el circuito operativo y económico completo, compararlo con lo ya implementado y dejar explícito qué hay que cambiar antes de programar.

> **Revisión del 24/10/2026.** La sección 4 estaba desactualizada: el 21/10 la Fase 1 todavía no estaba
> programada, y desde entonces se implementaron los diez puntos que figuraban como faltantes. La sección 4
> refleja el estado real y la 18 registra la revisión. Sigue pendiente la Fase 2 (aprobación y pago de
> liquidaciones) y las respuestas del cliente de la sección 16.

---

## 1. Resumen ejecutivo

El viaje debe funcionar como un ciclo económico completo, no solo como una planificación de recorrido:

```text
Iniciar viaje aprobado
  -> cargar fecha y km reales de salida, equipo y chofer
  -> el viaje queda En curso al guardar la ficha
  -> cargar uno o más tramos con dos importes: facturación y liquidación
  -> cargar combustible y gastos (opcionalmente imputados a un tramo)
  -> cargar cuenta corriente del chofer y otros haberes
  -> cerrar el viaje con km de regreso
  -> generar lectura del equipo
  -> calcular liquidación del chofer
  -> calcular margen del viaje y de cada tramo
```

La decisión central es separar dos cosas que el legacy mezclaba:

1. **Resultado del viaje:** facturado menos combustible, gastos, comisión del chofer y otros haberes del viaje.
2. **Liquidación del chofer:** comisión más otros haberes más gastos pagados por el chofer, menos adelantos y devoluciones.

Los adelantos **no** son un costo del viaje: son movimientos de cuenta corriente. Afectan lo que se le paga al chofer, no el margen operativo del viaje.

---

## 2. Lenguaje ubicuo

| Término | Significado |
|---|---|
| **Viaje** | Ciclo operativo completo desde la apertura hasta el regreso y cierre. Puede contener varios tramos. |
| **Tramo** | Recorrido comercial entre un origen y un destino. Es la unidad de facturación, de liquidación y de margen. |
| **Flete de facturación** | Importe que se cobra al cliente por el tramo. Es el ingreso del viaje. |
| **Flete de liquidación** | Base sobre la que se calcula el porcentaje del chofer. No tiene que coincidir con el flete de facturación. |
| **Comisión del chofer** | `flete de liquidación del tramo × porcentaje del chofer`. |
| **Porcentaje del chofer** | Parte que se le lleva al chofer sobre el flete de liquidación. Sale de la copia del viaje, de la fila vigente del maestro de porcentajes o, si el chofer no tiene fila, del porcentaje por defecto de la empresa. |
| **Porcentaje por defecto de la empresa** | Respaldo único de la empresa para los choferes que todavía no tienen fila en el maestro de porcentajes. Es opcional y se edita en Maestros de Viajes. |
| **Combustible** | Cargas de combustible del viaje. Se usa para consumo y como costo. Cada carga declara su destino: `TRACTOR` (camión), `CAMARA_FRIA` (equipo de frío) o `UREA` (AdBlue). La cámara fría y la urea suman como costo, no como consumo del camión. |
| **Gasto del viaje** | Peajes, gomería, aduana, estacionamiento, viáticos y otros gastos. Puede estar pagado por la empresa, por el chofer o con la caja del viaje. |
| **Cuenta corriente del chofer** | Libro de movimientos entre la empresa y el chofer: adelantos, devoluciones, gastos a favor, otros haberes y ajustes. |
| **Otros haberes** | Haberes adicionales del viaje, por ejemplo viáticos o adicionales. |
| **Concepto de gasto/haber** | Catálogo por empresa con importe unitario, categoría (gasto, haber o ambos) y unidad (día, unidad o fijo). Permite cargar importes por cantidad. |
| **Estadía** | Haber del chofer por día de espera, cargado como concepto (por ejemplo "Estadía Sider" o "Estadía Cámara de frío") con la cantidad de días. |
| **Diario de bordo** | Registro de llegada y salida por etapa (carga, cada frontera y cliente). Los días de estadía se calculan por diferencia de fechas y se descuenta la franquicia de esa etapa. |
| **Liquidación del chofer** | Total a pagar o cobrar al chofer al cerrar el viaje. |
| **Margen del tramo** | Flete de facturación del tramo menos costos asignados al tramo menos comisión del tramo. |
| **Margen del viaje** | Flete de facturación total menos todos los costos del viaje menos comisiones y otros haberes. |
| **Costo sin asignar** | Gasto o combustible cargado a nivel viaje, sin tramo. Suma al margen del viaje pero no al de un tramo. |
| **SIN DATOS SUFICIENTES** | Estado visible cuando falta un dato mínimo para calcular un indicador. No se inventa un número. |

---

## 3. Circuito objetivo

### 3.1 Flujo operativo

```text
┌────────────────────┐
│ Viaje aprobado     │  Alta con fecha y km reales, equipo, chofer y recorrido
└──────────┬─────────┘
           │ Iniciar viaje
           ▼
┌──────────────┐
│ En curso     │  Tramos, combustible, gastos, cuenta corriente y otros haberes
└──────┬───────┘
       │  Cerrar con fecha y km de regreso
       ▼
┌──────────────┐
│ Finalizado   │  Lectura generada, liquidación y margen calculados
└──────────────┘

Cancelado: salida controlada desde Planificado, con motivo.
```

El operador carga viajes que ya fueron aprobados: el alta operativa los crea directamente en `EN_CURSO`, con la fecha y el odómetro real de salida. No hay una etapa de planificación para las altas nuevas. Se conserva el estado `PLANIFICADO` y la acción de inicio separada para los registros preexistentes que ya estén en ese estado; no se migran ni alteran.

### 3.2 Flujo económico

```text
Por tramo:
  flete facturación
  flete liquidación
  comisión = flete liquidación × %
  costos asignados = combustible + gastos imputados al tramo
  margen tramo = flete facturación − costos asignados − comisión

Por viaje:
  facturado = suma de fletes de facturación
  comisión = suma de comisiones de los tramos
  combustible = suma de cargas del viaje
  gastos = suma de gastos del viaje
  otros haberes = suma de haberes del viaje
  margen viaje = facturado − combustible − gastos − comisión − otros haberes

Liquidación del chofer:
  comisión
  + otros haberes
  + gastos pagados por el chofer
  + devoluciones
  − adelantos
  ± ajustes
  = total a liquidar
```

### 3.3 Ejemplo numérico

Un viaje con dos tramos:

| Concepto | Tramo 1 | Tramo 2 | Total |
|---|---:|---:|---:|
| Flete facturación | 1.000.000 | 600.000 | 1.600.000 |
| Flete liquidación | 800.000 | 500.000 | 1.300.000 |
| Comisión 14% | 112.000 | 70.000 | 182.000 |
| Combustible asignado | 200.000 | 120.000 | 320.000 |
| Gastos asignados | 50.000 | 30.000 | 80.000 |
| **Margen del tramo** | **638.000** | **380.000** | **1.018.000** |

Costos sin asignar: 0. Margen del viaje: `1.600.000 − 320.000 − 80.000 − 182.000 = 1.018.000` (63,6%).

Si además hay otros haberes por 20.000, el margen del viaje baja a 998.000 (62,4%).

Liquidación del chofer:

```text
Comisión                         182.000
Otros haberes                     20.000
Gastos pagados por el chofer      80.000
Adelantos                       −200.000
Devoluciones                      30.000
Total a liquidar                 112.000
```

Los adelantos no cambian el margen del viaje; solo la liquidación final.

---

## 4. Estado actual implementado

### 4.1 Qué existe hoy

| Pieza | Estado | Dónde |
|---|---|---|
| Viajes operativos con estados Planificado / En curso / Finalizado / Cancelado; las altas nuevas empiezan En curso | Implementado | `viajes_operativos`, `OperationalTrips`, `CreateTrip` |
| Numeración correlativa por empresa | Implementado | `viajes_operativos_numeracion` |
| Asignación de tractor, semirremolques (composición) y choferes | Implementado | `viaje_operativo_asignaciones` |
| Porcentaje de liquidación con vigencia | Implementado | `viajes_porcentajes_liquidacion_chofer` |
| Porcentaje por defecto de la empresa (respaldo del maestro) | Implementado | `viajes_porcentaje_liquidacion_defecto` |
| Copia del porcentaje en el viaje | Implementado | `viaje_operativo_asignaciones.porcentaje_liquidacion` |
| Paradas / recorrido | Implementado | `viaje_operativo_paradas` |
| Tramos con dos fletes (facturación y liquidación) | Implementado | `viaje_operativo_tramos`, `TripLeg` |
| Combustible por viaje, multi-moneda | Implementado | `viaje_operativo_combustible` |
| Módulo de Combustible del portal (fuente única: la tabla de cargas del viaje) | Implementado | `viajes/combustible`, `GetPanelCombustible` |
| Gastos por viaje, multi-moneda | Implementado | `viaje_operativo_gastos` |
| Imputación opcional de combustible y gastos a un tramo | Implementado | `viaje_operativo_combustible.tramo_id`, `viaje_operativo_gastos.tramo_id` |
| Caja del chofer: anticipo, adelanto de sueldo (tipo `RETIRO`), devolución | Implementado | `viaje_operativo_caja_movimientos` |
| Otros haberes del viaje | Implementado | `viaje_operativo_otros_haberes`, `TripOtherEarning` |
| Diario de bordo con cálculo automático de estadías | Implementado | `viaje_operativo_diario_bordo`, `TripLogbookEntry`, `SaveTripLogbookEntry` |
| Catálogo de conceptos de gasto/haber con importe, categoría y unidad | Implementado | `viajes_conceptos`, `TripMasterCatalog` |
| Alta de concepto desde el propio viaje, sin salir de la pantalla | Implementado | `CreateTripConcept`, `POST viajes/operativos/(:num)/conceptos` |
| Concepto, cantidad e importe unitario en gastos y haberes | Implementado | `viaje_operativo_gastos`, `viaje_operativo_otros_haberes` |
| Alta de viaje aprobado directamente En curso con salida y km reales | Implementado | `CreateTrip`, `Trip::startImmediately` |
| Inicio separado de viajes preexistentes `PLANIFICADO` | Conservado para registros anteriores | `StartTrip` |
| Cierre del viaje con km de regreso | Implementado | `FinishTrip` |
| Lectura del equipo al cerrar, con origen `VIAJE` | Implementado | `CodeIgniterTripReadingRecorder` → `RegisterReadingHandler` |
| Liquidación final del chofer | Implementado | `TripSettlement` |
| Margen operativo por viaje y por tramo | Implementado | `GetOperationalTrip` |
| Cálculo de consumo | Implementado | `GetOperationalTrip` |
| Costos sin asignar, mostrados aparte | Implementado | `GetOperationalTrip` |
| Edición del porcentaje después de crear el viaje | Implementado | `UpdateTripAssignment` |
| Vista por dominio y por chofer | Implementado | `OperationalTripFilters`, `ListOperationalTrips` |
| Historial legacy importado, solo lectura | Implementado | `viajes`, `viaje_tramos`, etc. |
| Cuenta corriente legacy importada, preservando columnas, monedas y cotizaciones | Implementado | `viaje_cuenta_corriente`, `viaje_cuenta_corriente_tramos` (`t11`, `t12`) |
| Otros haberes legacy importados | Implementado | `viaje_otros_haberes` (`t13`) |
| Facturación histórica importada y vínculo con el viaje | Implementado | `viajes_facturas`, `viaje_factura_viaje`, `ReviewTripInvoices` |
| Rentabilidad histórica legacy | Implementado, solo legacy | `GetTripProfitability` |
| Dashboard de viajes | Implementado | `TripsDashboard` |
| Tablero de viajes operativos con viajes en curso, KPIs y gráficos | Implementado | `OperationalTripsDashboard`, `GetOperationalTripsDashboard` |
| Filtro por patente y orden por fecha de salida (ascendente / descendente) en el tablero de viajes operativos | Implementado | `OperationalTripFilters`, `CodeIgniterOperationalTripReadModel` |
| Estado derivado "recorrido cerrado": viaje En curso cuyos tramos tienen todos `fecha_fin` | Implementado | `CodeIgniterOperationalTripReadModel` (derivado, no persistido) |
| Pago de la liquidación del chofer por viaje, con snapshot del desglose y reversión | Implementado | `viaje_operativo_liquidaciones`, `MarkTripSettlementPaid`, `VoidTripSettlementPayment` |
| Sugerencia de cierre (fecha del último tramo cerrado y km actual del tractor) para cerrar un viaje cuyo recorrido ya terminó | Implementado | `GetOperationalTrip::cierre()` |
| `fecha_regreso_planificada` mantenida por el sistema como fecha del último tramo cerrado | Implementado | `AddTripLeg`, `UpdateTripLeg`, `Trip::syncPlannedReturn` |

### 4.2 Qué falta para el circuito descrito

Los diez puntos que esta sección listaba el 21/10 están implementados y cubiertos por pruebas. Lo que
queda es lo que la Fase 2 define y lo que depende de una respuesta del cliente:

| Falta | Impacto | Depende de |
|---|---|---|
| Aprobación de la liquidación del chofer | El pago por viaje ya se registra, pero no hay una aprobación previa con responsable y fecha. | Fase 2 de la sección 12.2 |
| Pago de la liquidación por período | El pago por viaje está implementado. Falta acumular varios viajes por chofer y período en una sola liquidación. | Sección 16, pregunta al cliente |
| Permiso `viajes.liquidar` | Implementado: separa el pago de la consulta de la liquidación. | Cerrado |
| Definición de la liquidación por viaje o por período | El cliente confirmó el pago por viaje para esta etapa; queda abierta la acumulación por período. | Sección 16, pregunta al cliente |

### 4.2.1 Viajes que quedaron En curso con el recorrido terminado

El 12/11/2026 el cliente señaló, en el video de un caso real, que un viaje ya cerrado por el
operador seguía apareciendo como En curso. La causa verificada en código es que el cierre exige
flete de facturación **y** de liquidación en todos los tramos (`FinishTrip` /
`CodeIgniterTripLegRepository::ordersWithMissingAmounts`), y el botón de cierre queda deshabilitado
mientras falte alguno.

Decisión tomada con el cliente:

- **No** se desbloquea el cierre por flete faltante: la regla de datos completos se mantiene.
  *Reemplazada el 26/12/2026 para el flete de facturación: ver la regla 24. El de liquidación sigue siendo obligatorio.*
- El problema de visibility se resuelve con un **estado derivado**: el tablero y el detalle
  muestran que el recorrido terminó y que falta cerrar el viaje.
- El cierre sigue siendo **manual** y sigue exigiendo **odómetro de regreso** (dato que hoy no
  existe en el sistema y hay que cargar).

Consecuencia operativa: los viajes atascados en `EN_CURSO` con todos sus tramos cerrados se
reabren uno por uno desde el detalle, cargando fecha de regreso y km de regreso.

### 4.3 Diferencia con la pantalla de rentabilidad actual

`GetTripProfitability` calcula, solo para viajes legacy:

```text
margen = ingresos facturados − (combustible + gastos + otros haberes + comisión)
```

Es un análisis de margen de empresa. No es la liquidación del chofer y no incluye adelantos ni cuenta corriente. En el circuito nuevo, el margen se calcula sobre viajes operativos y la liquidación se muestra por separado.

---

## 5. Decisiones de diseño confirmadas

1. **Dos fletes por tramo:** uno para facturación y otro para liquidación.
2. **El porcentaje del chofer se aplica al flete de liquidación del tramo**, no al de facturación.
3. **El porcentaje sale del maestro de choferes**, pero se puede modificar para el viaje y queda guardado como copia.
4. **Si el chofer no tiene fila en el maestro, se aplica el porcentaje por defecto de la empresa.** El maestro se carga por lotes: un chofer que se da de alta después de la última carga no tiene fila y sus viajes quedaban sin comisión ("Sin datos"). El porcentaje por defecto es el respaldo de la empresa, se edita en Maestros de Viajes y es opcional: si no está definido, el porcentaje queda sin resolver en lugar de inventarse un número. El orden de resolución es: copia del viaje → fila vigente del maestro → porcentaje por defecto de la empresa.
5. **El combustible y los gastos pueden imputarse opcionalmente a un tramo.**
6. **Si un costo no se imputa a un tramo, suma al viaje pero no al margen del tramo.** No se prorratea automáticamente.
7. **El margen del viaje incluye todos los costos del viaje**, estén o no asignados a un tramo.
8. **La caja inicial, los anticipos, los adelantos de sueldo y las devoluciones no son costo del viaje.** La caja inicial, los anticipos y los adelantos de sueldo (tipo interno `RETIRO`) son dinero entregado al chofer y afectan el saldo por rendir y la liquidación; las devoluciones reducen ese saldo.
9. **El cierre del viaje requiere km de regreso y fecha de regreso.** Genera una lectura del equipo con origen `VIAJE`.
10. **El viaje finalizado conserva su historial y no se edita.** Las correcciones se hacen con ajustes o reversiones auditadas.
11. **No se migra la cuenta corriente legacy como libro operativo.** El análisis del backup concluyó que no reconcilia. La cuenta nueva se implementa limpia; la historia legacy queda de solo lectura.
12. **La fecha estimada de regreso al iniciar un viaje es opcional.** Si no se informa, el equipo y los choferes asignados siguen ocupados para la detección de conflictos hasta registrar el regreso real.
13. **La liquidación para el chofer se imprime en un PDF separado del resumen interno.** Incluye comisión, haberes, reintegros y rendición de caja; no muestra margen ni rentabilidad de la empresa.
14. **Los fletes son opcionales mientras el viaje está abierto.** Un tramo puede cargarse sin flete de facturación o de liquidación y completarse después. Al cerrar el viaje, todos los tramos deben tener flete de liquidación; el de facturación puede cargarse después (regla 24).
15. **Un viaje PLANIFICADO o EN_CURSO se puede editar.** Se pueden corregir fechas, odómetro de salida, equipo, choferes, porcentajes, observaciones y tramos. Un viaje FINALIZADO o CANCELADO no se edita.
16. **El combustible se puede cargar sin precio.** Se registran los litros en el momento y el importe se completa después, desde la carga o desde la pantalla «Combustible sin precio», que junta las pendientes de todos los viajes. Mientras no tiene precio la carga cuenta para el consumo y no para el costo ni el margen. Es la única excepción a la decisión 10: en un viaje FINALIZADO se puede agregar el precio que faltaba (nunca cambiar uno ya cargado), queda auditado con acción `PRECIO`. En un viaje CANCELADO no.
17. **El módulo de Combustible de la plataforma no tiene tabla propia: muestra `viaje_operativo_combustible`.** La carga de combustible pertenece al viaje (entidad hija del agregado `Viaje`), así que el módulo y la tabla tienen que decir lo mismo por construcción. El módulo agrega la conciliación contra el sensor del tanque, que es un dato gerencial y solo se muestra con permiso `gerencial.flota.ver`. El historial importado del ERP (`viaje_combustible`) queda separado: es de solo lectura y no alimenta el módulo.
18. **El gasoil de la cámara fría y la urea no se suman al consumo del camión.** Cada carga declara `destino`: `TRACTOR` (por defecto), `CAMARA_FRIA` o `UREA`. Los litros de cámara fría y de urea suman al costo, al importe y al margen, pero los L/100 km, el rendimiento y el promedio de la flota se calculan **sólo** con las cargas `TRACTOR`; la conciliación contra el sensor del tanque también las ignora. Las cargas históricas quedan como `TRACTOR` porque el circuito anterior no distinguía destinos, y el módulo muestra los litros de cámara fría y urea por separado para costearlos.
19. **La pantalla del viaje no muestra el resultado de la empresa (02/12/2026).** Con esa pantalla se liquida al chofer, así que no lleva margen, costo operativo, costos asignados o sin asignar ni el resumen PDF interno. Sí conserva lo que se carga desde ella: el flete de facturación del tramo y el importe de cada carga de combustible. El resultado vive en «Resultado para la empresa» (`/viajes/operativos/{id}/resultado-empresa`), con facturación, costos, comisión, margen total y por tramo, indicadores por km y el resumen PDF. Esa pantalla y el resumen PDF exigen `viajes.economico.ver`; en la instalación estándar lo tienen Administrador y Gerencial, no el Responsable de mantenimiento. **Reemplazada en parte por la regla 21 (26/12/2026):** el flete de facturación ya no se carga ni se muestra en la pantalla del viaje.
20. **El reporte de consumos de la tarjeta se importa desde la ficha del viaje (03/12/2026).** El operador sube el XLSX «ReporteConsumos» con `viajes.operar`, ve una vista previa y confirma recién entonces. Entran sólo las filas cuya patente coincide con el tractor del viaje y cuya fecha cae dentro del viaje (para un viaje en curso, hasta hoy). El importe cargado es el **total YER** liquidado por la tarjeta; el PVP de surtidor no se usa. El **odómetro del reporte no se importa**: en estos archivos viene con valores de la tarjeta, no del tablero, y contaminaría el consumo. El remito se guarda como comprobante; el extracto no se usa como clave porque puede repetirse en dos cargas del mismo día. Una carga ya existente se detecta por remito o por fecha+litros+importe y se omite, nunca se duplica. El destino se infiere del producto (`UREA`/`AdBlue` → urea; `DIESEL`/`GASOIL` → camión); un producto desconocido o una moneda distinta de ARS queda para revisión y no se importa. El archivo se guarda en almacenamiento privado y se borra al confirmar, cancelar o vencer.
21. **El flete de facturación no se ve en la pantalla del viaje (26/12/2026).** El alta, el detalle, la edición y la corrección de tramos muestran y reciben solo el flete de liquidación del chofer. El servidor no envía el importe, la moneda ni la cotización de facturación a esa pantalla, para ningún usuario, y descarta esos campos si llegan en el formulario; al editar o corregir conserva los guardados. El flete de facturación se ve y se carga en «Resultado para la empresa» con `viajes.economico.ver` (`POST /viajes/operativos/{id}/tramos/{lid}/flete-facturacion`): en un viaje finalizado, cambiar un importe ya cargado pide motivo, y se bloquea con comprobante vigente o cargo formalizado. El panel de cierre muestra el importe solo con ese permiso. El cierre del viaje exige solo el de liquidación (regla 24).
22. **Rentabilidad y la facturación del historial importado exigen permiso económico (26/12/2026).** `/viajes/rentabilidad` requiere `viajes.ver` y `viajes.economico.ver` en ruta, caso de uso, menú e Informes. El detalle del historial (`/viajes/{id}`) sigue visible con `viajes.ver`, pero sin ese permiso el servidor no envía precio, importes, % de facturación ni cobro de los tramos, ni los comprobantes asociados.
23. **La facturación al cliente vive solo en «Resultado para la empresa» (26/12/2026).** Ahí están el estado, los comprobantes y los botones para facturar los tramos. El listado de viajes no informa el estado de facturación para ningún rol. El panel «Cierre del viaje» no factura: con `viajes.economico.ver` avisa si falta facturar y enlaza al resultado; sin ese permiso el servidor no manda nada de facturación. La fecha de fin de los tramos se sigue cargando en el panel.
24. **El viaje se cierra sin el flete de facturación (26/12/2026).** Quien opera viajes no ve ese importe, así que no puede depender de él para cerrar. El cierre exige flete de liquidación y fecha de fin en todos los tramos. La empresa carga el flete de facturación en «Resultado para la empresa», antes o después del cierre, y lo puede modificar las veces que haga falta, porque muchas veces depende de un memo que el cliente emite después. La primera carga no pide motivo; modificarlo con el viaje finalizado, sí. La liquidación pagada no lo bloquea, porque no cambia; un comprobante o un cargo formalizado al cliente, sí. Mientras falte, el resultado y el margen del viaje quedan «sin datos suficientes».

---

## 6. Modelo de dominio

### 6.1 Agregado Viaje

El viaje es la raíz de consistencia. Contiene:

- Identidad: empresa, sucursal, número correlativo.
- Estado: `PLANIFICADO`, `EN_CURSO`, `FINALIZADO`, `CANCELADO`.
- Fechas planificadas y reales de salida y regreso; la fecha estimada de regreso puede quedar vacía.
- Km de salida y regreso.
- Asignaciones: tractor, composición de semirremolques (hasta 3: bitrén o tridem) y choferes.
- Tramos.
- Observaciones y motivo de cancelación.
- Snapshots de cierre: facturado, costo, comisión, liquidación y margen.

### 6.2 Entidades hijas

| Entidad | Responsabilidad |
|---|---|
| `TripAssignment` | Equipo o chofer asignado, vigencia, motivo y porcentaje de liquidación del chofer. |
| `TripLeg` (nuevo) | Tramo con origen, destino, cliente, km, flete de facturación y flete de liquidación. |
| `TripFuelLoad` | Carga de combustible, con moneda, cotización, importe ARS y tramo opcional. |
| `TripExpense` | Gasto del viaje, con moneda, cotización, importe ARS, pagador y tramo opcional. |
| `TripLedgerEntry` (nuevo) | Movimiento de cuenta corriente: adelanto, devolución, gasto a favor, otro haber o ajuste. |
| `TripOtherEarning` (nuevo) | Otros haberes del viaje, separados de la cuenta corriente para poder mostrarlos como en la pantalla legacy. |
| `TripLogbookEntry` (nuevo) | Etapa del diario de bordo: llegada, salida, franquicia de horas y corrección manual de días. Calcula los días de estadía y genera el haber vinculado. |
| `TripSettlement` (nuevo, fase 2) | Liquidación calculada, con estado, aprobación y pagos. |

### 6.3 Invariantes

- El viaje necesita empresa, sucursal, número y al menos un chofer.
- El porcentaje de liquidación debe estar entre 0 y 100.
- El flete de facturación y el de liquidación no pueden ser negativos. Mientras el viaje está abierto pueden ser nulos; al cerrar, todos los tramos deben tener flete de liquidación.
- Un viaje PLANIFICADO o EN_CURSO se puede editar. Un viaje FINALIZADO o CANCELADO no se modifica.
- La suma de los tramos no puede quedar vacía al cerrar.
- El km de regreso no puede ser menor al km de salida.
- La fecha de regreso no puede ser anterior a la de salida.
- Si se informa una fecha estimada de regreso, no puede ser anterior a la salida. Un viaje activo sin estimación sigue ocupando sus asignaciones hasta registrar el regreso real.
- Un tramo pertenece al mismo viaje, empresa y sucursal.
- Un costo imputado a un tramo debe pertenecer al mismo viaje, empresa y sucursal.
- Los importes monetarios usan `DECIMAL`, nunca `FLOAT`.
- La liquidación final se calcula una vez al cerrar y queda guardada como snapshot.
- Un viaje finalizado no se modifica; se corrige con movimientos o reversiones.

### 6.4 Transiciones de estado

| Desde | Acción | Hacia | Reglas |
|---|---|---|---|
| — | Crear / planificar | `PLANIFICADO` | Número, empresa, sucursal, chofer y tramos mínimos. |
| `PLANIFICADO` | Abrir / iniciar | `EN_CURSO` | Fecha real y km de salida obligatorios. |
| `PLANIFICADO` | Cancelar | `CANCELADO` | Motivo obligatorio. |
| `EN_CURSO` | Cerrar | `FINALIZADO` | Fecha y km de regreso; lectura generada; resumen económico. |
| `EN_CURSO` | Cancelar | `CANCELADO` | Motivo obligatorio. Es la anulación de un viaje cargado por error o duplicado: no generó lectura ni liquidación, conserva su historial y libera equipo y chofer. Decisión de Oscar del 20/11/2026. |
| `FINALIZADO` | Cancelar | — | No permitido: ya generó la lectura del equipo. Se corrige con movimientos o reversiones. |

**Anulación de tramos (20/11/2026).** Un tramo de un viaje `PLANIFICADO` o `EN_CURSO` se puede anular con motivo obligatorio. No se borra: guarda `anulado_at`, `anulado_por` y `motivo_anulacion`, y queda en la auditoría con acción `ANULACION`. Un tramo anulado no cuenta en fletes, comisión, margen, liquidación del chofer, tablero ni cuenta corriente de clientes, no bloquea el cierre por fletes faltantes, no define el regreso estimado, no se edita y no recibe costos. Si tiene combustible o gastos imputados, primero hay que pasarlos a otro tramo o dejarlos sin tramo. En la pantalla del viaje los tramos anulados se listan aparte.

---

## 7. Modelo de datos propuesto

### 7.1 Tabla nueva: `viaje_operativo_tramos`

| Columna | Tipo | Regla |
|---|---|---|
| `id` | INT UNSIGNED AI | PK |
| `viaje_id` | INT UNSIGNED | FK a `viajes_operativos` |
| `empresa_id` | INT UNSIGNED | Scope |
| `sucursal_id` | INT UNSIGNED | Scope |
| `orden` | INT UNSIGNED | Consecutivo desde 1 |
| `codigo_origen_destino` | INT UNSIGNED NULL | Código de ruta del sistema anterior, si se conoce |
| `localidad_origen_id` / `localidad_destino_id` | INT UNSIGNED NULL | Referencias al maestro geográfico `localidades` |
| `cliente_id` | INT UNSIGNED | Un cliente asociado al tramo |
| `origen` / `destino` | VARCHAR(200) | Nombre conservado para mostrar e imprimir |
| `km` | DECIMAL(14,2) NULL | Kilómetros informados |
| `toneladas` | DECIMAL(14,2) NULL | Toneladas informadas |
| `moneda` | CHAR(3) | Default `ARS` |
| `cotizacion` | DECIMAL(18,6) | Default 1 |
| `flete_facturacion` | DECIMAL(18,4) NULL | Importe en moneda; puede quedar nulo mientras el viaje está abierto |
| `flete_facturacion_ars` | DECIMAL(18,4) NULL | Snapshot ARS; nulo si el flete no se informó |
| `flete_liquidacion` | DECIMAL(18,4) NULL | Importe en moneda; puede quedar nulo mientras el viaje está abierto |
| `flete_liquidacion_ars` | DECIMAL(18,4) NULL | Snapshot ARS; nulo si el flete no se informó |
| `comision_ars` | DECIMAL(18,4) | Calculada con el % del chofer |
| `observaciones` | VARCHAR(500) NULL | |
| `created_at` / `updated_at` | DATETIME | Auditoría |
| `created_by` / `updated_by` | INT NULL | Auditoría |

`comision_ars` y los importes ARS se calculan con el porcentaje vigente del viaje y se congelan al cerrar. Mientras el viaje está abierto se recalculan al vuelo; no se considera un dato definitivo hasta el cierre.

Índices:

- Único `(viaje_id, orden)`.
- `(empresa_id, sucursal_id)`.
- `(empresa_id, cliente_id)`.
- FK `viaje_id` a `viajes_operativos` con `ON DELETE CASCADE`.
- FK `empresa_id` a `empresas`.
- FK `cliente_id` a `clientes`.

### 7.2 Modificaciones a tablas existentes

| Tabla | Cambio |
|---|---|
| `viaje_operativo_combustible` | Agregar `tramo_id` nullable, FK al tramo del mismo viaje. |
| `viaje_operativo_gastos` | Agregar `tramo_id` nullable y `pagado_por` (`EMPRESA`, `CHOFER`, `CAJA`). Conservar `pagado_de_caja` durante la transición. |
| `viaje_operativo_asignaciones` | Ya tiene `porcentaje_liquidacion`. Agregar `es_responsable_liquidacion` si se decide un chofer principal. |
| `viajes_operativos` | Agregar snapshots de cierre: `facturado_ars`, `combustible_ars`, `gastos_ars`, `comision_ars`, `otros_haberes_ars`, `liquidacion_ars`, `margen_ars`, `cerrado_at`, `cerrado_by`. |

### 7.3 Tabla nueva: `viaje_operativo_cuenta_corriente`

Libro único de movimientos entre empresa y chofer.

| Columna | Tipo | Regla |
|---|---|---|
| `id` | INT UNSIGNED AI | PK |
| `viaje_id` | INT UNSIGNED | FK |
| `empresa_id` / `sucursal_id` | INT UNSIGNED | Scope |
| `empleado_id` | INT UNSIGNED | Chofer |
| `fecha` | DATETIME | Fecha del movimiento |
| `tipo` | VARCHAR(30) | `ADELANTO`, `DEVOLUCION`, `GASTO_CHOFER`, `AJUSTE` |
| `concepto` | VARCHAR(120) | Texto legible |
| `descripcion` | VARCHAR(500) NULL | Detalle |
| `debito` | DECIMAL(18,4) | A favor de la empresa |
| `credito` | DECIMAL(18,4) | A favor del chofer |
| `moneda` | CHAR(3) | Moneda original |
| `cotizacion` | DECIMAL(18,6) | Cotización aplicada |
| `importe_ars` | DECIMAL(18,4) | Snapshot |
| `origen` | VARCHAR(20) | `MANUAL`, `CAJA`, `GASTO`, `AJUSTE` |
| `referencia_id` | INT NULL | Vínculo con caja/gasto |
| `created_at` / `created_by` | DATETIME / INT | Auditoría |

Regla de saldo:

```text
saldo = suma(creditos) − suma(debitos)
saldo > 0  -> la empresa le debe al chofer
saldo < 0  -> el chofer le debe a la empresa
```

### 7.4 Tabla nueva: `viaje_operativo_otros_haberes`

| Columna | Tipo |
|---|---|
| `id` | INT UNSIGNED AI |
| `viaje_id` / `empresa_id` / `sucursal_id` | INT UNSIGNED |
| `empleado_id` | INT UNSIGNED |
| `fecha` | DATE |
| `concepto` | VARCHAR(120) |
| `importe` / `importe_ars` | DECIMAL(18,4) |
| `moneda` / `cotizacion` | CHAR(3) / DECIMAL(18,6) |
| `observaciones` | VARCHAR(500) NULL |
| `created_at` / `created_by` | Auditoría |

### 7.5 Tabla opcional fase 2: `viaje_operativo_liquidaciones`

Para aprobar, pagar y auditar la liquidación:

| Columna | Tipo |
|---|---|
| `id` | INT UNSIGNED AI |
| `viaje_id` / `empresa_id` / `sucursal_id` | INT UNSIGNED |
| `empleado_id` | INT UNSIGNED |
| `fecha` | DATETIME |
| `porcentaje` | DECIMAL(5,2) |
| `base_liquidacion_ars` | DECIMAL(18,4) |
| `comision_ars` | DECIMAL(18,4) |
| `otros_haberes_ars` | DECIMAL(18,4) |
| `gastos_favor_ars` | DECIMAL(18,4) |
| `adelantos_ars` | DECIMAL(18,4) |
| `devoluciones_ars` | DECIMAL(18,4) |
| `ajustes_ars` | DECIMAL(18,4) |
| `total_ars` | DECIMAL(18,4) |
| `estado` | `BORRADOR`, `CALCULADA`, `APROBADA`, `PAGADA`, `ANULADA` |
| `observaciones` | VARCHAR(500) NULL |

### 7.6 Tabla implementada: `viajes_conceptos`

Catálogo por empresa para cargar gastos y haberes con cantidad.

| Columna | Tipo | Regla |
|---|---|---|
| `id` | INT UNSIGNED AI | PK |
| `empresa_id` | INT UNSIGNED | Scope obligatorio |
| `nombre` | VARCHAR(120) | Único por empresa |
| `categoria` | VARCHAR(20) | `GASTO`, `HABER` o `AMBOS` |
| `unidad` | VARCHAR(20) | `DIA`, `UNIDAD` o `FIJO` |
| `importe_unitario` | DECIMAL(18,4) | Mayor o igual a cero |
| `moneda` | CHAR(3) | Default `ARS` |
| `permite_editar_importe` | TINYINT(1) | Default 1 |
| `activo` | TINYINT(1) | Default 1 |

`viaje_operativo_gastos` y `viaje_operativo_otros_haberes` agregan `concepto_id` nullable, `cantidad` `DECIMAL(10,2)` e `importe_unitario` `DECIMAL(18,4)` como snapshot.

### 7.7 Tabla implementada: `viaje_operativo_diario_bordo`

Registra las ventanas de espera del viaje y genera el haber de estadía.

| Columna | Tipo | Regla |
|---|---|---|
| `id` | INT UNSIGNED AI | PK |
| `viaje_id` | INT UNSIGNED | FK al viaje |
| `empresa_id` / `sucursal_id` | INT UNSIGNED | Scope obligatorio |
| `empleado_id` | INT UNSIGNED | Chofer asignado al viaje |
| `concepto_id` | INT UNSIGNED | Concepto de haber con unidad `DIA` |
| `tipo` | VARCHAR(20) | `CARGA`, `FRONTERA` o `CLIENTE` |
| `orden` | INT UNSIGNED | Consecutivo por viaje |
| `ubicacion` | VARCHAR(200) | Frontera, planta o cliente |
| `llegada` | DATETIME | Fecha de llegada a la etapa |
| `salida` | DATETIME NULL | Fecha de salida; nula mientras espera |
| `horas_libres` | INT UNSIGNED | Franquicia de esa etapa, default 48 |
| `dias_calculados` | DECIMAL(10,2) NULL | Diferencia de fechas menos franquicia |
| `dias_ajustados` | DECIMAL(10,2) NULL | Corrección manual de días |
| `motivo_ajuste` | VARCHAR(500) NULL | Obligatorio si corrige los días |
| `observaciones` | VARCHAR(500) NULL | |
| Auditoría | — | `created_at/by`, `updated_at/by`, `deleted_at/by` |

`viaje_operativo_otros_haberes` agrega `diario_bordo_id` nullable, con FK a esta tabla. Cada etapa genera como máximo un haber vinculado; si los días quedan en cero, el haber se da de baja lógica.

Reglas:

- Los días se calculan por **diferencia de fechas**: `(salida - llegada)`, no por día calendario inclusivo.
- La franquicia es **por etapa**: cada frontera descuenta sus propias 48 h (configurables en la etapa).
- `dias_calculados = max(0, diferencia_días - horas_libres / 24)`.
- El operador puede corregir los días; si el valor difiere del calculado, el motivo es obligatorio.
- El importe del haber se calcula como `dias_liquidados × importe_unitario` del concepto.
- El haber generado no se edita ni se quita desde Otros haberes: se corrige desde el diario de bordo.

---

## 8. Reglas de cálculo

### 8.1 Comisión

```text
comision_tramo = flete_liquidacion_tramo × (porcentaje_chofer / 100)
comision_viaje = suma(comision_tramo)
```

El porcentaje se toma del maestro de choferes al crear el viaje, se copia al viaje y se puede modificar mientras el viaje esté `PLANIFICADO` o `EN_CURSO`. Al cerrar queda congelado.

### 8.2 Margen por tramo

```text
costos_asignados_tramo = combustible_tramo + gastos_tramo
margen_tramo = flete_facturacion_tramo − costos_asignados_tramo − comision_tramo
margen_tramo_pct = margen_tramo / flete_facturacion_tramo × 100
```

Si no hay flete de facturación, el margen no se muestra como número: `SIN DATOS SUFICIENTES`.

### 8.3 Margen del viaje

```text
combustible_total = suma(combustible del viaje)
gastos_total = suma(gastos del viaje)
comision_total = suma(comisiones)
otros_haberes_total = suma(otros haberes)
costo_viaje = combustible_total + gastos_total + comision_total + otros_haberes_total
margen_viaje = facturado_total − costo_viaje
margen_viaje_pct = margen_viaje / facturado_total × 100
```

El margen del viaje incluye los costos asignados y los no asignados. Para conciliar:

```text
suma(margen_tramo) − costos_sin_asignar − otros_haberes = margen_viaje
```

Se debe mostrar por separado "costos sin asignar" para que la conciliación sea visible.

### 8.4 Liquidación final del chofer

```text
comision
+ otros_haberes
+ gastos pagados por el chofer
+ devoluciones
− adelantos
± ajustes
= total a liquidar
```

Los gastos pagados por el chofer son un crédito a su favor. Los gastos pagados por la empresa no generan crédito. Los gastos pagados con la caja del viaje consumen el adelanto y se registran como crédito dentro de la cuenta corriente.

### 8.5 Redondeo y moneda

- Importes persistidos como `DECIMAL(18,4)`.
- Cotización `DECIMAL(18,6)`.
- Se conserva siempre el importe original, la moneda, la cotización y el importe ARS.
- Los totales se redondean una sola vez al final, a 2 decimales para mostrar.
- No se recalculan movimientos históricos cuando cambia una cotización.
- Si un dato mínimo falta, se muestra `SIN DATOS SUFICIENTES`; no se asume cero.

### 8.6 Múltiples choferes

El modelo actual permite varios choferes por viaje. Para la liquidación se debe definir una de estas reglas:

- **A (recomendada para v1):** un chofer responsable de la liquidación. Los demás son operativos y no reciben comisión en este viaje.
- **B:** cada chofer tiene su porcentaje y su base de liquidación se reparte por kilómetros o días de relevo.
- **C:** cada chofer liquida su propia cuenta corriente y su propia comisión por tramo.

Hasta que se defina, el sistema debe mostrar la liquidación solo si hay un chofer responsable; si hay varios, muestra `SIN DATOS SUFICIENTES` y explica que falta la regla de reparto.

### 8.7 Concepto, cantidad e importe (implementado)

```text
importe = cantidad × importe_unitario
```

- El concepto debe pertenecer a la empresa y estar activo.
- Los gastos aceptan conceptos `GASTO` o `AMBOS`; los haberes, `HABER` o `AMBOS`.
- Si `permite_editar_importe = 0`, el servidor ignora el importe enviado y calcula `cantidad × importe_unitario`.
- Se guarda un snapshot de `concepto_id`, `cantidad` e `importe_unitario` para no recalcular la historia.
- Las estadías se cargan como otros haberes: concepto "Estadía Sider" o "Estadía Cámara de frío" por la cantidad de días.

### 8.8 Estadía desde el diario de bordo (implementado)

```text
diferencia_dias = fecha_salida − fecha_llegada        (por diferencia de fechas)
franquicia_dias = horas_libres / 24                   (48 h = 2 días por etapa)
dias_calculados = max(0, diferencia_dias − franquicia_dias)
dias_liquidados = dias_ajustados ?? dias_calculados
importe = dias_liquidados × importe_unitario
```

- La franquicia se aplica **por etapa**: carga, cada frontera y cliente tienen su propia franquicia.
- Si la diferencia no supera la franquicia, los días quedan en cero y no se genera haber.
- La corrección manual de días exige motivo y queda auditada.
- Al guardar la etapa, el haber se crea o actualiza automáticamente; al quitarla, se da de baja lógica.
- El haber generado queda marcado con `diario_bordo_id` y no se edita desde Otros haberes.

---

## 9. Casos de uso

| Caso de uso | Actor | Resultado |
|---|---|---|
| `AbrirViaje` | Administración / operaciones | Crea el viaje, número, asignaciones, % y km de salida. |
| `AgregarTramo` | Administración / operaciones | Agrega un tramo con dos fletes y moneda. |
| `IniciarViaje` | Administración / operaciones | Pasa a En curso, registra fecha real y km de salida. |
| `RegistrarCombustible` | Administración / operaciones | Carga litros, importe, moneda y tramo opcional. |
| `RegistrarGasto` | Administración / operaciones | Carga gasto, pagador y tramo opcional. |
| `RegistrarMovimientoCuentaCorriente` | Administración / operaciones | Registra adelanto, devolución, gasto a favor o ajuste. |
| `RegistrarOtroHaber` | Administración / operaciones | Registra un haber adicional del viaje. |
| `RegistrarEtapaDiarioBordo` | Administración / operaciones | Registra llegada, salida y franquicia de una etapa; calcula los días y genera el haber de estadía. |
| `CorregirEtapaDiarioBordo` | Administración / operaciones | Ajusta fechas o días con motivo y recalcula el haber vinculado. |
| `CerrarViaje` | Administración / operaciones | Registra fecha y km de regreso, genera lectura, congela la liquidación. |
| `ConsultarLiquidacion` | Administración / operaciones | Muestra comisión, haberes, gastos a favor, adelantos y total. |
| `ConsultarMargen` | Administración / operaciones | Muestra margen por tramo y por viaje, con costos sin asignar. |
| `ListarViajesPorDominio` | Administración / operaciones | Filtra y agrupa los viajes por dominio y chofer. |
| `AprobarLiquidacion` | Responsable autorizado | Fase 2: aprueba la liquidación. |
| `RegistrarPagoLiquidacion` | Responsable autorizado | Fase 2: registra pagos parciales o totales. |

---

## 10. Pantallas y navegación

### 10.1 Gestión de viajes por dominio

```text
┌─────────────────────────────────────────────────────────────────────┐
│ Viajes · Gestión de viajes                                          │
│ [Nuevo viaje]   Dominio: [Todos ▾]  Chofer: [Todos ▾]  Estado: [▾]  │
├──────────────────┬──────────────────────────────────────────────────┤
│ Dominios         │ Viajes                                           │
│ ● Todos          │ Nro  Salida     Regreso    Chofer     Km   Margen│
│ ○ AC 532 DD      │ 110  15/10/26   18/10/26   Montiel   4.321  ...  │
│ ○ AB 499 OK      │ 109  12/10/26   14/10/26   Otro      3.980  ...  │
│ ○ AA PRUEBA      │ ...                                              │
├──────────────────┴──────────────────────────────────────────────────┤
│ Abiertos 2 · Facturado $... · Costo $... · Margen $...              │
└─────────────────────────────────────────────────────────────────────┘
```

Reglas:

- "Todos" muestra todos los viajes de la empresa y sucursales autorizadas.
- Al elegir un dominio, se filtran los viajes de ese equipo.
- El chofer se puede filtrar dentro del dominio.
- La **patente** se filtra con un combo con búsqueda: se escribe parte de la patente y se elige de
  las que existen en el parque; no se aceptan valores libres.
- El **orden** es por fecha de salida (real si existe, planificada si no) y se puede cambiar entre
  "Más recientes primero" y "Más antiguos primero".
- La lista muestra margen solo si hay datos suficientes.
- Desde cada fila se abre el detalle del viaje.
- La columna **Estado** distingue el estado persistido del viaje de la situación del recorrido:
  cuando todos los tramos tienen fecha de fin, se agrega la marca "Recorrido cerrado" y, si el
  viaje sigue En curso, "Falta cerrar el viaje".

### 10.2 Nuevo / abrir viaje

```text
┌ Datos del viaje ────────────────────────────────────────────────────┐
│ Empresa: PAWLUK DUBLIN MARIELA ELISA                                │
│ Dominio: [AC 532 DD ▾]     Nro: #110 (se confirma al guardar)       │
│ Fecha salida: [21/10/2026]   Km salida: [102.896]             │
│ Chofer: [Montiel, Rodrigo ▾]       % liquidación: [14,00]           │
│ Sucursal: [Argentina ▾]            Acoplado: [AC 222 AC ▾]          │
├ Tramos ─────────────────────────────────────────────────────────────┤
│ # Ruta ant. Localidad origen → destino  Cliente  Km/Tns Fact.     │
│ 1 947       AMEPRE BR → BUENOS AIRES ARG 324      —      3.850.000 │
│ 2 154       Zárate → Córdoba             4        —      1.291.784 │
│ [+ Agregar tramo]                                                   │
├─────────────────────────────────────────────────────────────────────┤
│ [Iniciar viaje]                                                    │
└─────────────────────────────────────────────────────────────────────┘
```

Reglas:

- Al elegir el dominio se completa empresa, sucursal, chofer, % y último km.
- El % se puede editar antes de guardar.
- Cada tramo selecciona una localidad de origen y otra de destino desde `localidades`, un solo cliente y sus fletes separados. Se persisten los IDs para que los reportes puedan agrupar salidas por localidad; se conservan nombres para mostrar e imprimir.
- La búsqueda de localidades es remota y devuelve coincidencias mientras se escribe; no carga el catálogo completo en el navegador. Los resultados muestran localidad, contexto administrativo, provincia/departamento y país para distinguir nombres repetidos. El catálogo se importa globalmente para Argentina, Brasil, Chile y Uruguay desde Administración global. El buscador ofrece el catálogo principal: una entrada por provincia en Argentina, las 200 ciudades brasileñas de 150.000 habitantes o más, las ciudades chilenas y las localidades censales uruguayas. El resto del catálogo se conserva para historial, equivalencias y viajes ya cargados, pero no se ofrece para tramos nuevos.
- El código del sistema anterior es opcional. Kilómetros y toneladas son datos opcionales y no se infieren desde ese código.
- Las paradas operativas son hitos separados y no reemplazan los tramos de flete.
- Una futura distancia estimada de ruta basada en OSM debe quedar separada de los kilómetros reales medidos por odómetro.
- El viaje se registra aprobado y ya iniciado: se pide fecha real y km de salida, y queda En curso al guardar.
- El alta **no pide fecha estimada de regreso**. Es un dato derivado: el sistema lo mantiene con la
  fecha del último tramo cerrado (`fecha_regreso_planificada`), y se puede ver en el detalle como
  "Regreso estimado (último tramo)". Pedirla al cargar generaba fechas que contradecían al
  recorrido real.

### 10.3 Viaje en curso

```text
┌ Viaje #110 · AC 532 DD · EN CURSO ──────────────────────────────────┐
│ Salida 15/10 · Km 102.896 · Chofer Montiel · 14%               │
│ [Tramos] [Combustible] [Gastos] [Cuenta corriente] [Resumen]        │
├ Resumen económico ──────────────────────────────────────────────────┤
│ Facturado              $1.600.000                                   │
│ Comisión (14%)         $  182.000                                   │
│ Combustible            $  320.000                                   │
│ Gastos                 $   80.000                                   │
│ Otros haberes          $   20.000                                   │
│ Costos sin asignar     $        0                                   │
│ Margen del viaje       $  998.000  (62,4%)                          │
│ Liquidación chofer     $  112.000                                   │
├ Acciones ───────────────────────────────────────────────────────────┤
│ [Cerrar viaje]                                                      │
└─────────────────────────────────────────────────────────────────────┘
```

Tabs:

- **Tramos:** tabla con origen, destino, km, facturación, liquidación, comisión, costos asignados y margen.
- **Combustible:** carga y listado; selector de tramo opcional; importación del reporte de consumos de la tarjeta con vista previa y confirmación.
- **Gastos:** carga y listado; selector de tramo opcional y pagador.
- **Cuenta corriente:** movimientos, saldo y filtros por tipo.
- **Diario de bordo:** grilla de carga, fronteras y cliente; llegada, salida, franquicia, días calculados, corrección y haber generado.
- **Resumen:** liquidación, margen y conciliación.

### 10.4 Cerrar viaje

```text
┌ Cerrar viaje #110 ──────────────────────────────────────────────────┐
│ Fecha de regreso: [18/10/2026]   Km regreso: [107.217]        │
│ Km recorridos: 4.321                                                │
│                                                                     │
│ ⚠ No hay cargas de combustible. Confirmá si corresponde.            │
│ ⚠ Hay 1 gasto sin tramo asignado.                                   │
│                                                                     │
│ Facturado $1.600.000 · Costo $602.000 · Margen $998.000             │
│ Liquidación chofer $112.000                                         │
│                                                                     │
│ [Cancelar]                    [Cerrar y generar lectura]            │
└─────────────────────────────────────────────────────────────────────┘
```

Reglas:

- La fecha y el km de regreso son obligatorios.
- El km de regreso no puede ser menor al de salida.
- No se puede cerrar si algún tramo no tiene flete de liquidación. La falta del de facturación no impide cerrar.
- Se muestran advertencias si faltan combustible o gastos, pero no se bloquea el cierre si el usuario confirma.
- Al cerrar se genera una lectura del equipo con origen `VIAJE`.
- Se guardan los snapshots de facturación, costo, comisión, liquidación y margen.
- Cuando el recorrido ya terminó (todos los tramos con `fecha_fin`), el detalle muestra un aviso
  explícito y el formulario de cierre **precompleta** la fecha de regreso con la del último tramo
  cerrado y el km de regreso con el km actual del tractor. El operador puede corregir los valores.
  La sugerencia solo aparece cuando hay datos: no se propone km si el equipo no tiene lectura, ni
  fecha si el recorrido no terminó.
- El cierre es siempre manual: el sistema no cierra el viaje por su cuenta.
- **Km de regreso desde telemetría (20/11/2026).** Si el tractor tiene telemetría con kilometraje, la
  sugerencia es la última lectura de telemetría hasta el fin del día de regreso (hora local), aunque
  el camión haya seguido andando después. Sin telemetría, se usa la última lectura conocida del
  equipo. Solo se sugiere una lectura mayor que el odómetro de salida, y el texto de ayuda dice de
  dónde salió (`TripReturnOdometer`).
- **Consumo antes de cerrar (20/11/2026).** El formulario muestra el odómetro de salida, los km
  recorridos, los litros y el consumo que va a quedar, y se recalcula al cambiar el km de regreso.
  Si el consumo sale fuera de 20 a 60 L/100 km (`TripConsumption::TYPICAL_*`) o el regreso no supera
  la salida, avisa que se revisen los odómetros o las cargas. Avisa, no bloquea.
- **Viaje viejo que se cierra tarde (20/11/2026).** Si el camión ya tiene una lectura posterior mayor
  (por ejemplo, de un viaje más nuevo), la lectura del cierre se guarda como histórica y no baja el
  odómetro del equipo. Ver la excepción en la especificación del sistema (retrocesos).
- **Confirmación (20/11/2026).** Antes de enviar, pide confirmar el cierre con los km y el consumo,
  y aclara que el viaje ya no se va a poder editar.

### 10.5 Liquidación del chofer

```text
┌ Liquidación del chofer · Viaje #110 ────────────────────────────────┐
│ Comisión 14% sobre $1.300.000          $ 182.000                    │
│ Otros haberes                          $  20.000                    │
│ Gastos pagados por el chofer           $  80.000                    │
│ Adelantos                              $−200.000                    │
│ Devoluciones                           $  30.000                    │
│ Ajustes                                $       0                    │
│ Total a liquidar                       $ 112.000                    │
│                                                                     │
│ [Aprobar]  [Registrar pago]  [Imprimir]                             │
└─────────────────────────────────────────────────────────────────────┘
```

### 10.6 Historial legacy
Se conserva como está: solo lectura, con viajes, tramos, combustible, gastos, cuenta corriente, comprobantes y otros haberes importados. No se recalcula ni se mezcla con el circuito nuevo.

### 10.7 Módulo de Combustible (operativo)

```text
┌ Combustible ───────────────────────────────────────────────────────────┐
│ [Combustible] [Conciliación con el sensor]                             │
├─────────────────────────────────────────────────────────────────────────┤
│ Desde [__] Hasta [__] Camión [Todos ▾]        [Aplicar] [Limpiar]      │
├─────────────────────────────────────────────────────────────────────────┤
│ Litros cargados │ Importe │ Consumo promedio │ Viajes sin combustible  │
│ 2.812 L         │ $...    │ 39,5 L/100 km     │ 39                     │
│                 │         │ 1 viaje medido    │                         │
├─────────────────────────────────────────────────────────────────────────┤
│ Fecha     │ Camión   │ Viaje │ Litros │ Importe │ Km │ Consumo │ Acción│
│ 30/10/26  │ ONN137   │ #21   │ 2.812  │ $...   │...│ 39,5    │[...]  │
└─────────────────────────────────────────────────────────────────────────┘
```

Reglas:

- La pantalla es la del **trabajo diario**: qué se cargó en cada viaje, cuánto consume y
  qué falta cargar. Lee la tabla de cargas del viaje (`viaje_operativo_combustible`),
  la misma que usa la conciliación: módulo y tabla no pueden discrepar.
- El **período** se filtra por fechas (desde/hasta) y por **camión**. El camión se elige
  con un combo con búsqueda: se escribe parte de la patente y se elige de las que
  existen; no se aceptan valores libres.
- Entra un viaje que **empezó antes del final del período y terminó después del inicio**,
  o que sigue en curso: un viaje abierto de hace 40 días sigue consumiendo hoy.
- El **consumo promedio** se calcula con lo declarado **al camión** (litros `TRACTOR`
  sobre kilómetros; la cámara fría y la urea van aparte) de los viajes que se pueden
  medir, con la **misma regla que el tablero de viajes operativos**
  (`TripConsumption::litersPer100Km`), y muestra **cuántos viajes hay detrás**. Sin
  odómetro de salida y de regreso no hay consumo: se dice "Sin datos", nunca cero.
- Desde cada fila se puede **cargar el combustible que falta** (litros, importe, moneda,
  cotización, odómetro, estación, comprobante y observaciones) y **completar el importe**
  de las cargas que esperan su precio. Ambas operaciones exigen `viajes.operar` y son las
  mismas que se hacen desde la ficha del viaje: el módulo no tiene un modelo de
  combustible propio, sólo deja capturar más rápido lo que falta.
- Un viaje **finalizado** no admite cargas nuevas: de él sólo se completa el precio de
  las cargas que ya tiene.
- La **conciliación con el sensor del tanque** es un dato gerencial y va en su propia
  pestaña, visible sólo con `gerencial.flota.ver`. Sin ese permiso el módulo no la
  muestra: no se inventa una comparación.
- Cuando falta un dato se informa **el motivo** (regla 32): nunca un cero que parezca
  medido.

---

## 11. Permisos y aislamiento

- `viajes.ver`: consultar viajes, tramos, costos, liquidaciones y márgenes.
- `viajes.operar`: crear, abrir, iniciar, cargar costos y cerrar viajes.
- `viajes.liquidar` (nuevo, fase 2): aprobar y pagar liquidaciones.
- Rol **Liquidador de choferes** (26/12/2026): `viajes.ver`, `viajes.liquidacion_chofer.ver` y `viajes.liquidar`. No edita, cierra ni anula viajes ni ve datos de la empresa.
- `viajes.maestros.ver` / `viajes.maestros.editar`: catálogos.
- Toda consulta y comando valida `empresa_id` y `sucursal_id` contra el actor.
- No se aceptan IDs de otra empresa aunque vengan en el POST.
- Los costos y tramos validan que el viaje, el tramo y el cliente pertenezcan a la misma empresa y sucursal.
- El Superadministrador global no hereda permisos de operación de una empresa.

---

## 12. Migraciones y compatibilidad

### 12.1 Fase 1 — Circuito operativo y económico

1. Crear `viaje_operativo_tramos`.
2. Agregar `tramo_id` a `viaje_operativo_combustible` y `viaje_operativo_gastos`.
3. Agregar `pagado_por` a `viaje_operativo_gastos`.
4. Crear `viaje_operativo_cuenta_corriente`.
5. Crear `viaje_operativo_otros_haberes`.
6. Agregar snapshots de cierre a `viajes_operativos`.
7. Agregar permisos y rutas de cierre.
8. Migrar la UI de paradas a tramos; conservar paradas como hitos operativos.
9. Backfill: los viajes existentes quedan sin tramos y se muestran como `SIN DATOS SUFICIENTES` para margen.

### 12.2 Fase 2 — Liquidación y pagos

1. Crear `viaje_operativo_liquidaciones`.
2. Agregar estados, aprobación, pagos parciales y anulaciones.
3. Agregar permisos de liquidación.
4. Agregar impresión/exportación.

### 12.3 Compatibilidad legacy

- No se migra `t11`, `t12`, `t13` ni `t15/t16` como libro operativo.
- El histórico legacy sigue disponible en `/viajes` y `/viajes/rentabilidad`.
- La nueva cuenta corriente empieza desde cero por empresa.
- Si se necesita historia de cuenta corriente, se hace una conciliación aparte y se documenta el origen.

---

## 13. Pruebas y criterios de aceptación

### 13.1 Dominio

- El porcentaje aplicado es el del viaje, no el vigente al momento del cálculo.
- La comisión se calcula sobre el flete de liquidación.
- El margen por tramo usa solo costos asignados y la comisión del tramo.
- El margen del viaje usa todos los costos y muestra los no asignados.
- La liquidación suma comisión, haberes, gastos a favor, devoluciones y resta adelantos.
- El saldo de cuenta corriente respeta débitos y créditos.
- Km de regreso menor al de salida se rechaza.
- Cierre rechazado si algún tramo no tiene flete de liquidación; aceptado si solo falta el de facturación.
- Viaje finalizado no se edita.
- La estadía se calcula por diferencia de fechas y descuenta la franquicia de cada etapa.
- Una corrección manual de días sin motivo se rechaza.

### 13.2 Aplicación

- Crear viaje con uno o más tramos.
- Iniciar viaje con km de salida.
- Cargar combustible y gasto con y sin tramo.
- Cargar adelanto, devolución, gasto a favor y otro haber.
- Cargar una etapa del diario de bordo y generar el haber de estadía automáticamente.
- Corregir los días de una etapa con motivo y recalcular el haber.
- Cerrar viaje y generar lectura.
- Consultar margen por tramo y viaje.
- Consultar liquidación.
- Rechazar datos de otra empresa o sucursal.

### 13.3 Base de datos

- Migraciones desde cero y rollback.
- FKs compuestas por empresa.
- Índices por viaje, tramo, empresa y fecha.
- Importes `DECIMAL`, no `FLOAT`.
- Snapshots ARS consistentes.

### 13.4 HTTP/UI

- Rutas protegidas por permisos.
- CSRF en todos los POST.
- Formularios repueblan datos ante error.
- Mobile y escritorio.
- Mensajes humanos y accionables.
- `SIN DATOS SUFICIENTES` cuando falta información.

---

## 14. Riesgos y decisiones abiertas

| Tema | Estado | Recomendación |
|---|---|---|
| Múltiples choferes por viaje | Abierto | v1: un chofer responsable de la liquidación; el resto solo operativo. |
| Cierre con costos faltantes | Abierto | Advertencia con confirmación, no bloqueo duro. |
| Moneda de los fletes | Abierto | v1: ARS; dejar campos de moneda/cotización para no bloquear el futuro. |
| Otros haberes por tramo o por viaje | Abierto | v1: por viaje; si se necesita por tramo, agregar `tramo_id`. |
| Aprobación y pago de liquidación | Fase 2 | No mezclar con el cierre operativo. |
| Contabilizado / fecha contable | Fuera de alcance | No traer al circuito operativo salvo pedido explícito. |
| Datos legacy de cuenta corriente | No migrar | Implementar cuenta nueva y conciliar historia aparte. |
| Nombre de la pantalla | Abierto | “Gestión de viajes” y “Liquidaciones” en el módulo Viajes. |

---

## 15. Anexo: comparación legacy / nuevo

| Legacy | Nuevo |
|---|---|
| Dominios por empresa | Selector de dominio en Gestión de viajes. |
| Planilla de viajes | Listado con estado, chofer, km, facturado, costo y margen. |
| Agregar / modificar / borrar viaje | Crear, iniciar, cerrar y cancelar con trazabilidad. |
| Detalle de fletes | Tramos con flete de facturación y flete de liquidación. |
| Gasto de combustible | Combustible con tramo opcional y consumo. |
| Gastos del camión | Gastos con tramo opcional y pagador. |
| Cuenta corriente chofer | Libro único de movimientos con saldo. |
| Otros haberes chofer | Otros haberes del viaje. |
| Liquidación chofer | Liquidación calculada y congelada al cierre. |
| Contabilizado | Fuera de alcance operativo. |
| Rendimiento | Margen por tramo y por viaje, con costos sin asignar. |

---

## 16. Anexo: preguntas para validar con el cliente

1. ¿El viaje se abre y sale en el mismo acto o se permite planificarlo para otra fecha?
2. ¿Siempre hay un solo chofer responsable de la liquidación?
3. ¿Los fletes se cargan en ARS o puede haber tramos en otra moneda?
4. ¿Los otros haberes son por viaje o por tramo?
5. ¿El cierre debe bloquearse si no hay combustible o gastos, o alcanza con una advertencia?
6. ¿La liquidación se paga por viaje o se acumula por chofer/período?
7. ¿Se necesita imprimir la liquidación y el resumen del viaje? **Sí: se generan documentos separados para el chofer y para uso interno.**
8. ¿Qué dato de “contabilizado” usan hoy y quién lo completa?

---

## 17. Próximo paso sugerido

Validar este documento y, con las respuestas de la sección 16, implementar la Fase 1 en la rama de Viajes:

1. Tramos con dos fletes.
2. Imputación opcional de costos a tramo.
3. Cuenta corriente y otros haberes.
4. Cierre con km de regreso y lectura.
5. Margen por tramo y por viaje.
6. Liquidación del chofer.

La Fase 2 (aprobación y pagos de liquidación) queda para después de validar el circuito operativo.

---

## 18. Registro de revisión

| Fecha | Revisor | Decisión | Observaciones |
|---|---|---|---|
| 21/10/2026 | Mavis | Se documenta el circuito y se listan los diez puntos faltantes para la Fase 1. | Estado: borrador para evaluación. |
| 24/10/2026 | Mavis | Los diez puntos de la Fase 1 quedan implementados y cubiertos por pruebas. La cuenta corriente legacy se migra preservando, sin calcular saldos (D3). | 1478 pruebas, 0 fallos. 88 de dominio y aplicación de Viajes, 57 de base y feature, 28 de frontend. |
| 04/11/2026 | OpenCode | Se agrega el tablero de viajes operativos con viajes en curso, KPIs y gráficos; pasa a ser el acceso del módulo Viajes. El historial importado queda como entrada independiente. | 1545 pruebas PHP y 438 de frontend, sin fallos. |
| 06/11/2026 | OpenCode | Se agrega el diario de bordo: cálculo de estadías por diferencia de fechas con franquicia por etapa y generación automática del haber vinculado. | Migración `2026-11-06-130000`, dominio, aplicación, read model y UI. |
| 11/11/2026 | OpenCode | Los viajes abiertos se pueden editar y los fletes son opcionales hasta el cierre. | Migración `2026-11-11-090000`; edición de encabezado y tramos; cierre exige ambos fletes en todos los tramos. |
| 12/11/2026 | Mavis | Se atienden los pedidos de los videos del cliente: filtro por patente y orden por fecha, estado derivado de "recorrido cerrado" con aviso y prefill del cierre, y la fecha estimada de regreso pasa a ser dato derivado del último tramo. | Sin cambios de esquema ni migración. El cierre por flete faltante **no** se desbloquea: el cierre sigue siendo manual y exige odómetro de regreso. Ver `docs/BITACORA_2026-11-12_PEDIDOS_VIDEOS_VIAJES_OPERATIVOS.md`. |
| 18/11/2026 | Claude | Pedido de Carlos: cargar combustible sin importe y completar los precios más tarde, también con el viaje ya cerrado. | Migración `2026-11-18-120000` (importe e importe_ars nullable en `viaje_operativo_combustible`). Pantalla `viajes/operativos/combustible-sin-precio` con permiso `viajes.operar`. El tablero deja de sumar costos quitados (soft delete). |
| 20/11/2026 | Claude | Pedido de Carlos: resumen PDF con KPI también en curso (borrador); al cerrar, km de regreso sugerido por telemetría, consumo previo con aviso fuera de rango y confirmación. | Sin migraciones. `TripKpis`, `TripReturnOdometer`, puerto `TripOdometerTelemetry` (lee `telematia_muestras` y `telematia_buckets`). |
| 30/11/2026 | OpenCode | El gasoil de la cámara fría deja de inflar el consumo: cada carga declara destino `TRACTOR`/`CAMARA_FRIA`. Suma al costo y al margen; no al L/100 km, al rendimiento, al promedio de flota ni a la conciliación con el sensor. | Migración `2026-11-30-100000` (`destino` en `viaje_operativo_combustible`, default `TRACTOR`). Dominio `TripFuelDestination`; módulo de Combustible y ficha del viaje muestran los litros de cámara fría por separado. |
| 03/12/2026 | OpenCode | Se agrega **Urea** al destino del combustible. La urea suma al costo y al margen, pero no al consumo del camión ni a la conciliación con el sensor. | Sin migración: `destino` es `VARCHAR(20)` y acepta `UREA`. Dominio, lecturas, pantallas, PDF y pruebas actualizados. |
| 03/12/2026 | OpenCode | Importación del **reporte de consumos de la tarjeta** desde la ficha del viaje, con vista previa y confirmación. Se usa el total YER; se filtra por patente del tractor y fechas del viaje; no se importa el odómetro; los duplicados se omiten. | Sin migración. `PhpSpreadsheetFuelConsumptionReportReader`, `PreviewTripFuelConsumption`, `ConfirmTripFuelConsumption`, almacenamiento privado y pantalla de la ficha. Ver `docs/BITACORA_2026-12-03_IMPORTACION_CONSUMOS_COMBUSTIBLE.md`. |
| 24/11/2026 | Claude | El módulo de Combustible pasa a ser **operativo**: refleja el combustible cargado por viaje, muestra el consumo promedio con su base, filtra por fecha y camión y permite cargar lo que falta (carga nueva e importes pendientes). La conciliación con el sensor pasa a su propia pestaña. | Sin migraciones. Decisión del cliente en `docs/BITACORA_2026-11-24_MODULO_COMBUSTIBLE_OPERATIVO.md`. |

Checklist para aprobar la Fase 1:

- [x] Los importes van por tramo y existen los dos fletes.
- [x] El % se aplica al flete de liquidación.
- [x] Los costos se pueden imputar opcionalmente a un tramo.
- [x] El margen del viaje incluye costos asignados y no asignados.
- [x] Los adelantos afectan la liquidación, no el margen del viaje.
- [x] El cierre requiere km de regreso y genera lectura.
- [x] La cuenta corriente legacy no se migra como libro operativo.
- [ ] Las preguntas de la sección 16 están respondidas. **Pendiente del cliente.**

Checklist de la Fase 2 (aprobación y pago de liquidaciones), pendiente:

- [ ] Estado de aprobación de la liquidación, con responsable y fecha.
- [x] Registro de pagos por viaje, con snapshot del desglose y reversión auditada.
- [x] Permiso `viajes.liquidar`.
- [x] PDF separado de liquidación para el chofer, sin margen ni rentabilidad interna.
- [x] Sello `PAGADA` en la liquidación cuando el pago está registrado.
- [ ] Comprobante de pago como documento separado.
- [ ] Definición de si la liquidación se paga por viaje o se acumula por chofer y período (pregunta de la sección 16). El pago por viaje está implementado; falta la acumulación.
