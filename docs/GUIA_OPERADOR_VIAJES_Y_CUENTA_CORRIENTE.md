# Viajes operativos y cuenta corriente del cliente

Guía práctica ilustrada para el operador: cómo iniciar un viaje, cargar tramos, combustible, gastos, haberes, diario de bordo y caja del chofer; cómo se liquida y se cierra; y cómo funciona la cuenta corriente del cliente.

**Versión:** 16/12/2026
**Sistema:** Plataforma de gestión de mantenimiento y flota - módulo Viajes
**Dirigida a:** Operador de viajes y personal de Administración que controla cobros y caja
**Alcance:** Viajes operativos, cierre comercial y cuenta corriente de clientes
**Capturas:** 27 figuras tomadas en el entorno de pruebas con datos de demostración
**Logo de portada:** screenshots/manual-viajes/portada-logo-vogel.png
**Fondo de portada:** #0B2545

## 1. El circuito completo en una mirada

> **Cómo usar esta guía.** Los apartados 1 a 3 explican el circuito, el vocabulario y el acceso. Los apartados 4 a 13 recorren el trabajo diario en el viaje. Los apartados 14 a 15 explican facturación y cuenta corriente del cliente. El apartado 16 es una lista de consulta rápida para errores frecuentes y el apartado 17 reúne las referencias de figuras, pantallas y rutas. Las figuras están numeradas y se citan en el texto para que puedas ubicarlas rápido.

Un viaje operativo es un ciclo que empieza cuando el viaje ya está aprobado y termina cuando se cierra con el odómetro de regreso. Alrededor del viaje aparecen dos resultados distintos que no hay que mezclar: el resultado de la empresa y la liquidación del chofer.

```text
1. Iniciar viaje (ya aprobado)          -> queda En curso
2. Cargar tramos                        -> origen, destino, cliente, fletes y acuerdo con el chofer
3. Cargar movimientos                   -> combustible, gastos, haberes, diario de bordo y caja
4. Revisar liquidación del chofer       -> comisión, haberes, gastos y caja
5. Cerrar el viaje                      -> fecha y km de regreso; genera lectura; queda Finalizado
6. Deuda prevista del cliente           -> el tramo con cliente y flete suma al saldo del cliente
7. Cierre comercial                     -> se formaliza (memo, factura o cierre); nace el cargo
8. Cuenta corriente                     -> cobros y recibos bajan la deuda; se imputan a documentos
```

> **Regla de oro.** El viaje se usa para liquidar con el chofer. El margen de la empresa se consulta aparte, en **Resultado para la empresa**. Los adelantos, anticipos y la caja del chofer no son costo del viaje: afectan lo que se le paga o descuenta al chofer.

## 2. Conceptos que tenés que tener claros

| Término | Qué significa en la práctica |
|---|---|
| Viaje | Ciclo operativo completo, desde la salida hasta el regreso y el cierre. Tiene un número correlativo automático por empresa. |
| Tramo | Recorrido comercial entre un origen y un destino, con un cliente. Es la unidad que se factura, se liquida y genera deuda. Un viaje puede tener varios tramos. |
| Flete de facturación | Importe que se cobra al cliente por el tramo. Es el ingreso del viaje. Puede cargarse en pesos o en otra moneda con cotización. |
| Flete de liquidación | Base sobre la que se calcula el porcentaje del chofer. No tiene por qué coincidir con el flete de facturación. |
| Acuerdo con el chofer | Forma de fijar la base de liquidación: **Monto acordado** (importe global) o **Por toneladas** (toneladas acordadas × precio por tonelada). |
| Comisión del chofer | Flete de liquidación del tramo × porcentaje del chofer. |
| Porcentaje del chofer | Se guarda una copia en el viaje al iniciarlo. Si falta, se usa la fila vigente del maestro; si el chofer no tiene fila, el porcentaje por defecto de la empresa. |
| Combustible | Cargas de combustible del viaje. Cada carga declara destino: Camión, Cámara fría o Urea. La cámara fría y la urea suman costo, pero no consumo del camión. |
| Gasto del viaje | Peajes, viáticos, gomería, carga o descarga y otros. Se indica quién lo pagó: Empresa, Chofer (a reintegrar) o Caja del chofer. |
| Haber (u otros haberes) | Adicionales que se le reconocen al chofer: viáticos, estadías, bonificaciones. Suman a la liquidación. |
| Diario de bordo | Etapas del viaje (carga, frontera, cliente/descarga). Calcula los días de estadía y genera automáticamente un haber. |
| Caja del chofer | Dinero entregado al chofer: caja inicial, anticipo, adelanto de sueldo y devoluciones. No es costo del viaje. |
| Liquidación del chofer | Total a pagar o descontar al chofer por el viaje. Se calcula con comisión, haberes, gastos y caja. |
| Resultado para la empresa | Facturación menos combustible, gastos, comisión y otros haberes. Incluye el margen del viaje y de cada tramo. |
| Deuda prevista | Deuda que el cliente ya tiene por tramos con cliente y flete de facturación, aunque todavía no se formalizó. Suma al saldo, pero no entra al libro de cuenta corriente. |
| Deuda formalizada | Cargo definitivo en la cuenta corriente del cliente, nacido al formalizar un tramo con memo, factura o cierre comercial. |

### Las dos cuentas que no hay que confundir

```text
Resultado de la empresa:
  Facturado - Combustible - Gastos - Comisión del chofer - Otros haberes

Liquidación del chofer:
  Comisión
  + Otros haberes
  + Gastos que pagó el chofer (a reintegrar)
  + Gastos pagados con la caja del chofer (desde el adelanto)
  + Devoluciones
  - Caja inicial, anticipos y adelantos de sueldo
  = Total a liquidar
```

Si el total da positivo, la empresa le paga esa diferencia al chofer. Si da negativo, el chofer queda con saldo a rendir a la empresa. Los adelantos no cambian el margen del viaje; solo cambian la liquidación.

## 3. Acceso, permisos y navegación

Ingresá a la plataforma y entrá al módulo **Viajes** desde el portal de inicio. La barra lateral de Viajes muestra, según tus permisos: **Resumen** (tablero), **Historial** (viajes importados del sistema anterior, solo lectura), **Viajes operativos**, **Combustible sin precio**, **Rentabilidad**, **Cierre comercial**, **Cuenta corriente clientes**, **Recibos de cobranza** y **Maestros**.

Las pantallas operativas de viajes tienen siempre un enlace visible para volver al listado (**Volver a viajes operativos**) y, desde la barra lateral, el acceso **Volver al portal**. La Figura 1 muestra el portal de inicio con la tarjeta del módulo Viajes dentro de **Módulos**.

![Figura 1. Portal de inicio: la tarjeta Viajes abre el módulo.](screenshots/manual-viajes/fig01-portal-inicio.png)

| Acción | Permiso que se exige |
|---|---|
| Ver listado, detalle y tablero de viajes | viajes.ver |
| Ver y administrar los maestros de viajes | viajes.maestros.ver (ver) y viajes.maestros.editar (editar) |
| Crear y editar viajes, tramos, combustible, gastos, haberes, diario de bordo, caja; cerrar y anular viajes o tramos; crear conceptos y categorías desde el viaje | viajes.operar |
| Ver "Resultado para la empresa" y su resumen PDF | viajes.economico.ver |
| Ver liquidación del chofer y su PDF | viajes.liquidacion_chofer.ver |
| Marcar o revertir el pago de la liquidación del chofer | viajes.liquidar |
| Ver cierre comercial y cuenta corriente de clientes | clientes.cc.ver |
| Formalizar, marcar no cobrable, reabrir, anular cargo, cargar saldo inicial y exceptuar un viaje de la deuda prevista | clientes.cc.formalizar |
| Registrar cobros y anular cobros | clientes.cc.cobrar |
| Crear, confirmar, anular, imputar e imprimir recibos de cobranza | clientes.recibos.registrar / confirmar / anular / imputar / imprimir (y ver) |
| Facturar tramos desde el viaje | facturacion.emitir y viajes.ver |

> **Si no ves un botón o una sección.** El sistema valida permisos en el servidor además de ocultar opciones en pantalla. Pedile a Administración que revise los permisos de tu rol.

## 4. Ver los viajes: listado y tablero

### 4.1 Viajes operativos

En **Viajes operativos** aparecen los viajes cargados en el sistema. Los viajes importados del sistema anterior se consultan en **Historial**. Podés filtrar por fecha desde/hasta, sucursal, estado, pago de liquidación, patente, chofer y texto de búsqueda (número u observaciones), y ordenar por los más recientes o los más antiguos.

Además del estado, las filas muestran avisos útiles:

- **Recorrido cerrado / Falta cerrar el viaje:** todos los tramos tienen fecha de fin, pero el viaje sigue En curso. Hay que cargar fecha y odómetro de regreso y cerrar.
- **Pago pendiente / Liquidación pagada:** estado del pago de la liquidación del chofer en viajes finalizados.
- **Facturación:** estado resumido de la facturación de los tramos (Sin facturar, Parcial, Facturado, En proceso, No facturable).

El botón **Nuevo viaje** aparece solo si tenés permiso para operar viajes. La Figura 2 muestra el listado completo con filtros, viajes cargados y los avisos de estado.

![Figura 2. Listado de Viajes operativos: filtros, estados, avisos de recorrido cerrado y pago de liquidación.](screenshots/manual-viajes/fig02-viajes-operativos-listado.png)

### 4.2 Resumen (tablero)

En **Resumen** se ve el tablero operativo: indicadores de viajes en curso, planificados y finalizados; kilómetros, combustible y consumo del período; viajes en curso y próximos; distribución por estado, por sucursal y por mes. Con permiso económico se agrega el bloque económico del período. Los filtros del tablero permiten acotar por fecha, sucursal, camión, cliente y chofer; al filtrar por un chofer también se listan sus viajes cerrados. La Figura 3 muestra la parte superior del tablero con sus filtros e indicadores.

![Figura 3. Tablero de viajes operativos: filtros, indicadores del período y viajes en curso.](screenshots/manual-viajes/fig03-tablero-viajes.png)

## 5. Iniciar un viaje (alta)

El viaje ya está aprobado por la empresa: el operador crea el registro operativo con la salida real y el viaje queda directamente **En curso**. En el listado, tocá **Nuevo viaje**; la pantalla se llama **Iniciar viaje**.

### 5.1 Datos del viaje

1. **Tractor o camión.** Elegilo del buscador. Al seleccionarlo se completan la sucursal de origen, el dominio, los semirremolques que tiene enganchados, los choferes asignados al equipo, el último km conocido y el porcentaje de liquidación. Es obligatorio y debe ser un tractor, no un acoplado.
2. **Semirremolques del viaje (opcional).** Se preseleccionan los que el camión tiene enganchados. Podés cambiarlos o cargar más de uno si el camión va en bitrén (hasta 3). Se muestra la patente de cada uno.
3. **Sucursal de origen.** Obligatoria; debe estar entre las sucursales autorizadas para tu usuario.
4. **Fecha real de salida.** Por defecto propone la fecha de hoy. Es la fecha real de salida del viaje.
5. **Odómetro real de salida (km).** Es la lectura actual del tablero. El sistema propone el último km registrado del tractor; confirmalo contra el tablero.
6. **Choferes.** Uno o más; obligatorio. Se pueden buscar por nombre o legajo. El chofer debe estar activo y no tener otro viaje superpuesto con el mismo equipo o en conflicto de fechas.
7. **% de liquidación del chofer.** Se muestra un campo por chofer. El valor propuesto sale del acuerdo del chofer o del porcentaje por defecto de la empresa; se puede ajustar entre 0 y 100. Se guarda una copia del porcentaje en el viaje y después se puede modificar mientras el viaje siga abierto.
8. **Observaciones.** Indicaciones de carga, contactos o condiciones del viaje (opcional).
9. **Número de viaje.** Es automático y se confirma al guardar (por ejemplo, #123). La Figura 4 muestra la parte superior de la pantalla **Iniciar viaje** con el equipo, la sucursal, la salida y el número a confirmar.

![Figura 4. Iniciar viaje: tractor, sucursal, fecha y odómetro de salida, y número de viaje a confirmar.](screenshots/manual-viajes/fig04-alta-viaje-datos.png)

### 5.2 Tramos de flete

En la misma pantalla se carga al menos un tramo. Podés agregar todos los que necesites con **Agregar tramo** y quitar los sobrantes con **Quitar** (debe quedar al menos uno).

Por cada tramo completá:

- **Localidad de origen y localidad de destino.** Se buscan por nombre; si una localidad no existe, se puede dar de alta desde el mismo buscador.
- **Cliente del tramo.** Un solo cliente por tramo. Debe estar activo.
- **Toneladas (opcional)** y **Km del tramo (opcional).**
- **Moneda del flete de facturación y cotización a ARS.** Para pesos la cotización es 1. Para moneda extranjera, ingresá cuántos pesos vale 1 unidad de esa moneda (el sistema propone la cotización del catálogo de la empresa).
- **Flete de facturación (opcional mientras el viaje está abierto).** Es lo que se cobra al cliente por el tramo.
- **Moneda del flete de liquidación.** Puede ser distinta de la moneda de facturación. El botón **En pesos** la pasa a ARS. Si elegís moneda extranjera, indicá su cotización a ARS.
- **Acuerdo con el chofer (obligatorio elegir modalidad).** Es la base sobre la que se aplica el porcentaje del chofer. No depende de cómo se facture al cliente.
  - **Monto acordado:** cargás un importe global en la moneda de liquidación.
  - **Por toneladas:** cargás toneladas acordadas y precio por tonelada; el sistema calcula la base (toneladas × precio). El importe no se escribe a mano.
- **Fecha de inicio y fecha de fin (opcionales).** Cuándo salió y cuándo terminó el tramo. La fecha de fin del último tramo define el regreso estimado que muestra el viaje.
- **Observaciones del tramo.**

La Figura 5 muestra un tramo con origen, destino, cliente, flete de facturación y el acuerdo **Monto acordado** con el chofer (en este ejemplo, con fletes de demostración).

![Figura 5. Tramos de flete: datos del tramo, fletes y acuerdo con el chofer (Monto acordado o Por toneladas).](screenshots/manual-viajes/fig05-alta-viaje-tramos.png)

> **Importante.** Los fletes y la base de liquidación pueden quedar vacíos mientras el viaje está abierto, pero al cerrar el viaje **todos** los tramos activos deben tener flete de facturación y base de liquidación completa. El sistema bloquea el cierre si falta alguno.

### 5.3 Guardar

Al tocar **Iniciar viaje**, el sistema valida equipo, sucursal, choferes activos, ausencia de conflictos de equipo o chofer, clientes activos, monedas y cotizaciones. Si todo está bien, asigna el número, deja el viaje **En curso** y abre la ficha del viaje para seguir cargando movimientos. Si algo falta o hay un conflicto, vuelve a la pantalla con el mensaje y conserva lo cargado.

## 6. La ficha del viaje: qué hay en pantalla

La ficha del viaje se abre desde **Viajes operativos > Ver viaje**. Arriba muestra el número, el estado y las acciones disponibles:

- **Resultado para la empresa** (si tenés permiso económico): facturación, costo operativo, margen del viaje y por tramo, indicadores por km y PDF de resumen interno.
- **PDF liquidación del chofer**: borrador mientras el viaje no está cerrado; definitivo una vez finalizado.
- **Editar viaje** (Figura 7, izquierda): permite corregir tractor, semirremolques, fecha y odómetro de salida, choferes, porcentajes y observaciones mientras el viaje esté Planificado o En curso.
- **Anular viaje** (Figura 7, derecha): disponible solo para viajes Planificados o En curso. Pide motivo obligatorio, no se puede deshacer, libera equipo y chofer, deja el viaje Cancelado y conserva todo su historial. Un viaje Finalizado no se anula.

![Figura 6. Ficha de un viaje En curso: acciones, accesos rápidos, secciones y panel Cargas del viaje.](screenshots/manual-viajes/fig06-viaje-en-curso.png)

![Figura 7. Editar viaje (izquierda) y Anular viaje con motivo obligatorio (derecha).](screenshots/manual-viajes/fig07-editar-y-anular-viaje.png)

Debajo aparecen los accesos rápidos para cargar movimientos: **Cargar combustible**, **Importar consumos**, **Cargar gasto**, **Cargar haber**, **Diario de bordo** y **Caja del chofer**. Luego la barra de secciones (Cargas, Tramos, Liquidación, Cierre) y el panel **Cargas del viaje**, que resume lo ya cargado (combustible, gastos, haberes y caja) con totales y los últimos movimientos. En la Figura 6 se ven esos accesos y el panel de cargas.

La pantalla tiene, en orden: datos generales, resumen (comisión, combustible, consumo, gastos), tramos, tarjetas de combustible/gastos/caja, liquidación del chofer, diario de bordo, equipo y choferes, cierre del viaje y el detalle completo de combustible, gastos, caja y paradas operativas.

> **Cuidado con la pantalla del viaje.** Está pensada para operar y liquidar con el chofer: no muestra margen ni rentabilidad de la empresa. Esos números están en **Resultado para la empresa** y en el resumen PDF interno.

## 7. Tramos: agregar, editar y anular

### 7.1 Agregar un tramo

En la sección **Tramos** de la ficha del viaje, completá el formulario **Agregar tramo** con los mismos campos del alta (origen, destino, cliente, toneladas, km, monedas y cotizaciones, flete de facturación, acuerdo con el chofer, fechas y observaciones) y tocá **Agregar tramo**. Se puede agregar mientras el viaje esté Planificado o En curso.

### 7.2 Editar un tramo

En la tabla de tramos, tocá **Editar** en el tramo deseado. Se abre **Editar tramo del viaje** con todos los campos y el botón **Guardar tramo** (Figura 9). Los fletes se pueden completar ahora o antes de cerrar. Si cambiás cliente, moneda, flete o cotización, se actualiza la deuda prevista del cliente; si quitás el cliente o el flete, el previsto se cancela.

La tabla de tramos muestra el número, el recorrido y cliente, las fechas, toneladas, km, el **flete de liquidación en ARS** con su modalidad, la comisión y el estado de facturación. El **flete de facturación** se consulta al editar el tramo o en **Resultado para la empresa**. La Figura 8 muestra la sección **Tramos** con un tramo cargado y el formulario **Agregar tramo**.

![Figura 8. Sección Tramos de la ficha: tabla del tramo, estado de facturación, acciones y formulario Agregar tramo.](screenshots/manual-viajes/fig08-viaje-tramos.png)

![Figura 9. Editar tramo del viaje: fletes, monedas, fechas y acuerdo con el chofer.](screenshots/manual-viajes/fig09-editar-tramo.png)

### 7.3 Anular un tramo

1. Tocá **Anular** en el tramo.
2. Escribí el **motivo de la anulación** (obligatorio) y confirmá **Anular tramo**.

El tramo anulado no se borra: queda en **Tramos anulados** con quién lo anuló, cuándo y el motivo. Deja de contar en fletes, comisión, margen, liquidación del chofer y cuenta corriente del cliente; no bloquea el cierre y no define el regreso estimado.

> **Si el tramo tiene combustible o gastos imputados**, el sistema no permite anularlo: primero pasá esas cargas a otro tramo o dejalas sin tramo (**Todo el viaje**) y después anulalo. Un tramo anulado no se puede editar ni recibir costos.

## 8. Cargar combustible

### 8.1 Carga manual

Tocá **Cargar combustible** en la ficha del viaje. El modal **Cargar combustible** muestra un resumen de lo que ya cargaste en el viaje y pide:

| Campo | Para qué sirve |
|---|---|
| Fecha y hora | Momento de la carga. |
| Litros | Litros cargados (mayor que cero). |
| Destino | Camión (gasoil del tractor), Cámara fría (equipo de frío) o Urea (AdBlue). |
| Importe (opcional) | Importe total de la carga. Si no lo tenés todavía, dejaló vacío. |
| Moneda y cotización a ARS | Moneda del importe. Para ARS la cotización es 1. El sistema propone la cotización del catálogo. |
| Odómetro | Lectura del tablero, opcional. Sirve para estimar km y consumo. |
| Estación | Nombre de la estación, opcional. |
| Tramo (opcional) | Si la carga corresponde a un tramo, elegilo. Si queda vacío, se considera de todo el viaje. |
| Comprobante y observaciones | Número de remito o factura y notas. |

**Qué suma cada cosa:** el combustible siempre es costo del viaje. Solo los litros con destino **Camión** cuentan para el consumo (L/100 km y km/L) y para el promedio de la flota. Los litros de **Cámara fría** y **Urea** suman al costo, pero no al consumo del camión. El odómetro de cámara fría o urea no se usa para estimar kilómetros.

**Tramo:** si imputás la carga a un tramo, se descuenta en el margen de ese tramo. Si no tiene tramo, suma al margen del viaje pero no al de un tramo. La Figura 10 muestra el modal **Cargar combustible**.

![Figura 10. Modal Cargar combustible: fecha, litros, destino, importe opcional, moneda, odómetro, tramo y comprobante.](screenshots/manual-viajes/fig10-cargar-combustible.png)

> **Moneda extranjera con cotización 1.** Si ingresás una moneda distinta de ARS con cotización 1, el sistema pide una confirmación expresa. Revisá la cotización antes de aceptar.

### 8.2 Combustible sin precio

Si guardás una carga sin importe, queda marcada **Sin precio**. En ese momento:

- Los litros cuentan para el consumo.
- El costo y el margen no la incluyen todavía.
- En la ficha del viaje aparece un aviso y el enlace **Completar precios**.
- Podés cerrar el viaje igual y completar el precio después.

El módulo **Combustible sin precio** (también en la barra lateral) junta todas las cargas pendientes de todos los viajes. Ahí se cargan precio por litro o importe total (uno calcula el otro), moneda, cotización y, si corresponde, la confirmación de cotización 1. El botón **Guardar precios** guarda solo las filas con importe cargado; las vacías siguen pendientes. Se puede completar el precio de viajes **Finalizados**, pero nunca de un viaje Cancelado, y nunca se cambia un precio que ya estaba cargado.

### 8.3 Importar consumos de la tarjeta

Tocá **Importar consumos** en la ficha del viaje. Se sube el archivo **ReporteConsumos** en formato XLSX de la tarjeta de combustible. Antes de guardar nada, se muestra una vista previa con una fila por movimiento y su estado:

- **Importar:** se carga al confirmar.
- **Ya cargada:** duplicada, no se vuelve a cargar.
- **No entra:** queda fuera del viaje.
- **Revisar:** tiene un problema (por ejemplo, producto desconocido o moneda distinta de ARS) y no se importa.

Reglas de la importación:

- Se importan solo las filas cuya patente coincide con el tractor del viaje y cuya fecha cae dentro del viaje. En un viaje en curso, hasta hoy.
- El importe que se usa es el **total YER** liquidado por la tarjeta; el PVP de surtidor no se usa.
- El **odómetro del reporte no se importa**: queda vacío. El consumo se calcula con el odómetro del viaje o con cargas que lo tengan cargado a mano.
- El destino se infiere del producto: DIESEL/GASOIL va a Camión; UREA/AdBlue va a Urea.
- El remito se guarda como comprobante. Los duplicados se detectan por remito o por fecha + litros + importe.
- La vista previa muestra cuántas cargas se van a importar, cuántas ya estaban, cuántas quedaron fuera y cuántas tienen error. Tocá **Importar N cargas** para confirmar o **Cancelar importación** para descartar el archivo.

### 8.4 Editar o quitar combustible

En la tabla **Combustible**, **Editar** permite corregir una carga mientras el viaje esté abierto. Si cambiás importe, moneda o cotización, el sistema exige **Motivo del cambio**. **Quitar** elimina la carga de los totales y del margen, pero el registro queda en la auditoría. La Figura 11 muestra el detalle de cargas de un viaje finalizado.

![Figura 11. Detalle de Combustible en la ficha: fecha, litros, destino, importe, ARS, odómetro, tramo, estación y comprobante.](screenshots/manual-viajes/fig11-detalle-combustible.png)

## 9. Cargar gastos

Tocá **Cargar gasto**. El modal **Cargar gasto** muestra el resumen de gastos ya cargados y pide:

- **Categoría:** por ejemplo peaje, viático, gomería, estacionamiento, aduana. Se puede crear una categoría nueva desde el mismo campo.
- **Concepto del catálogo (opcional):** si elegís un concepto, el importe se calcula como cantidad × importe unitario cuando el concepto no permite editar el importe. Se puede dar de alta un concepto nuevo desde el mismo modal.
- **Cantidad** (por defecto 1).
- **Fecha y hora.**
- **Importe.**
- **Moneda y cotización a ARS.**
- **Medio de pago** (opcional; por ejemplo efectivo, transferencia).
- **Tramo (opcional):** si lo imputás a un tramo, cuenta en el margen de ese tramo; si queda en **Todo el viaje**, suma al margen del viaje pero no al de un tramo.
- **Pagado por:** define quién puso la plata. Por defecto aparece **Caja del chofer**.
- **Comprobante** y **observaciones**.

### Quién pagó cada gasto

| Pagado por | Efecto en la liquidación del chofer | Efecto en la caja | Costo del viaje |
|---|---|---|---|
| Caja del chofer | Se le reconoce como gasto pagado con la caja (descuenta el saldo del adelanto que tenía en la mano). | Reduce el efectivo pendiente de rendir. | Sí. |
| Empresa | No afecta la liquidación del chofer. | No mueve la caja. | Sí. |
| Chofer (a reintegrar) | Se le suma al total a liquidar como reintegro. | No mueve la caja del viaje. | Sí. |

Todos los gastos son costo del viaje, sin importar quién los pagó. Lo que cambia con **Pagado por** es si impactan en la liquidación del chofer y en la caja. La Figura 12 muestra el modal **Cargar gasto**.

![Figura 12. Modal Cargar gasto: categoría, concepto, cantidad, importe, medio de pago, tramo y Pagado por.](screenshots/manual-viajes/fig12-cargar-gasto.png)

> **Reatribuir gastos a la caja.** Si un gasto quedó marcado como **Empresa** pero el chofer lo pagó con plata del adelanto, en la sección **Liquidación del chofer** aparece el aviso con el total y el botón **Reatribuir a la caja del chofer**. Al confirmar, los gastos pasan a Caja del chofer y el total a liquidar se recalcula al instante. También podés editar cada gasto individualmente.

### Editar y quitar gastos

En la tabla **Gastos**, **Editar** abre el mismo modal con los datos del gasto; si cambiás importe, moneda o cotización se exige el **Motivo del cambio**. **Quitar** saca el gasto de los totales y lo conserva en la auditoría. En viajes Finalizados o Cancelados los gastos quedan de solo lectura.

## 10. Haberes y diario de bordo (estadías)

### 10.1 Cargar un haber manual

Tocá **Cargar haber**. En el modal **Cargar haber o estadía**:

- **Chofer:** si el viaje tiene más de un chofer, elegilo.
- **Fecha.**
- **Concepto del catálogo** (opcional; se puede crear desde el campo) o **concepto libre**.
- **Cantidad** (días o unidades).
- **Importe, moneda y cotización.**
- **Observaciones.**

La Figura 13 muestra el modal **Cargar haber o estadía**. Los haberes se suman al total a liquidar del chofer y reducen el margen de la empresa. Se pueden editar o quitar mientras el viaje esté abierto; si cambiás importe, moneda o cotización se pide motivo.

![Figura 13. Modal Cargar haber o estadía: chofer, fecha, concepto del catálogo o libre, cantidad, importe y moneda.](screenshots/manual-viajes/fig13-cargar-haber.png)

### 10.2 Diario de bordo

El diario de bordo registra la llegada y la salida de cada etapa y calcula automáticamente la estadía del chofer.

1. Tocá **Diario de bordo**.
2. Elegí la **Etapa:** Carga, Frontera o Cliente / descarga.
3. Escribí la **Ubicación** (por ejemplo "Frontera Brasil").
4. Elegí el **Chofer** (si hay más de uno).
5. Cargá **Llegada** y **Salida** (la salida puede quedar vacía si todavía está esperando; la fila muestra "En espera").
6. Indicá la **Franquicia en horas** de esa etapa. Por defecto son 48 horas.
7. Elegí el **Concepto de estadía**: debe ser un concepto de haber que se liquide por día. Si no existe, podés crearlo desde el mismo campo con **Crear el concepto acá mismo**.
8. Opcionalmente, corregí **Días a liquidar**. Si el valor difiere de los días calculados, el **Motivo de la corrección** es obligatorio.
9. Tocá **Guardar etapa**.

El modal muestra en vivo la permanencia, la franquicia, los días calculados, los días a liquidar y el importe. La cuenta es: días de permanencia = salida menos llegada; días calculados = permanencia menos franquicia en días, sin bajar de cero; días a liquidar = días calculados salvo que hayas escrito una corrección; importe = días a liquidar × importe diario del concepto.

Al guardar una etapa con días a liquidar mayores que cero, el sistema crea el haber vinculado y lo marca como generado por el diario. Si editás la etapa, actualiza ese haber; si quitás la etapa, quita el haber. En la liquidación el haber aparece con la marca **Diario** y se corrige desde el diario de bordo, no desde la tabla de haberes. La Figura 14 muestra el modal **Cargar etapa del diario de bordo** con el cálculo en vivo.

![Figura 14. Diario de bordo: etapa, ubicación, llegada, salida, franquicia y cálculo de días a liquidar.](screenshots/manual-viajes/fig14-diario-bordo.png)

## 11. Caja del chofer

Tocá **Caja del chofer** en la ficha del viaje. El modal **Movimiento de caja del chofer** pide:

- **Tipo:** Caja inicial, Anticipo, Adelanto de sueldo o Devolución.
- **Fecha y hora.**
- **Importe** (mayor que cero).
- **Moneda y cotización.**
- **Observaciones.**

| Tipo | Qué significa | Cómo impacta |
|---|---|---|
| Caja inicial | Dinero que se le entrega al chofer al iniciar el viaje. | Aumenta lo entregado y se descuenta en la liquidación. |
| Anticipo | Entrega adicional de dinero para gastos del viaje. | Aumenta lo entregado y se descuenta en la liquidación. |
| Adelanto de sueldo | Adelanto de haberes del chofer. | Aumenta lo entregado y se descuenta en la liquidación. |
| Devolución | Dinero que el chofer devuelve a la empresa. | Reduce el saldo pendiente; se suma en la liquidación. |

Ningún movimiento de caja es costo del viaje: no cambia el margen. La tarjeta **Caja entregada** muestra lo entregado y debajo lo devuelto. El saldo de caja se calcula como entregado menos devoluciones menos gastos pagados con Caja del chofer. La idea es que la caja cierre en cero: lo que se adelantó se rinde con gastos o devolución, y lo que no se rindió se descuenta en la liquidación. La Figura 15 muestra el modal **Movimiento de caja del chofer**.

![Figura 15. Caja del chofer: tipo de movimiento, fecha, importe, moneda y observaciones.](screenshots/manual-viajes/fig15-caja-chofer.png)

Los movimientos se pueden editar o quitar mientras el viaje esté abierto; cambiando importe, moneda o cotización se exige motivo. En viajes cerrados o cancelados quedan de solo lectura.

## 12. Liquidación y pago al chofer

### 12.1 Cómo se calcula

La sección **Liquidación del chofer** muestra el chofer responsable, la comisión, los otros haberes, la cuenta corriente, los gastos que pagó el chofer y el **Total a liquidar** (Figura 16).

- **Comisión:** por cada tramo activo, flete de liquidación en ARS × porcentaje del chofer. El porcentaje se muestra con su origen: del viaje, del maestro de porcentajes o del porcentaje por defecto de la empresa.
- **Otros haberes:** todos los haberes del viaje, incluidos los generados por el diario de bordo.
- **Cuenta corriente (línea de la pantalla):** gastos pagados con caja + devoluciones - (caja inicial + anticipos + adelantos de sueldo). Puede ser negativa: significa que el chofer todavía debe rendir parte del adelanto.
- **Gastos que pagó el chofer:** gastos marcados **Chofer (a reintegrar)**.
- **Total a liquidar:** comisión + otros haberes + cuenta corriente + gastos que pagó el chofer.

La liquidación se puede calcular cuando hay **un solo chofer** en el viaje, tiene porcentaje definido y todos los tramos activos tienen su base de liquidación. Si falta algo, la pantalla muestra un aviso en lugar del total:

- "Hay más de un chofer. La liquidación se calcula cuando hay un chofer responsable."
- "El chofer no tiene un porcentaje de liquidación definido."
- "Faltan las bases de liquidación de los tramos X."
- "Cargá al menos un tramo para calcular la liquidación."
- Si el porcentaje sale del valor por defecto de la empresa, se avisa que conviene fijar el acuerdo del chofer.

![Figura 16. Liquidación del chofer en la ficha del viaje: comisión, otros haberes, cuenta corriente, gastos del chofer y Total a liquidar.](screenshots/manual-viajes/fig16-liquidacion-en-ficha.png)

### 12.2 Cambiar el porcentaje

En **Equipo y choferes**, cada chofer muestra su porcentaje de liquidación y un campo **% de liquidación del viaje** con el botón **Guardar %**. Sirve para fijar el porcentaje solo para ese viaje mientras esté abierto; no cambia el maestro. El valor debe estar entre 0 y 100.

### 12.3 Resultado para la empresa

Con permiso **viajes.economico.ver**, el botón **Resultado para la empresa** abre la vista interna del viaje. La Figura 17 muestra esta pantalla, que incluye:

- **Facturación:** suma de los fletes de facturación en ARS.
- **Costo operativo:** combustible, gastos, comisión del chofer y otros haberes.
- **Margen del viaje:** facturación menos costo operativo, con su porcentaje.
- **Costos del viaje:** detalle de cada componente y separación entre costos asignados a tramos y costos sin asignar. Los costos sin asignar suman al margen del viaje, no al de un tramo.
- **Indicadores:** km recorridos, toneladas, facturación por km, costo por km, combustible por km y margen por km.
- **Margen por tramo:** flete de facturación, flete de liquidación, comisión, costos asignados y margen de cada tramo.
- **Resumen del viaje (PDF):** resumen interno para imprimir o archivar.

Si el viaje no está cerrado, la pantalla aclara que es un borrador y que los importes pueden cambiar hasta el cierre. Si falta un dato (tramos sin flete, sin chofer responsable o sin porcentaje), muestra **Sin datos suficientes** en lugar de inventar un número. Las cargas de combustible sin precio no se incluyen en el costo hasta completar su importe. Los anticipos y adelantos del chofer no son costo del viaje.

![Figura 17. Resultado para la empresa: facturación, costo operativo, margen del viaje, indicadores y margen por tramo.](screenshots/manual-viajes/fig17-resultado-empresa.png)

### 12.4 PDF de liquidación

El botón **PDF liquidación del chofer** (o **PDF liquidación (borrador)** si el viaje no está cerrado) abre el documento para revisar o imprimir con el chofer. Muestra la base y comisión por tramo, los otros haberes, los gastos adelantados por el chofer, la rendición de caja y el saldo final. No muestra margen ni rentabilidad de la empresa. La Figura 18 muestra la primera página de ese PDF para un viaje finalizado; la segunda página queda reservada para la firma del chofer, la firma del responsable y la fecha de recepción.

![Figura 18. PDF de liquidación del chofer (primera página): cabecera, base y comisión por tramo, haberes, gastos, rendición de caja y Total a liquidar.](screenshots/manual-viajes/fig18-liquidacion-chofer-pdf.png)

### 12.5 Marcar la liquidación como pagada

Cuando el viaje está **Finalizado** y tenés permiso para liquidar, en la sección de liquidación aparece **Marcar liquidación como pagada**. El modal muestra el total calculado (no se edita) y pide:

- **Fecha de pago.**
- **Medio de pago** (opcional, para el comprobante).
- **Comprobante** (número o referencia, opcional).
- **Observaciones.**

Al confirmar, la ficha muestra el aviso **Liquidación pagada** con fecha, importe, autor y datos del pago. El listado de viajes marca **Liquidación pagada** y habilita el filtro **Pago de liquidación**; los viajes finalizados sin pago muestran **Pago pendiente**. Si hubo un error, **Revertir pago** pide un motivo obligatorio, deja de contar el pago y conserva el registro en el historial.

### 12.6 Ejemplo completo

Viaje con dos tramos, chofer único con 14 %. Todos los gastos (80.000) los pagó el chofer por su cuenta; la caja fue un anticipo de 200.000 con devolución de 30.000.

| Concepto | Tramo 1 | Tramo 2 | Total |
|---|---:|---:|---:|
| Flete de facturación | 1.000.000 | 600.000 | 1.600.000 |
| Flete de liquidación | 800.000 | 500.000 | 1.300.000 |
| Comisión 14 % | 112.000 | 70.000 | 182.000 |
| Combustible imputado | 200.000 | 120.000 | 320.000 |
| Gastos imputados | 50.000 | 30.000 | 80.000 |
| Margen del tramo | 638.000 | 380.000 | 1.018.000 |

Con otros haberes por 20.000, el resultado de la empresa queda: 1.600.000 - 320.000 - 80.000 - 182.000 - 20.000 = **998.000** de margen.

La liquidación del chofer queda:

| Concepto | Importe |
|---|---:|
| Comisión | 182.000 |
| Otros haberes | 20.000 |
| Cuenta corriente (30.000 devolución - 200.000 anticipo) | -170.000 |
| Gastos que pagó el chofer | 80.000 |
| **Total a liquidar** | **112.000** |

El anticipo de 200.000 no redujo el margen del viaje: solo se descontó de lo que se le paga al chofer.

## 13. Cerrar el viaje

### 13.1 Antes de cerrar: lista de control

- Todos los tramos activos tienen **flete de facturación** cargado.
- Todos los tramos activos tienen su **base de liquidación** completa (monto acordado, o toneladas y precio si es por toneladas).
- Están cargados los gastos y el combustible del viaje (si falta alguno, el sistema avisa pero no bloquea; revisá que corresponda).
- No quedan cargas de combustible sin precio que quieras completar ahora (se pueden completar después, incluso con el viaje finalizado).
- Anotaste la **fecha de regreso** y el **odómetro de regreso** del tablero.

### 13.2 Cómo cerrarlo

1. Entrá a la ficha del viaje, sección **Cierre del viaje**.
2. Revisá la **Fecha de regreso**: el sistema propone la fecha de fin del último tramo cerrado; corregila si hace falta. No puede ser anterior a la fecha de salida.
3. Cargá el **Odómetro de regreso**: es obligatorio y tiene que ser mayor que el odómetro de salida (si es igual, los km recorridos darían cero). El sistema sugiere el último km conocido o la lectura de telemetría; confirmalo contra el tablero.
4. Mirá la vista previa: km recorridos, litros del camión, litros de cámara fría o urea si hubiera, y consumo en L/100 km y km/L. Si el consumo queda fuera del rango habitual de un camión (20 a 60 L/100 km), aparece una advertencia para revisar odómetros o cargas.
5. Tocá **Cerrar y generar lectura**. El sistema pide confirmación mostrando km y consumo. Al confirmar:
   - El viaje queda **Finalizado**.
   - Se genera una **lectura del equipo** con el km de regreso y origen **VIAJE**.
   - La liquidación del chofer y el margen quedan calculados con los datos del viaje.
   - El viaje deja de editarse: tramos, combustible, gastos, haberes, diario y caja quedan de solo lectura. La única excepción es completar el precio de cargas de combustible que hayan quedado sin precio.
6. Si el botón está deshabilitado, leé el mensaje: lo habitual es que falte el flete de facturación o de liquidación de algún tramo. El mensaje dice exactamente qué tramos completar.

La Figura 19 muestra el panel **Cierre del viaje** con fecha y odómetro de regreso cargados y la vista previa; la Figura 20, la confirmación antes de cerrar; y la Figura 21, la ficha de un viaje ya **Finalizado**, de solo lectura y con datos de ejemplo ya cargados.

![Figura 19. Cierre del viaje: aviso de recorrido cerrado, fecha y odómetro de regreso, vista previa de km y consumo, y advertencias.](screenshots/manual-viajes/fig19-cierre-viaje.png)

![Figura 20. Confirmación antes de cerrar el viaje: muestra km recorridos, consumo y advertencias antes de confirmar.](screenshots/manual-viajes/fig20-confirmar-cierre.png)

![Figura 21. Viaje Finalizado: la ficha queda de solo lectura y conserva cargas, resumen y datos generales del viaje.](screenshots/manual-viajes/fig21-viaje-finalizado.png)

> **Recorrido cerrado no es viaje cerrado.** Si todos los tramos tienen fecha de fin pero el viaje sigue **En curso**, el listado muestra **Recorrido cerrado / Falta cerrar el viaje** y la ficha avisa que el recorrido terminó. Hay que entrar, cargar el odómetro de regreso y cerrar el viaje para liberar el equipo y generar la lectura. El cierre siempre es manual.

> **Cierre con combustible sin precio.** Se puede cerrar aunque quede una carga sin precio: esa carga cuenta para el consumo y no para el costo hasta que se complete su importe en **Combustible sin precio**.

## 14. Facturación electrónica desde el viaje

La sección **Tramos** muestra el estado de facturación del viaje (Sin facturar, Parcial, Facturado, En proceso, No facturable). Cada tramo cerrado puede estar **Listo para facturar** o mostrar el motivo por el que no se puede facturar (por ejemplo, falta el flete en pesos, el viaje está cancelado, el tramo no tiene fecha de fin o al cliente le faltan datos fiscales).

Con permiso de facturación:

1. Marcá la casilla **Facturar** de uno o más tramos del **mismo cliente** y tocá **Facturar seleccionados (N)**, o usá **Facturar** en un tramo individual.
2. Se abre el formulario de emisión prellenado con el cliente, un renglón por tramo, la descripción, los importes netos en pesos y la fecha de servicio. Podés revisar y ajustar los datos antes de emitir.
3. Si ARCA autoriza la factura, el tramo queda vinculado a ese comprobante y se muestra **Facturado** con número y CAE. Si queda pendiente de ARCA, se muestra **En proceso** y no se puede volver a facturar hasta consultar el estado. Si ARCA la rechaza, el tramo no queda vinculado y se puede reintentar.

> **La factura y la cuenta corriente son pasos distintos.** Emitir la factura electrónica desde el viaje no genera por sí sola el cargo en la cuenta corriente del cliente. El cargo se registra al formalizar el tramo en **Cierre comercial** (modalidad **Factura emitida**, con tipo, punto de venta y número). Hasta que se formaliza, el tramo sigue pendiente en el cierre comercial y su deuda prevista sigue dentro del saldo del cliente.

## 15. Cuenta corriente del cliente: cómo funciona

### 15.1 Qué genera deuda y cuándo

La deuda del cliente se organiza **por tramo**. Cada tramo tiene un cliente y un flete de facturación. Hay dos niveles:

1. **Deuda prevista.** Se genera automáticamente cuando un tramo tiene cliente y flete de facturación, aunque el viaje todavía esté abierto. Se guarda en la moneda original del flete con la cotización del viaje. **No** entra al libro de cuenta corriente, no recibe imputaciones de cobros y no reemplaza a la formalización. Suma al saldo total del cliente y se muestra como **Previsto - A formalizar**.
2. **Deuda formalizada.** Nace cuando el tramo de un viaje **Finalizado** se formaliza en **Cierre comercial** con memo autorizado, factura emitida o cierre comercial aprobado. Ahí se registra un único cargo (Debe) en ARS a la cotización de la fecha del documento, que queda congelada. Es el único asiento que entra al libro.

Qué pasa con la deuda prevista:

| Situación | Efecto en la deuda prevista |
|---|---|
| Crear o editar un tramo con cliente y flete de facturación | Se crea o se reemplaza por la versión vigente. Si cambia cliente, moneda, flete o cotización, cambia el saldo del cliente. |
| Quitar cliente o flete, anular el tramo o cancelar el viaje | Se cancela el previsto. |
| Tramo con cliente pero sin flete de facturación | Queda **sin valorizar**: no suma al saldo y se lista aparte con el enlace para cargar el flete. |
| Formalizar el tramo | El previsto pasa a formalizado y apunta al cargo definitivo; no se duplica el documento ni el asiento. |
| Anular el cargo o reabrir un no cobrable | El tramo vuelve a prever deuda con los datos actuales. |
| Exceptuar un viaje (con motivo y permiso de formalizar) | Los tramos de ese viaje dejan de sumar a la deuda prevista. Al levantar la excepción vuelven a prever con los datos del momento. |

> **Viajes ya cargados.** Los tramos que existían antes de que funcionara la deuda prevista no generan previsto retroactivamente: empiezan a prever deuda la próxima vez que se editan. Si un cliente no aparece en el listado de cuenta corriente, puede que solo tenga tramos sin flete o sin cliente.

### 15.2 Cierre comercial: formalizar, no cobrable y anular

La pantalla **Cierre comercial** muestra los tramos de viajes **Finalizados** que no están anulados. Tiene cuatro pestañas:

- **Pendientes:** tramos con cliente que todavía no se formalizaron ni se marcaron no cobrables.
- **Sin cliente:** tramos a los que les falta el cliente. Se puede entrar al viaje con **Cargar cliente en el viaje** o marcar **No cobrable**.
- **Formalizados:** tramos que ya tienen un cargo vigente, con el documento y el importe del cargo.
- **No cobrables:** tramos cerrados sin generar deuda, con su motivo. Se pueden **Reabrir** con motivo.

La Figura 22 muestra la pantalla **Cierre comercial** en la pestaña **Pendientes**.

![Figura 22. Cierre comercial: pestañas por estado, búsqueda y tramos de viajes finalizados pendientes de formalizar.](screenshots/manual-viajes/fig22-cierre-comercial.png)

Dentro de la cola se puede buscar por cliente, origen, destino o número de viaje. Las acciones son:

- **Formalizar.** Abre el modal **Formalizar el cobro** con:
  - **Cómo se formaliza:** Memo autorizado, Factura emitida o Cierre comercial aprobado. El texto de ayuda de cada opción explica cuándo corresponde.
  - Si es **Factura emitida**: tipo de factura, punto de venta y número.
  - Si es **Memo autorizado**: número o referencia del memo y fecha de autorización.
  - Si es **Cierre comercial aprobado**: fecha de aprobación. El sistema emite una liquidación interna no fiscal con número propio.
  - **Importe del documento**, moneda y cotización definitiva a ARS. La fecha no puede ser futura. La cotización queda congelada a la fecha del documento (por defecto se propone la vigente del catálogo; si no hay, se ingresa).
  - **Observaciones.**
  - Vista previa: muestra el cargo en pesos que se va a registrar y la diferencia contra el flete estimado del viaje.

  Al confirmar con **Formalizar y registrar cargo**, se crea un único Debe en el libro por ese tramo. Si un tramo ya tiene cargo vigente, el sistema no permite formalizarlo dos veces: hay que anular el cargo y volver a formalizar. La diferencia entre el estimado del viaje y el importe del documento queda registrada en la auditoría.

- **No cobrable.** Pide un motivo (entre 5 y 500 caracteres) y cierra el tramo sin generar deuda. Es distinto de "sin factura": si después se cobra por memo o cierre interno, hay que reabrirlo.
- **Reabrir** (en No cobrables): devuelve el tramo a Pendientes y lo registra con quién lo reabrió y el motivo.
- **Anular** (en Formalizados): agrega un contraasiento en la cuenta corriente con la fecha del día y devuelve el tramo a Pendientes. No se puede anular un cargo que tenga pagos imputados vigentes: primero hay que anular esos cobros o recibos. El cargo original queda visible como anulado.

La Figura 23 muestra el modal **Formalizar el cobro**, con la modalidad elegida, el documento, el importe y la vista previa del cargo que se va a registrar.

![Figura 23. Formalizar el cobro: modalidad (memo, factura o cierre comercial), documento, importe, moneda y cotización.](screenshots/manual-viajes/fig23-formalizar-cobro.png)

### 15.3 Listado de cuenta corriente de clientes

En **Cuenta corriente clientes** se ve el resumen general y el listado de clientes con movimientos o deuda prevista. Las tarjetas superiores muestran:

- **Saldo total:** formalizado más previsto, con el desglose de cada parte.
- **Valorización actual:** el saldo total convertido a las cotizaciones vigentes del catálogo de la empresa. Es informativa y no genera asientos. Si falta la cotización de una moneda con saldo, se muestra **No disponible**.
- **Formalizado:** saldo del libro (Debe menos Haber).
- **Deuda prevista:** suma de los tramos todavía no formalizados, con su estimado en pesos; avisa si hay tramos sin flete cargado (sin valorizar).
- **Saldos a favor:** lo que la empresa le debe al cliente, por moneda.

El listado tiene una columna por moneda con saldo en moneda original, columnas de saldo en ARS y valorización, deuda prevista y último movimiento. Se puede filtrar por moneda y buscar por nombre o CUIT. El botón **Abrir cuenta / saldo inicial** permite elegir un cliente que todavía no tiene movimientos para abrir su estado de cuenta y cargar el saldo inicial si hace falta. La Figura 24 muestra el listado con el saldo total, su desglose y la deuda prevista incluida.

![Figura 24. Cuenta corriente de clientes: saldo total con desglose formalizado/previsto, valorización actual, columnas por moneda y deuda prevista.](screenshots/manual-viajes/fig24-cuenta-corriente-listado.png)

### 15.4 Estado de cuenta del cliente

Al abrir un cliente se ve su estado de cuenta completo:

- **Tarjetas por moneda:** saldo pendiente o a favor en la moneda original, con el desglose de formalizado y previsto, y el histórico formalizado en pesos. La tarjeta **Saldo total** muestra el consolidado en pesos con su desglose, y **Valorización actual** el valor a cotizaciones vigentes.
- **Tramos de viajes sin formalizar:** lista los tramos previstos en la moneda original y los tramos sin valorizar. Ahí se puede **Exceptuar viaje #N** con motivo o **Volver a prever deuda**, según corresponda.
- **Documentos:** cada cargo formalizado o previsto, con fecha, documento, modalidad, moneda, importe original, pagado, saldo pendiente, cotización congelada con fecha, equivalente en pesos y estado de cobranza. Los previstos aparecen como **Previsto - A formalizar** y no se pueden imputar.
- **Recibos** (si tenés permiso): los recibos del cliente con su estado y pendientes.
- **Cobros:** cada cobro con fecha, medio, moneda, importe original, cotización con su fuente, equivalente en ARS, referencia, imputaciones y diferencias de cambio. Un cobro pendiente se puede **Acreditar**; un cobro vigente se puede **Anular cobro** con motivo.
- **Movimientos:** el libro completo, con filtro por moneda. Cada fila muestra fecha, tipo de movimiento, origen (por ejemplo "500,00 USD x 1600 (catálogo, fecha)"), Debe, Haber y saldo acumulado en pesos. Los movimientos anulados se ven atenuados y los cargos anulados se marcan como **Anulado**.

La Figura 25 muestra el estado de cuenta de un cliente con saldo formalizado y un tramo previsto pendiente de formalizar.

![Figura 25. Estado de cuenta del cliente: saldos por moneda, saldo total con desglose, tramos sin formalizar, documentos y movimientos.](screenshots/manual-viajes/fig25-estado-cuenta.png)

Acciones disponibles según permisos:

- **Nuevo recibo** (si tenés permiso para registrar recibos): abre el formulario de recibo del cliente.
- **Registrar cobro:** cobro suelto, con fecha, medio (Efectivo, Transferencia, Cheque o eCheq), importe, moneda, cotización, referencia, observaciones y la opción de imputar a documentos pendientes de la misma moneda. La casilla **El cobro todavía no impacta en la cuenta corriente** lo deja diferido para acreditarlo después. Muestra el equivalente en pesos antes de confirmar.
- **Cargar saldo inicial:** disponible si el cliente todavía no tiene uno. El saldo es **a cobrar al cliente** o **a favor del cliente**, con fecha, referencia de respaldo, importe, moneda y cotización si no es ARS. Hay uno solo vigente por cliente; si te equivocaste, se anula y se vuelve a cargar.
- **Anular** un cargo desde el listado de movimientos o documentos (si tiene permiso y no tiene cobros imputados).

### 15.5 Cobros, recibos e imputación

**Cómo baja la deuda un cobro.** Un cobro se registra en su moneda y con la cotización de ese momento. Se imputa a documentos (cargos) del mismo cliente y de la **misma moneda**. Lo que no se imputa queda como anticipo, es decir, saldo a favor del cliente en esa moneda, y descuenta del saldo total. No se imputa deuda prevista: solo documentos formalizados. Las monedas distintas no se compensan solas.

**Diferencia de cambio.** Cada documento conserva la cotización con la que nació (su valor histórico en pesos). Si un cobro en moneda extranjera se registra a otra cotización, al imputarlo se calcula la diferencia de cambio y se asienta como movimiento propio. La deuda en la moneda original baja por el importe imputado, y el consolidado histórico en pesos queda coherente.

Ejemplo: factura de USD 2.800 a 1.500 = Debe ARS 4.200.000. Un pago de USD 1.000 a 1.600 registra un Haber de ARS 1.600.000 y una diferencia de cambio al Debe de ARS 100.000. El saldo queda en USD 1.800 y el histórico en ARS 2.700.000. Si el cobro se anula, se revierte con contraasiento y la deuda vuelve a USD 2.800 / ARS 4.200.000.

**Registrar un cobro suelto.** Desde el estado de cuenta, **Registrar cobro** permite indicar de una vez a qué documentos imputar el importe. Si la suma de las imputaciones supera el importe del cobro, el botón queda deshabilitado y se avisa. Lo que no se imputa queda como saldo a favor. La Figura 26 muestra el modal **Registrar un cobro**.

![Figura 26. Registrar un cobro: fecha, medio, importe, moneda, cotización, referencia y opción de cobro diferido.](screenshots/manual-viajes/fig26-registrar-cobro.png)

**Recibo de cobranza.** Para cobros con comprobante y varios medios, usá **Nuevo recibo** desde el estado de cuenta (o **Recibos de cobranza** en la barra lateral). En el formulario **Nuevo recibo de ...**:

1. **Datos del recibo:** sucursal, serie, fecha de emisión, fecha de recepción efectiva del pago y observaciones.
2. **Medios de pago:** agregá una línea por medio. Tipos: Efectivo, Transferencia bancaria, Cheque físico, eCheq. Cada línea tiene moneda, importe y, si no es ARS, cotización. La transferencia pide banco, cuenta de destino, titular, fecha de transferencia y referencia. El cheque y el eCheq piden banco emisor, número, librador, CUIT del librador, fechas de emisión, pago y recepción.
3. **Imputar a documentos pendientes:** por cada documento se imputa en su moneda, solo con lo que el recibo cobra en esa moneda. El botón **Aplicar por antigüedad** reparte automáticamente de los documentos más viejos a los más nuevos. Si un documento es de una moneda en la que el recibo no tiene medios, aparece deshabilitado con el aviso correspondiente. Lo que no se imputa queda como saldo a favor en su moneda.
4. El resumen muestra, por moneda, lo que cobra el recibo y lo que reduce la deuda; el equivalente en pesos es informativo. Se puede **Guardar borrador** o **Confirmar recibo** (si tenés permiso). Al confirmar se numera el recibo (por ejemplo PRU-000001) y **todos los medios del recibo reducen la deuda en el acto**; no hay que esperar una segunda acreditación. Si después un cheque se rechaza, se registra el débito que corresponda en tesorería.
5. En el detalle del recibo confirmado se pueden adjuntar comprobantes (PDF, JPG, PNG o WEBP hasta 10 MB), **Imprimir PDF**, **Imputar** lo que haya quedado disponible a un documento de la misma moneda, y **Anular recibo** con motivo. La anulación revierte cada cobro con su contraasiento y los documentos recuperan el saldo; no se puede anular si un cheque ya fue depositado, endosado, acreditado o rechazado, o si la transferencia ya fue conciliada en tesorería.

La Figura 27 muestra la parte superior del formulario **Nuevo recibo de cobranza** con los datos del recibo y el primer medio de pago.

![Figura 27. Nuevo recibo de cobranza: datos del recibo, medios de pago y, más abajo, imputación a documentos e importe por moneda.](screenshots/manual-viajes/fig27-nuevo-recibo.png)

### 15.6 Correcciones: nada se borra

La cuenta corriente es un libro de solo inserción: no se editan ni se borran cargos, cobros o recibos. Para corregir:

- Un **cargo formalizado** se anula con contraasiento y, si corresponde, se vuelve a formalizar el tramo. Si el cargo tiene cobros imputados, primero se anulan esos cobros o recibos.
- Un **cobro** se anula con motivo; se revierten las diferencias de cambio asociadas.
- Un **recibo confirmado** se anula completo, con motivo, y cada medio se revierte.
- Un **tramo no cobrable** se reabre con motivo.
- Un **saldo inicial** equivocado se anula y se carga de nuevo (solo puede haber uno vigente por cliente).

Todas las altas, anulaciones, reaperturas, excepciones y formalizaciones quedan registradas en la auditoría con usuario y motivo cuando corresponde.

## 16. Problemas frecuentes y cómo resolverlos

| Síntoma o mensaje | Causa probable | Qué hacer |
|---|---|---|
| No aparece **Nuevo viaje** o faltan botones de carga | Tu usuario no tiene permiso de operar viajes | Pedí a Administración el permiso **viajes.operar**. |
| No se puede cerrar el viaje; el botón está deshabilitado | Algún tramo activo no tiene flete de facturación o base de liquidación completa | Leé el mensaje: indica los tramos. Completalos editando el tramo; si es Por toneladas, cargá toneladas y precio. |
| El viaje figura como **Recorrido cerrado** y sigue **En curso** | Todos los tramos tienen fecha de fin pero falta el cierre manual | Entrá al viaje, cargá fecha y odómetro de regreso y tocá **Cerrar y generar lectura**. |
| "Hay más de un chofer. La liquidación se calcula cuando hay un chofer responsable." | El viaje tiene más de un chofer asignado | Dejá un solo chofer en el viaje (Editar viaje) para poder liquidar; si necesitás los dos, coordiná con Administración. |
| "El chofer no tiene un porcentaje de liquidación definido." | No hay porcentaje en el viaje, ni en el maestro del chofer, ni porcentaje por defecto de la empresa | Cargá el porcentaje en **Equipo y choferes > Guardar %** o pedí que se cargue en Maestros de Viajes. |
| "Faltan las bases de liquidación de los tramos X." | Un tramo no tiene monto acordado o, en Por toneladas, le faltan toneladas o precio | Editá el tramo y completá el acuerdo con el chofer. |
| El sistema avisa que usa el porcentaje por defecto de la empresa | El chofer no tiene fila propia en el maestro de porcentajes | Es informativo. Si corresponde otro porcentaje, fijalo en el viaje o en Maestros. |
| Al cerrar aparecen avisos de "No hay combustible/gastos" | No se cargaron esos movimientos o quedaron sin imputar | Revisá si corresponde; se puede cerrar igual, pero el costo y el margen quedarán incompletos. |
| "El tramo tiene combustible o gastos imputados..." al anular | El tramo tiene costos asignados | Editá esas cargas/gastos y pasalos a otro tramo o a **Todo el viaje**; después anulá el tramo. |
| No se puede editar un viaje o un gasto | El viaje está Finalizado o Cancelado | Un viaje finalizado no se modifica. Solo se puede completar el precio de combustible que haya quedado sin precio. |
| "La suma de las imputaciones supera el importe del cobro" | Imputaste más que el importe del cobro | Reducí los importes imputados o aumentá el importe del cobro. |
| "No se compensan monedas distintas" | Intentaste imputar un cobro en una moneda a un documento de otra moneda | Registrá el cobro en la moneda del documento o dejà el saldo a favor en su moneda. |
| "El tramo ya tiene el cobro formalizado..." | Ya existe un cargo vigente para ese tramo | Anulá el cargo en Cierre comercial (Formalizados > Anular) y volvé a formalizar. |
| "El cargo tiene pagos imputados..." al anular | El cargo tiene cobros aplicados | Anulá primero los cobros o recibos imputados; después anulá el cargo. |
| "El cliente ya tiene un saldo inicial..." | Ya hay un saldo inicial vigente | Anulá el saldo inicial existente y cargalo de nuevo. |
| "No disponible" o "Sin cotización" en el saldo | Falta la cotización de una moneda con saldo | Cargá o corregí la cotización en el viaje/tramo correspondiente o en el documento al formalizar; para la valorización actual, revisá el catálogo de cotizaciones. |
| "No hay conceptos por día" en Diario de bordo | Faltan conceptos de haber con unidad Día | Creá el concepto de estadía desde el mismo campo con **Crear el concepto acá mismo** o pedile a Administración que lo cargue en Maestros de Viajes. |
| Conflicto al guardar: equipo o chofer ocupado | El tractor, acoplado o chofer se superpone con otro viaje activo | Elegí otra unidad, otro chofer u otra fecha. |
| No se puede anular un recibo | Un cheque ya entró en tesorería o la transferencia fue conciliada | Resolvelo primero en tesorería; el recibo no se anula en ese estado. |

## 17. Referencias de figuras, pantallas y rutas

Todas las figuras fueron capturadas el 16/12/2026 en el entorno de pruebas (staging) con el usuario de demostración y datos ficticios de la empresa demo. Los importes, números de viaje y nombres de clientes de las capturas son de ejemplo y no coinciden necesariamente con los ejemplos numéricos de esta guía. El viaje #4 que aparece en varias capturas (ficha En curso, tramos y edición) fue un viaje de prueba creado solo para ilustrar la ficha y se anuló al terminar la sesión de capturas.

Las rutas de la tabla son relativas al acceso del sistema. En producción el sistema se sirve en `https://vogelconsultoria.com.ar/mantenimiento/`; en el entorno de pruebas de las capturas las mismas rutas cuelgan de la raíz. En ambos casos, el recorrido recomendado es entrar por el portal (`/inicio`) y usar los menús; las rutas se incluyen como referencia para soporte o marcadores.

| Figura | Pantalla | Cómo llegar | Ruta relativa |
|---|---|---|---|
| 1 | Portal de inicio | Ingresar al sistema | `inicio` |
| 2 | Viajes operativos | Menú Viajes > Viajes operativos | `viajes/operativos` |
| 3 | Tablero de viajes operativos | Menú Viajes > Resumen, o botón Tablero | `viajes/operativos/dashboard` |
| 4 | Iniciar viaje: datos del viaje | Viajes operativos > Nuevo viaje | `viajes/operativos/nuevo` |
| 5 | Iniciar viaje: tramos de flete | Misma pantalla, panel Tramos de flete | `viajes/operativos/nuevo` |
| 6 | Ficha del viaje En curso | Viajes operativos > Ver viaje | `viajes/operativos/{id}` |
| 7 | Editar viaje y Anular viaje | Ficha del viaje > Editar viaje / Anular viaje | `viajes/operativos/{id}` |
| 8 | Sección Tramos del viaje | Ficha del viaje > pestaña Tramos | `viajes/operativos/{id}` (ancla Tramos) |
| 9 | Editar tramo | Tramos > Editar | `viajes/operativos/{id}/tramos/{tramo}` (POST) |
| 10 | Cargar combustible | Ficha del viaje > Cargar combustible | `viajes/operativos/{id}/combustible` (POST) |
| 11 | Detalle de combustible | Ficha del viaje > Combustible | `viajes/operativos/{id}` (sección Combustible) |
| 12 | Cargar gasto | Ficha del viaje > Cargar gasto | `viajes/operativos/{id}/gastos` (POST) |
| 13 | Cargar haber o estadía | Ficha del viaje > Cargar haber | `viajes/operativos/{id}/haberes` (POST) |
| 14 | Diario de bordo | Ficha del viaje > Diario de bordo | `viajes/operativos/{id}/diario-bordo` (POST) |
| 15 | Caja del chofer | Ficha del viaje > Caja del chofer | `viajes/operativos/{id}/caja` (POST) |
| 16 | Liquidación en la ficha | Ficha del viaje > Liquidación | `viajes/operativos/{id}` (ancla Liquidación) |
| 17 | Resultado para la empresa | Ficha del viaje > Resultado para la empresa | `viajes/operativos/{id}/resultado-empresa` |
| 18 | PDF liquidación del chofer | Ficha del viaje > PDF liquidación del chofer | `viajes/operativos/{id}/liquidacion-chofer.pdf` |
| 19 | Cierre del viaje | Ficha del viaje > Cierre | `viajes/operativos/{id}` (ancla Cierre) |
| 20 | Confirmación de cierre | Cierre del viaje > Cerrar y generar lectura | Diálogo de confirmación |
| 21 | Viaje Finalizado | Ficha de un viaje cerrado | `viajes/operativos/{id}` |
| 22 | Cierre comercial | Menú Viajes > Cierre comercial | `viajes/cierre-comercial` |
| 23 | Formalizar el cobro | Cierre comercial > Pendientes > Formalizar | `viajes/cierre-comercial/tramos/{tramo}/formalizar` (POST) |
| 24 | Cuenta corriente de clientes | Menú Viajes > Cuenta corriente clientes | `clientes/cuenta-corriente` |
| 25 | Estado de cuenta del cliente | Cuenta corriente > elegir cliente | `clientes/cuenta-corriente/{cliente}` |
| 26 | Registrar un cobro | Estado de cuenta > Registrar cobro | `clientes/cuenta-corriente/{cliente}/cobranzas` (POST) |
| 27 | Nuevo recibo de cobranza | Estado de cuenta > Nuevo recibo, o menú Viajes > Recibos de cobranza | `clientes/recibos/nuevo/{cliente}` |

### Otras pantallas y documentos de consulta

| Pantalla o documento | Cómo llegar | Ruta relativa |
|---|---|---|
| Combustible sin precio | Menú Viajes > Combustible sin precio | `viajes/operativos/combustible-sin-precio` |
| Recibos de cobranza (listado) | Menú Viajes > Recibos de cobranza | `clientes/recibos` |
| Maestros de Viajes | Menú Viajes > Maestros | `viajes/maestros` |
| Historial importado (solo lectura) | Menú Viajes > Historial | `viajes` |
| Rentabilidad histórica | Menú Viajes > Rentabilidad | `viajes/rentabilidad` |
| PDF resumen del viaje (empresa) | Ficha del viaje > Resultado para la empresa > Resumen del viaje (PDF) | `viajes/operativos/{id}/resumen.pdf` |
| PDF liquidación del chofer | Ficha del viaje > PDF liquidación del chofer | `viajes/operativos/{id}/liquidacion-chofer.pdf` |

---

**Fin de la guía.** Ante una duda sobre un dato que no coincide con el tablero, el remito o la cuenta del cliente, no cierres el viaje ni formalices el tramo hasta aclararlo. Las correcciones posteriores se hacen con anulaciones y contraasientos, nunca borrando historia.
