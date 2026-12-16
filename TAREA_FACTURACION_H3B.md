# TAREA — Facturación H3b: PDF con QR fiscal y snapshot del emisor

## Objetivo

Cerrar H3b: reimprimir un comprobante autorizado como PDF con el QR fiscal de
ARCA y los datos del emisor congelados al momento de emitir. Se apoya en H3a ya
mergeado (`85a4d2c6`). No incluye la pantalla de conexión de producción (H4).

## Contexto verificado (no inventar)

- El portal de homologación emitió la Factura C de TSA: comprobante 2, número
  104, CAE 86501158195563, vencimiento 2026-12-21. El CUIT del **certificado**
  usado por el portal es 20233472035; el CUIT legal del emisor es 23280597864.
  El QR debe usar el CUIT del certificado; el encabezado, el CUIT legal.
- Datos fiscales confirmados de TSA (persona física, Oberá):
  - Razón social: `PAWLUK DUBLIN, MARIELA ELISA`
  - Nombre comercial: `TSA`
  - CUIT: `23280597864`
  - Domicilio: `Concepción del Uruguay 2064`, Oberá, Misiones, CP `3360`
  - IIBB Misiones: `9146718849`
  - Inicio de actividades: `2009-07-01`
  - Condición IVA: Responsable Inscripto (id 1)
- `empresas` solo tiene `razon_social`, `nombre_fantasia` y `cuit`; no tiene
  domicilio fiscal, IIBB, inicio ni condición IVA. No los agregues ahí: van a
  una tabla propia de Facturación.
- `facturacion_conexiones` no tiene CUIT emisor; `comprobantes_venta_detalle`
  no guarda el porcentaje de alícuota; `comprobantes_venta` no guarda datos del
  emisor.
- Dependencias ya instaladas: `setasign/fpdf` y `endroid/qr-code` ^5.1.

## Migración

Crear `app/Database/Migrations/2026-12-11-100700_AddEmisorFiscalToFacturacion.php`
con `up()` y `down()` seguro (si ya hay comprobantes, `down()` lanza
`RuntimeException` en vez de perder el snapshot):

1. `facturacion_emisores`:
   - `empresa_id` (único, FK a `empresas`), `cuit VARCHAR(11)`,
     `razon_social VARCHAR(180)`, `nombre_fantasia VARCHAR(180) NULL`,
     `domicilio VARCHAR(240)`, `localidad VARCHAR(120)`, `provincia VARCHAR(120)`,
     `codigo_postal VARCHAR(20)`, `condicion_iva_id INT`,
     `ingresos_brutos VARCHAR(40) NULL`, `inicio_actividades DATE NULL`,
     `activo TINYINT DEFAULT 1`, timestamps.
2. `facturacion_conexiones.cuit_emisor VARCHAR(11) NULL` (CUIT del certificado
   del portal, el que usa el QR).
3. `comprobantes_venta`: columnas nullable `emisor_cuit`,
   `emisor_razon_social`, `emisor_domicilio`, `emisor_condicion_iva_id`,
   `emisor_ingresos_brutos`, `emisor_inicio_actividades`,
   `emisor_cuit_certificado`.
4. `comprobantes_venta_detalle.alicuota_porcentaje DECIMAL(6,3) NULL`.

Tipos compatibles con SQLite en tests; los schemas de SQLite replican el tipo
real de las migraciones (el de `empresas` no debe inventar `nombre`).

## Dominio / aplicación

- `EmisorFiscal` (readonly): CUIT, razón social, nombre de fantasía, domicilio,
  localidad, provincia, CP, condición IVA, IIBB, inicio de actividades. Método
  `snapshot(?string $cuitCertificado): array` con las claves de las columnas.
- Puerto `Port/EmisorFiscalReader` + adaptador
  `CodeIgniterEmisorFiscalReader` (filtra `empresa_id`, `activo = 1`). CUIT de
  11 dígitos; si no es válido, se comporta como inexistente.
- `FacturacionConnection` suma `?string $cuitEmisor = null` (validar 11 dígitos
  si viene). `CodeIgniterFacturacionConnectionStore` lee `cuit_emisor`.
- `ComprobanteRepository::createDraft(Comprobante $comprobante, array $emisorSnapshot = [])`.
  Persistir el snapshot y `alicuota_porcentaje` del renglón. Actualizar el
  repositorio in-memory de tests sin romper sus usos.
- `EmitirComprobante` recibe **opcionales** `?EmisorFiscalReader` y
  `?FacturacionConnectionStore` (al final del constructor). Si están, arma el
  snapshot antes de `createDraft`; si faltan datos, no bloquea la emisión:
  guarda lo que haya y el PDF explica qué falta. No romper los tests de H2 que
  construyen el caso de uso sin esos puertos.
- `Services.php`: registrar `emisorFiscalReader`, `comprobantePdfRenderer` y
  `generateComprobantePdf`; pasar los puertos a `emitirComprobante`.
- `facturacion:conexion`: opción `--cuit-emisor` (11 dígitos) y guardarla.

## PDF y QR

- `Port/ComprobantePdfRenderer` + `FpdfComprobantePdfGenerator`.
- `QrFiscal::url(array $ficha): string` genera el payload oficial:
  `{"ver":1,"fecha":"YYYY-MM-DD","cuit":<CUIT certificado>,"ptoVta":...,
  "tipoCmp":...,"nroCmp":...,"importe":...,"moneda":"PES","ctz":...,
  "tipoDocRec":...,"nroDocRec":...,"tipoCodAut":"E","codAut":<CAE>}`
  en base64 dentro de `https://www.afip.gob.ar/fe/qr/?p=...`.
- `GenerateComprobantePdf`: exige `facturacion.imprimir`, comprobante de la
  empresa, estado `AUTORIZADO` con número y CAE. Usa el snapshot; si el
  comprobante viejo no lo tiene, cae a `facturacion_emisores` +
  `facturacion_conexiones.cuit_emisor` actuales. Si falta el CUIT del
  certificado, error humano que indique configurar la conexión (H4).
- FPDF: encabezado con razón social, nombre comercial, domicilio, CUIT, IIBB,
  inicio, condición IVA; datos del comprobante (tipo, PV, número, fecha, CAE y
  vencimiento); cliente y documento; renglones; totales; QR de 30 mm; aviso
  “HOMOLOGACIÓN” cuando el CUIT del certificado difiere del CUIT legal.
  Codificar UTF-8 a windows-1252 como el PDF de recibos. El PNG del QR se
  obtiene con `Endroid\QrCode\Writer\PngWriter` y se embebe con un archivo
  temporal que se borra siempre.
- Ruta `GET mantenimiento/facturacion/(:num)/imprimir` con
  `permission:facturacion.imprimir`, antes de `(:num)`. Respuesta
  `application/pdf`, `inline`, nombre de archivo seguro.
- `GetComprobanteFicha`: `reimpresionDisponible` solo para autorizados con CAE;
  `avisoReimpresion` para el resto. La ficha muestra el enlace “Reimprimir”
  cuando corresponde y deja de decir “PDF disponible en H3b”.

## Datos a cargar (staging, después del deploy; no en el repo)

- Insertar en `facturacion_emisores` la fila de la empresa 4 con los datos de
  TSA de arriba.
- Actualizar `facturacion_conexiones.cuit_emisor` de la empresa 4 a
  `20233472035` (certificado de homologación). En producción, H4 lo setea con
  el certificado de TSA.
- No versionar claves ni credenciales.

## Pruebas obligatorias

- Migración: tablas/columnas, único por empresa, `down()` seguro.
- Reader del emisor: aislamiento por empresa, inactivo y CUIT inválido.
- Snapshot: el borrador lo persiste y el read model lo devuelve; la alícuota
  del renglón queda congelada.
- `QrFiscalTest`: JSON/base64 exacto, CUIT del certificado, CAE, importe.
- `GenerateComprobantePdfTest`: autorizado imprime; pendiente/rechazado/otra
  empresa no; snapshot ausente usa el fallback; sin `cuit_emisor` error humano.
- `FpdfComprobantePdfGeneratorTest`: `%PDF`, razón social y CAE presentes.
- HTTP: `GET .../imprimir` 200 + `application/pdf` con permiso; 403 sin
  `facturacion.imprimir`; no imprime otro tenant; ficha con enlace solo si
  autorizado.
- Suite PHPUnit completa, Vitest y `npm run build` si se toca frontend.

## Fuera de alcance

Pantalla de conexión (H4), notas de crédito/débito, retenciones, DGR,
asignación de permisos a roles, deploy.

## Comandos

```bash
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php -l <archivos>"
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage"
cd frontend && npm test && npm run build
```
