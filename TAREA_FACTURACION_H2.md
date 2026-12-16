# TAREA: Facturación H2 — dominio y caso de uso de emisión

Bounded context: **14. Facturación electrónica**. Agente propietario: Facturación.
Fecha: 11/12/2026. Rama: `feat/facturacion-emision-dominio` (creada desde `feat/facturacion-emision`, PR #646).
Plan: `docs/PLAN_FACTURACION_TAJADA_VERTICAL.md`, hito H2.

Antes de empezar, leé `AGENTS.md` y la skill `.agents/skills/clean-ddd-hexagonal/SKILL.md`.
Respetá la dirección de dependencias: `Presentation / Infrastructure -> Application -> Domain`.

## Objetivo

Escribir el dominio de Facturación y el caso de uso de emisión, de punta a punta contra el puerto
`ArcaGateway`, **sin pantallas y sin PDF**. Al terminar, un comprobante se puede crear, autorizar,
persistir con su CAE y su historial de estados, y todo eso se prueba sin llamar a ARCA ni a la base.

## Qué leer primero

- `app/Application/Facturacion/Port/ArcaGateway.php`: el contrato real. `authorize()` no recibe
  número y lo devuelve en el resultado; `statusByReference()` consulta por la referencia externa.
  **No hay anulación.** Leé el comentario completo: define qué hacer ante timeout, `PENDIENTE` y
  `ERROR`.
- `app/Application/Facturacion/AutorizacionResult.php`: estados `AUTORIZADO`, `RECHAZADO`,
  `PENDIENTE`, `ERROR`, con `cae`, `caeVencimiento`, `numero`, `codigo`, `mensaje`,
  `referenciaExterna` y `observaciones`.
- `app/Application/Facturacion/ComprobanteParaAutorizar.php`: el DTO que hay que construir. Los
  importes viajan como **string decimal con dos decimales**, nunca como `float`. `externalReference`,
  `clienteNombre`, `condicionIvaReceptorId`, `docTipo` y `docNro` son obligatorios.
- `app/Application/Facturacion/ArcaUnavailableException.php` y `ArcaConfigurationException.php`.
- Las migraciones de H1, que ya existen y **no se tocan**:
  `2026-12-11-100000_AddDatosFiscalesReceptorToClientes`, `..._CreateFacturacionReferenciasContables`,
  `..._CreateFacturacionFormasPago`, `..._CreateComprobantesVenta`, `..._CreateComprobantesVentaDetalle`,
  `..._CreateComprobantesVentaEstados`.
- Patrones existentes a imitar: un caso de uso transaccional de CustomerAccounts (por ejemplo
  `ConfirmCustomerReceipt`) con su puerto de unidad de trabajo y su repositorio.

## Cambios pedidos

### 1. Dominio (`app/Domain/Facturacion`)

- `Comprobante` como raíz de agregado: empresa, cliente, tipo, punto de venta, número (lo asigna
  ARCA), referencia externa, fecha, concepto, moneda, cotización, importes, estado, CAE y su
  vencimiento, y la colección de renglones.
- `DetalleComprobante` como entidad hija: secuencia, descripción, cantidad, precio unitario,
  importe, alícuota de IVA y equipo opcional.
- Value objects: `Importe` (string decimal, dos decimales, nunca negativo) y los que hagan falta
  para documento y referencia externa.
- Servicio de dominio `CalculoDeNetos`: **puro**, sin base, sin framework y sin reloj global.
  Calcula neto, IVA por alícuota y total a partir de los renglones, con redondeo una sola vez al
  resultado (intermedios a cuatro decimales, resultado a dos).
- Invariantes, en la entidad y no en el caso de uso:
  - Un comprobante tiene al menos un renglón y la secuencia es única dentro del comprobante.
  - Cantidad y precio unitario no negativos; el importe del renglón es cantidad por precio.
  - La suma de los renglones más el IVA es el total.
  - El número solo existe después de autorizado y es único por empresa, tipo y punto de venta.
  - Las transiciones de estado son válidas: de `BORRADOR` a `AUTORIZADO`, `RECHAZADO`, `PENDIENTE`
    o `ERROR`; un comprobante `AUTORIZADO` no cambia de estado.

### 2. Aplicación (`app/Application/Facturacion`)

- `EmitirComprobante` (comando + caso de uso), en una sola unidad de trabajo:
  1. Resolver el cliente dentro de la empresa del actor y **validar sus datos fiscales**:
     normalizar `identificacion_fiscal` a dígitos y rechazar si no queda un documento válido para
     el tipo declarado (CUIT: 11 dígitos; DNI: 7 u 8). La condición de IVA del receptor es
     obligatoria. Un cliente sin estos datos no puede ser receptor: es el bloqueante D4.
  2. Crear el comprobante en `BORRADOR` con su `external_reference`. Si ya existe un comprobante
     con esa referencia en la empresa, **no se emite de nuevo**: se devuelve el existente con su
     estado. Es la idempotencia.
  3. Persistir el borrador.
  4. Llamar a `ArcaGateway::authorize()`.
  5. Según el resultado: `AUTORIZADO` guarda número, CAE y vencimiento; `RECHAZADO` y `ERROR` se
     guardan como resultado con su código y mensaje, **sin excepción**; `PENDIENTE` se guarda como
     pendiente. Cada transición deja una fila en `comprobantes_venta_estados`.
  6. Ante `ArcaUnavailableException` el estado es **incierto**: no se reemite con otra referencia.
     Se consulta con `statusByReference()` y se actúa según el contrato del puerto. Solo con
     `ERROR` confirmado se puede emitir de nuevo, y con una referencia nueva.
- `ConsultarEstadoComprobante`: consulta por referencia y actualiza el estado si cambió.
- Puertos nuevos: repositorio de comprobantes, unidad de trabajo, lectura de cliente fiscal
  (siempre filtrada por `empresa_id`) y reloj.

### 3. Infraestructura (`app/Infrastructure/Facturacion`)

- Repositorio y unidad de trabajo sobre CI4, usando las tablas de H1.
- Registro en el composition root (`app/Config/Services.php`) de los puertos nuevos.

## Fuera del alcance

Pantallas, PDF y QR, notas de crédito, bonificaciones, retenciones y DGR, permisos, migraciones
nuevas (si falta alguna columna, **pará y reportá**, no la agregues), informe de ingresos por
unidad, carga de catálogos.

## Reglas

- El dominio no importa CodeIgniter, HTTP, Query Builder ni filesystem.
- Los importes son string decimal; nada de `float` en el camino del cálculo.
- Todo acceso a datos filtra por `empresa_id`: un comprobante o un cliente de otra empresa nunca
  se lee ni se escribe.
- Nada de credenciales ni datos reales de clientes en código o tests.

## Pruebas requeridas

- Dominio, sin base ni framework: invariantes de `Comprobante` y `DetalleComprobante`, y
  `CalculoDeNetos` con casos de redondeo (por ejemplo tres renglones que acumulen decimales).
- Caso de uso con un `ArcaGateway` falso y repositorio en memoria: autorizado, rechazado,
  pendiente, error del portal, portal caído (`ArcaUnavailableException`), reintento por
  `statusByReference`, y **reemisión bloqueada** mientras el estado sea incierto.
- Idempotencia: dos emisiones con la misma referencia dejan un solo comprobante.
- Normalización del documento: CUIT con guiones se acepta, CUIT con 10 dígitos se rechaza, cliente
  sin condición de IVA se rechaza, cliente de otra empresa no se resuelve.
- Adaptador de repositorio con SQLite replicando el tipo real de las columnas de las migraciones
  (punto 9 de la Definition of Done de `AGENTS.md`).
- Cada transición de estado deja su fila en el historial.

## Comandos que deben pasar

```
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit --no-coverage -c phpunit.dist.xml"
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && find app tests -name '*.php' -print0 | xargs -0 -n1 php -l"
```

## Si algo no cierra

Si el brief contradice el código real o la especificación, **pará y reportá** la contradicción con
la evidencia. No inventes una salida ni amplíes el alcance.

## No hagas

Commit, push, deploy, ni cambios en `app/Database/Migrations`, `app/Database/Seeds`,
`tests/database` existentes o `docs/`.

## Qué entregás

Un resumen con: archivos creados por capa, decisiones de diseño que tomaste, resultado de los dos
comandos, y qué quedó pendiente o sin verificar.
