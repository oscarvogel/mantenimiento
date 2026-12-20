# Prueba de emisión en homologación en staging — Facturas A, B, E, percepción de Misiones y factura desde viaje — 20/12/2026

**Pedido del usuario.** Probar en staging (`fasa_189`, homologación) la emisión de
comprobantes **Factura A, B y E**; revisar si corresponde emitir con **percepción de
Ingresos Brutos de Misiones**; y después **emitir una factura desde un viaje**.

**Entorno verificado.** Staging = Docker/Coolify, proyecto `mantenimiento` (id 3),
environment `staging` (id 4), aplicación `mantenimiento-staging`
(`bdqictyu4q5xkfuh6aoh7sr8`), base `mantenimiento_staging` en el contenedor
`we7ppyik29cgwvfpf1plkw1y`, URL `https://mantenimiento.staging.186.5.245.12.sslip.io/`.
Producción (Ferozo) no se tocó.

- Primer deploy de la prueba: `main @ 2cd7eecf570476bce67d03a2e409a9c887b3053c`
  (`bdqictyu4q5xkfuh6aoh7sr8-20261220T120220`).
- Segundo deploy (con las correcciones): `main @ a2ad57ecc74952b71667d5dd283e76dfaeb8da8e`
  (`bdqictyu4q5xkfuh6aoh7sr8-20261220T123132`, healthy).

Datos de la empresa 4 (TSA) usados en la prueba:

- Conexión del Portal Vogel: `https://portal.vogelconsultoria.com.ar`, ambiente
  `homologacion`, `cuit_emisor = 20233472035`, clave cifrada presente.
- Emisor fiscal: CUIT `23280597864`, `PAWLUK DUBLIN, MARIELA ELISA`, fantasía `TSA`,
  domicilio `Concepción del Uruguay 2064`, Oberá, Misiones, CP `3360`, condición IVA
  `1` (Responsable Inscripto), IIBB `9146718849`, inicio `2009-07-01`.
- Alícuotas de facto en `facturacion_referencias_contables`: id 7 = código ARCA 3
  (0 %), id 8 = 4 (10,5 %), id 9 = 5 (21 %), id 10 = 6 (27 %), id 11 = 8 (5 %),
  id 12 = 9 (2,5 %).

## Preparación de la prueba (solo staging)

- Se agregó el permiso `facturacion.configurar` al rol global `Administrador`
  (rol 1) en staging: 1 fila en `rol_permisos`, alineado con producción. Se dejó
  así; no se revirtió.
- Se creó un usuario temporal QA id 25 (`qa.facturacion@tsa.local`, empresa 4, rol 1)
  para usar la interfaz con sesión real. **Al terminar se eliminó** (junto con sus
  `usuario_roles` y 45 notificaciones generadas); verificado: 0 filas.
- Se creó el cliente de prueba id 361 `Receptor Prueba Factura A SRL`, CUIT
  `30712345671`, tipo de documento 80, condición IVA 1 (Responsable Inscripto),
  domicilio en Oberá, Misiones, activo.
- Se agregó el tramo id 20 al viaje operativo 10 (número 9999), cliente 360, flete de
  facturación ARS `800.0000`, fechas 18 y 19/12/2026, para probar la factura desde un
  viaje con un tramo cerrado y sin vínculo vigente.
- El cliente 360 (`Consumidor Final Prueba H0`, DNI `12345678`, condición IVA 5) es el
  único cliente de la empresa 4 con datos fiscales ya cargados.

## Primera pasada (`main @ 2cd7eecf`)

- **Listado de comprobantes:** carga correctamente (7 registros), confirmando en
  staging la corrección del read model.
- **Pantalla Configuración de facturación:** carga pero **todos los campos aparecen
  vacíos** (URL, ambiente, timeout, CUIT del certificado, datos del emisor, condición
  de IVA, fechas) aunque la conexión y el emisor están guardados.
- **Factura C (id 8):** autorizada. Número `00000108`, CAE `86511221039758`, vence
  30/12/2026, total ARS 120,00, IVA 0 % sin discriminar. PDF descargado
  (`/mantenimiento/facturacion/8/imprimir`, 7.884 bytes, `%PDF-`).
- **Factura B (id 9):** **rechazada por ARCA con código 10051** — «Los importes
  informados en AlicIVA no se corresponden con los porcentajes.». Se había enviado
  cliente 360, tipo 6, alícuota 21 % (id de catálogo 9), neto 100, IVA 21, total 121.
- **Factura A:** no se intentó en esa pasada por el mismo defecto de alícuota.
- **Factura E:** no está implementada en el sistema (ver más abajo).

## Defectos corregidos — PR #694 (`fix(facturacion): codigo ARCA de alicuota y precarga de configuracion`)

### 1. La autorización enviaba el id interno de la alícuota en lugar del código de ARCA

Causa: `EmitirComprobante::paraAutorizar()` enviaba como `id` de cada elemento de
`alicuotasIva` el id de `facturacion_referencias_contables` (9 para 21 %) al gateway,
que lo copia tal cual al portal y éste a WSFEv1. La Factura C no lo expuso porque no
discrimina IVA y no se envía el objeto `Iva`.

Corrección (sin migraciones):

- `AlicuotaIva`, `AlicuotaCalculada` y `DetalleComprobanteInput` incorporan
  `codigoArca` (separado del id interno de persistencia).
- `PrepararEmisionComprobante` lo toma del read model de la empresa; `EmitirComprobante`
  lo propaga al cálculo de netos y lo envía en `alicuotasIva[].id`. Si falta el código
  de ARCA, la emisión se frena con un mensaje humano antes de llamar a ARCA.
- `CalculoDeNetos` conserva el código por alícuota y valida que el mismo id no aparezca
  con códigos distintos; `CodeIgniterComprobanteRepository` lo recupera del catálogo al
  reconstituir el comprobante.
- Tests nuevos: envío del código 5 (21 %) con id de catálogo 9, bloqueo sin código de
  ARCA, propagación y conflicto en `CalculoDeNetos`, reconstitución desde el repositorio.

### 2. La pantalla de Configuración pisaba los valores guardados con cadenas vacías

Causa: `FacturacionConfiguracion::oldSection()` devolvía siempre todas las claves con
`''` cuando no había input recordado; en Vue `old[campo] ?? conexion[campo]` tomaba
`''` en lugar del valor guardado.

Corrección: `oldSection()` solo incluye los campos que el input recordado trajo; si no
venía ninguno, la clave no existe y la pantalla usa el valor guardado. La API key sigue
sin recordarse ni rellenarse. Test HTTP nuevo: `old.conexion` y `old.emisor` quedan
vacíos sin input recordado.

### Evidencia del PR #694

- `php -l` sobre los 15 archivos modificados: sin errores.
- Suite PHPUnit completa (`phpunit -c phpunit.dist.xml`): **3518 tests, 14553
  aserciones, 53 omitidos, OK**.
- Tests HTTP de Facturación (configuración + comprobantes): 48 tests, 336 aserciones, OK.
- CI del PR en verde (3m12s) y merge a `main` en `a2ad57ec`.

## Segunda pasada (`main @ a2ad57ec`)

- **Configuración de facturación:** los campos muestran los valores guardados:
  `https://portal.vogelconsultoria.com.ar`, ambiente Homologación, timeout 60, CUIT del
  certificado `20233472035`, clave de API vacía con el aviso «clave configurada»,
  emisor completo (CUIT `23280597864`, razón social, fantasía `TSA`, domicilio,
  Oberá/Misiones, CP 3360, Responsable Inscripto, IIBB `9146718849`, inicio
  `2009-07-01`) y las 6 alícuotas con su código ARCA.
- **Factura B (id 10):** autorizada. Cliente 360, tipo 6, pto. venta 1, concepto
  Productos, fecha 20/12/2026, neto 100,00, IVA 21,00, total 121,00.
  Número `00000014`, CAE `86511221040951`, vence 30/12/2026. Referencia
  `fact-930e4b5ab312d5fd255134ed2d146ee4`. El rechazo anterior (id 9) queda como
  historial.
- **Factura A (id 11):** autorizada. Cliente 361 (CUIT `30712345671`, Responsable
  Inscripto), tipo 1, pto. venta 1, concepto Productos, fecha 20/12/2026, neto 100,00,
  IVA 21,00, total 121,00. Número `00000017`, CAE `86511221040980`, vence 30/12/2026.
  Referencia `fact-5e83840dd5fbc10750e4b1732caaa4ed`.
- **Factura desde viaje (id 12):** autorizada. Flujo
  `/mantenimiento/facturacion/emitir?viaje=10&tramos[]=20`, prellenado con cliente 360,
  Factura C, concepto Servicios, fechas de servicio 19/12/2026, vencimiento 20/12/2026,
  un renglón «Flete viaje #9999 tramo 2: Obera → Posadas» por ARS 800,00 con IVA 0 %.
  Número `00000109`, CAE `86511221041009`, vence 30/12/2026. Total ARS 800,00.
  - Vínculo creado en `comprobantes_venta_viajes`: comprobante 12 ↔ viaje 10 ↔
    tramo 20 ↔ cliente 360, importe facturado 800,00.
  - La ficha del comprobante muestra «Viajes facturados · Viaje #9999 · Tramo 2:
    Obera → Posadas · ARS 800,00».
  - La ficha del viaje operativo 10 muestra el tramo 2 como «Facturado — Factura
    00000109» y el tramo 1 sigue vinculado a la Factura 00000105.

### Comprobantes de la prueba en staging

| id | tipo | número | estado | CAE | neto | IVA | total |
|----|------|--------|--------|-----|------|-----|-------|
| 8 | Factura C | 00000108 | AUTORIZADO | 86511221039758 | 120,00 | 0,00 | 120,00 |
| 9 | Factura B | — | RECHAZADO (10051) | — | 100,00 | 21,00 | 121,00 |
| 10 | Factura B | 00000014 | AUTORIZADO | 86511221040951 | 100,00 | 21,00 | 121,00 |
| 11 | Factura A | 00000017 | AUTORIZADO | 86511221040980 | 100,00 | 21,00 | 121,00 |
| 12 | Factura C (viaje 9999, tramo 20) | 00000109 | AUTORIZADO | 86511221041009 | 800,00 | 0,00 | 800,00 |

Se dejaron como evidencia el cliente 361, el tramo 20 y los comprobantes 8 a 12 en
staging. El usuario QA temporal y el token temporal de Coolify se eliminaron.

## Revisión de percepción de Ingresos Brutos de Misiones

Normativa consultada: R.G. (DGR Misiones) 03/1993, artículos 12 y 13 según texto
vigente de la R.G. 02/2025 (ATM Misiones).

- Alícuota: **3,31 % sobre el precio neto** de la operación.
- Sujetos obligados: contribuyentes de alto interés fiscal y aquellos cuyas bases
  imponibles declaradas/determinadas del último ejercicio superen **$1.300.000.000**
  anuales de facturación bruta. Deben inscribirse hasta el 31/01 y actuar desde el
  01/02 del año siguiente (art. 1, R.G. 03/1993).
- Operaciones alcanzadas: ventas, locaciones y prestaciones gravadas a responsables
  inscriptos o no en IIBB cuando los bienes/servicios se reciban o tengan destino en
  Misiones, o el contribuyente tenga domicilio fiscal en Misiones, o la prestación se
  realice en jurisdicción de Misiones.
- No corresponde percepción si el importe de la percepción es **inferior a $10.000**
  (equivalente a un neto inferior a ~$302.114,80) o si se trata de operaciones con
  **consumidores finales**.

Datos observados en staging (`viajes_facturas`, empresa 4, historial importado del ERP;
el importe neto con signo es la suma de `total_ars` menos notas de crédito):

- 2024: ~$1.052 millones.
- 2025: ~$1.340 millones (neto de notas de crédito; subtotal ~$1.329 millones).
- El documento no es una declaración jurada, pero indica que la facturación 2025
  superó el umbral de $1.300 millones, por lo que **parece corresponder actuar como
  agente de percepción desde 2026** si se completó la inscripción; además puede haber
  designación por alto interés fiscal. Hay que confirmarlo con el contador/ATM.

Conclusión para los comprobantes de esta prueba:

- Factura C a consumidor final (id 8 y 12): **no corresponde percepción** (consumidor
  final).
- Factura B a consumidor final (id 10): **no corresponde percepción** (consumidor
  final).
- Factura A a Responsable Inscripto de Oberá por neto $100 (id 11): la percepción
  sería $3,31, inferior a $10.000, así que **no corresponde practicarla**.

Estado del sistema: el contrato `ComprobanteParaAutorizar` y el portal ya aceptan
`tributos` (el portal valida que la suma coincida con `imp_trib`), pero el circuito
de Mantenimiento **no los carga en ninguna parte**: `Comprobante::crearBorrador()`
siempre fija `impTrib = 0`, no hay entrada en el formulario ni persistencia del
desglose de tributos, y la UI no muestra ni permite cargar percepciones. Implementar
percepción requiere definir: si TSA es agente designado/inscripto, agregar el tributo
en dominio/aplicación (probablemente `Tributo` en el comprobante y su desglose en la
autorización), guardar el desglose, y exponerlo en la pantalla y el PDF. Queda como
decisión pendiente con el usuario/contador.

## Factura E (exportación)

No se pudo emitir: **no está implementada**.

- Mantenimiento solo admite tipos emitibles `[1, 6, 11]` (Factura A, B o C) en
  `ComprobanteFilters`, y el formulario tampoco ofrece otro tipo.
- El Portal Vogel (`C:\Programacion\automatizaciones_arca`) implementa únicamente
  **WSFEv1** (`portal/backend/app/services/afip_wsfe.py`, `CrearFactura` / `CAESolicitar`)
  y su contrato documentado (`docs/api-facturacion-electronica.md`) no expone ningún
  endpoint de exportación. La Factura E (comprobante tipo 19) se emite por **WSFEX**,
  con campos específicos (incoterms obligatorio en bienes, país y CUIT del cliente del
  exterior, moneda extranjera y cotización, forma de pago, entre otros) y la API key
  del portal además limita por `cbte_tipos`.
- Implementarla exige cambios en los dos sistemas: en el portal, soporte WSFEX y su
  contrato HTTP; en Mantenimiento, el tipo 19, los campos de exportación en comando,
  gateway y formulario, y la adaptación del PDF/QR. No forma parte de este PR; queda
  pendiente definir alcance y prioridad.

## Pendientes

- **Percepción de Misiones:** confirmar con el contador si TSA está inscripta/designada
  como agente de percepción (y desde qué fecha). Si corresponde, implementar el tributo
  y su UI antes de emitir en producción facturas a receptores no consumidores finales
  con domicilio/destino en Misiones y neto que supere ~$302.114,80.
- **Factura E:** definir si se encara el soporte WSFEX en el Portal Vogel y la
  adaptación en Mantenimiento.
- **Deploy a producción:** el PR #694 quedó mergeado en `main` (`a2ad57ec`) y verificado
  en staging; falta llevarlo a producción (Ferozo, sin CLI) y confirmar allí que el
  listado de comprobantes carga tras la corrección del read model (pendiente de la
  tarea anterior).
- **Fixtures de staging:** el cliente 361, el tramo 20 y los comprobantes 8 a 12 quedaron
  en staging como evidencia de la prueba. El permiso `facturacion.configurar` del rol
  Administrador se dejó habilitado en staging (alineado con producción).
- **Agente:** no se agregaron capacidades al catálogo agéntico por esta tarea.
