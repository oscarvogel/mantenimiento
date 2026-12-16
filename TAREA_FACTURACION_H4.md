# TAREA — Facturación H4: fechas de servicio (ARCA 10049) y PDF con el modelo de factura

Bounded context: **14. Facturación electrónica**. Agente propietario: Facturación.
Fecha: 14/12/2026. Rama: `feat/facturacion-servicios-pdf` (sale de `feat/facturacion-viajes`, PR #651).

Antes de empezar, leé completa la skill `.agents/skills/clean-ddd-hexagonal/SKILL.md`
y respetá `AGENTS.md` (dirección de dependencias, migraciones, tests). Leé también
`docs/CONTRATOS_ENTRE_CONTEXTOS.md` antes de tocar el contrato Viajes → Facturación.

## Objetivo

1. Que un comprobante con concepto **2 (Servicios)** o **3 (Productos y servicios)**
   se autorice en ARCA: hoy ARCA lo rechaza con el código **10049** porque
   mantenimiento no envía `FchServDesde`, `FchServHasta` ni `FchVtoPago`.
2. Que el PDF del comprobante siga el modelo de referencia
   `C:\fe\facturas\FACTURA_C-000300000470.pdf` y que una Factura C no muestre IVA
   discriminado.

## Evidencia (staging fasa_189, commit e97a41a5)

- Comprobante 4 (Factura C, concepto Servicios, viaje #9999): rechazado con
  `10049: Los campos FchServDesde, FchServHasta, FchVtoPago ... Son obligatorios cuando
  el campo Concepto es igual a 2 o 3`.
- `PrepararFacturaDeViajeForm` propone `concepto = 2`, pero el formulario no tiene campos
  de fechas de servicio y `VogelPortalArcaGateway::authorize()` no los envía.
- El PDF de la Factura C 00000105 muestra "Neto gravado", "IVA ARS 0,00" y una columna
  "IVA %"; no tiene el recuadro de la letra con el código ni la leyenda "Original".

## Contrato del portal (ya publicado, no se modifica)

`portal.vogelconsultoria.com.ar`, API de facturación (`docs/api-facturacion-electronica.md`
del repo `automatizaciones_arca`, sección "Concepto 2 y 3"):

- Campos opcionales en el body de emisión, formato `YYYYMMDD`:
  `fch_serv_desde`, `fch_serv_hasta`, `fch_vto_pago`.
- Con concepto 2 o 3 los tres son obligatorios; si falta uno, el portal responde `422`
  sin llamar a ARCA.
- Con concepto 1 se ignoran: **no los envíes** con concepto 1.
- `fch_serv_desde` no puede ser posterior a `fch_serv_hasta`.
- El detalle y la consulta por referencia los devuelven.

## Parte A — Fechas de servicio

### Modelo de datos

Migración nueva (no edites migraciones existentes) sobre `comprobantes_venta`:

- `fecha_servicio_desde` DATE NULL, `fecha_servicio_hasta` DATE NULL,
  `fecha_vencimiento_pago` DATE NULL.
- `down()` que las elimina.
- Comprobantes existentes quedan con NULL (son concepto 1 o fueron rechazados).

### Dominio y aplicación

- `ComprobanteEmisionInput`, `EmitirComprobanteCommand`, `ComprobanteParaAutorizar`
  (y lo que corresponda en `Domain/Facturacion/Comprobante`) llevan las tres fechas como
  `?DateTimeImmutable`. Las fechas no son strings sueltos en el dominio.
- Regla (en dominio o en `PrepararEmisionComprobante`, sin CodeIgniter):
  - Concepto 2 o 3 → las tres fechas son obligatorias. Mensaje en lenguaje humano, p. ej.
    "Para facturar servicios indicá el período del servicio y el vencimiento del pago."
  - `desde` no puede ser posterior a `hasta`.
  - `vencimiento_pago` no puede ser anterior a la fecha del comprobante.
  - Concepto 1 → las tres se descartan (se guardan NULL), aunque vengan cargadas.
- El servidor vuelve a validar todo: no confiar en el frontend.

### Infraestructura

- `CodeIgniterComprobanteRepository` persiste y lee las tres columnas.
- `VogelPortalArcaGateway::authorize()` agrega `fch_serv_desde`, `fch_serv_hasta` y
  `fch_vto_pago` en formato `Ymd` **solo** cuando el concepto es 2 o 3.
- Revisá que el reintento y la consulta por referencia (`ConsultarEstadoComprobante`) no
  pierdan las fechas.

### Presentación (formulario de emisión)

- `frontend/src/pages/facturacion/ComprobanteFormPage.vue` y el controlador
  `FacturacionComprobantes`: al elegir concepto 2 o 3 aparecen tres campos de fecha
  ("Servicio desde", "Servicio hasta", "Vencimiento del pago"); con concepto 1 se
  ocultan y no se envían.
- Valores por defecto en el formulario manual: `desde` = primer día del mes de la fecha
  del comprobante, `hasta` = fecha del comprobante, `vencimiento` = fecha del comprobante.
- Al cambiar la fecha del comprobante no se pisan fechas que el operador ya editó.
- Errores por campo, con `old()` al volver del POST, como el resto del formulario.

### Facturar desde un viaje

- `PrepararFacturaDeViajeForm` sigue proponiendo concepto 2 y además precarga:
  `desde` = la `fecha_fin` más temprana de los tramos elegidos, `hasta` = la más tardía,
  `vencimiento` = fecha del comprobante. Si algún tramo no tiene `fecha_fin` (no debería,
  solo se facturan tramos cerrados), usar la fecha del comprobante.
- Todo sigue siendo editable antes de emitir.

## Parte B — PDF con el modelo de factura

Rehacer `FpdfComprobantePdfGenerator` (sigue siendo FPDF, sin dependencias nuevas)
tomando como referencia visual `C:\fe\facturas\FACTURA_C-000300000470.pdf`. Abrí el PDF
para verlo. Es una **referencia de estilo**, no se copia su contenido.

### Encabezado (A4, una franja superior oscura como el modelo)

- Izquierda: razón social del emisor en negrita, domicilio comercial, localidad y
  provincia, condición frente al IVA. Sin logo por ahora (no hay logo de empresa en el
  sistema): dejá el espacio resuelto con la razón social.
- Centro: recuadro con la **letra** (A, B o C) grande y debajo `COD.NN` con el código ARCA
  del tipo (Factura A = 01, B = 06, C = 11, y los que ya soporte el sistema).
- Derecha: "Original", el nombre del comprobante ("Factura"), `Nro: PPPPP-NNNNNNNN`
  (punto de venta a 5 dígitos, número a 8), fecha, CUIT, IIBB, fecha de inicio de
  actividades.
- Se conserva el aviso **HOMOLOGACIÓN** cuando el CUIT del certificado no coincide con el
  CUIT legal (comportamiento actual de H3b), visible pero sin romper el encabezado.

### Bloque del cliente

- Cliente (nombre), CUIT/DNI con su tipo, dirección, localidad, provincia, condición de
  IVA.
- Si el concepto es 2 o 3: "Período facturado: desde – hasta" y "Vencimiento de pago".
- La dirección, localidad y provincia salen del padrón `clientes`
  (`direccion`, `localidad`, `provincia`), leídas por el puerto de lectura del cliente,
  siempre filtrando por `empresa_id`. Si faltan, la fila se omite (no imprimir "null").

### Renglones

- Columnas: Código (número de renglón), Descripción, Cantidad, Precio, Importe.
- **Encabezados visibles** (en el modelo de referencia quedaron invisibles: no repetir ese
  error).
- Descripción con salto de línea si no entra; la fila crece en alto.
- Cantidad con hasta 4 decimales sin ceros de más (`1` en vez de `1,0000`); precio e
  importe con 2 decimales y formato argentino.
- Para Factura A además la columna de alícuota de IVA. **Para B y C no** se muestra IVA.

### Totales

- Factura C (y B): Subtotal, No gravado (`imp_tot_conc`), Exento (`imp_op_ex`),
  Otros tributos (solo si `imp_trib` > 0) y **Total** destacado. Sin línea de IVA.
- Factura A: Neto gravado, IVA discriminado por alícuota, No gravado, Exento, Tributos y
  Total.
- Moneda con su nombre ("Pesos", "Dólares", "Euros"), no el código `PES`; la cotización
  solo si la moneda no es pesos.

### Pie

- QR fiscal a la izquierda (el mismo `QrFiscal::url()`, sin cambios en su contenido) y al
  lado "C.A.E." y "Vto. CAE".
- Línea final de texto chico: "Comprobante generado por Vogel Consultoría -
  vogelconsultoria.com.ar".
- Numeración de página si hay más de una página; el encabezado del comprobante se repite
  en cada página.

### Ficha y listado (cambios chicos en pantalla)

- En listado y ficha, un comprobante sin número no se muestra como "Borrador" si su
  estado es Rechazado, Error o Pendiente: mostrar "Sin número".
- En la ficha de un rechazado, el mensaje de ARCA aparece una sola vez arriba (hoy se
  repite en el bloque de error, en Observaciones y en el historial). En el historial
  alcanza con el código.
- La ficha muestra el período del servicio y el vencimiento de pago cuando existen.
- Moneda con su nombre en la ficha.

## Criterios de aceptación

1. Con concepto 2 o 3, el payload que arma `VogelPortalArcaGateway` incluye las tres
   fechas en `Ymd`; con concepto 1 no las incluye. (Test unitario del gateway con un
   cliente HTTP falso.)
2. Emitir con concepto 2 sin alguna de las fechas falla antes de llamar al gateway, con
   mensaje por campo. `desde > hasta` y `vencimiento < fecha` también fallan. (Tests del
   caso de uso con puertos falsos.)
3. Las tres fechas se persisten y se leen en MySQL/SQLite; la migración sube y baja.
4. El formulario de facturar viaje llega con concepto 2 y las tres fechas precargadas según
   la regla de tramos. (Test de `PrepararFacturaDeViajeForm` y del JS si corresponde.)
5. El PDF de una Factura C no contiene los textos "IVA" ni "Neto gravado" en el bloque de
   totales y sí "Subtotal", "No gravado", "Exento", "Total", la letra "C" y "COD.11".
   (Test que genera el PDF y lo inspecciona; FPDF permite generarlo sin compresión.)
6. El PDF de una Factura A discrimina el IVA por alícuota.
7. El PDF de un concepto 2 muestra el período y el vencimiento de pago.
8. El número se imprime como `00001-00000105`.
9. Listado y ficha muestran "Sin número" para rechazados/error/pendientes.
10. Ningún test existente se borra, se saltea ni se debilita.

## Casos límite

- Comprobante concepto 2 emitido antes de esta tarea (fechas NULL): el PDF y la ficha no
  fallan; simplemente no muestran el período.
- Cliente sin dirección: el PDF omite esas filas.
- Descripciones largas y muchos renglones: el PDF pasa a una segunda página sin pisar los
  totales ni el pie.
- Moneda distinta de pesos: muestra la cotización.
- El portal responde 422 por fechas (no debería, si validamos antes): se muestra como
  rechazo con el mensaje del portal, no como excepción.
- Aislamiento: la lectura de datos del cliente para el PDF filtra por `empresa_id`.

## Fuera de alcance

- Cambios en el portal (`automatizaciones_arca`): ya soporta las fechas.
- Logo de la empresa, forma de pago en el comprobante y "Duplicado"/"Triplicado".
- Notas de crédito/débito, anulación.
- Cambiar el tipo de comprobante sugerido para viajes (hoy Factura C fija) o la condición
  de IVA del emisor TSA: queda como decisión pendiente del cliente.
- Deploy a staging o producción, commits y push.

## Comandos que deben pasar

```
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage"
```
```
cd frontend && npx vitest run
```
```
cd frontend && npm run build
```
Además `php -l` sobre cada archivo PHP modificado.

Nota: el `phpunit.xml` local está corrupto y no se toca; usar siempre `-c phpunit.dist.xml`.

No hagas commit ni push. No modifiques `TAREA.md` ni los otros `TAREA_*.md`.
