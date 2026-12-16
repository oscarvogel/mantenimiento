# TAREA: Facturación H1 — esquema, catálogos y permisos

Bounded context: **14. Facturación electrónica**. Agente propietario: Facturación.
Fecha: 11/12/2026. Rama: `feat/facturacion-emision` (creada desde `main`, que ya incluye el PR #643).
Plan: `docs/PLAN_FACTURACION_TAJADA_VERTICAL.md`.

Antes de empezar, leé `AGENTS.md` y la skill `.agents/skills/clean-ddd-hexagonal/SKILL.md`.
Respetá la dirección de dependencias: `Presentation / Infrastructure -> Application -> Domain`.

## Objetivo

Dejar el esquema y los catálogos que necesita la emisión de comprobantes, más los permisos del
contexto. **Solo eso.** No hay casos de uso, ni pantallas, ni PDF en este hito.

## Qué leer primero

- `docs/ESPECIFICACION_SISTEMA_MANTENIMIENTO.md` §5.14 y §6.13.
- `docs/PLAN_FACTURACION_TAJADA_VERTICAL.md` (decisiones de la sección 3).
- `docs/CONTRATOS_ENTRE_CONTEXTOS.md` §4.7 (`ArcaGateway`).
- Patrones existentes a imitar:
  - `app/Database/Migrations/2026-10-16-120001_CreateCustomersAndImports.php` (clientes).
  - `app/Database/Migrations/2026-12-02-190000_CreateCustomerReceipts.php` (transacciones y numeración).
  - `app/Database/Migrations/2026-12-10-100000_CreateFacturacionConexiones.php` (FK con nombre en MySQL, sin nombre en SQLite).
  - `app/Database/Migrations/2026-10-18-120000_AddTripDashboardPermission.php` (permisos).
  - Los tests de `tests/database/` para el estilo de prueba de migración.

## Cambios pedidos

### 1. Datos fiscales del receptor, en `clientes`

**Decisión (11/12, Oscar):** los datos fiscales del cliente se amplían sobre la tabla `clientes`,
que es el padrón compartido. **No se crea `facturacion_clientes`.**

Motivo: el número de documento ya vive ahí (`identificacion_fiscal`) y hoy se usa como
"CUIT / ID" en Viajes, en la cuenta corriente y en el PDF de recibos. Duplicarlo en otra tabla
dejaría el mismo dato en dos lugares.

Migración aditiva sobre `clientes`, con columnas **nullables** para no romper el importador ni
los lectores actuales:

- `identificacion_fiscal_tipo` (INT, NULL): tipo de documento de ARCA (80 = CUIT, 96 = DNI,
  99 = otro).
- `condicion_iva_receptor_id` (INT, NULL): condición de IVA del receptor (1 = responsable
  inscripto, 4 = exento, 5 = consumidor final, 6 = monotributo, 7 = no categorizado,
  8 = proveedor exterior, 9 = cliente exterior, 10 = IVA liberado, 11 = monotributista social,
  13 = monotributo independiente).

El número de documento **no se duplica**: se sigue usando `identificacion_fiscal`. Tené en cuenta
que es `VARCHAR(50)` de texto libre y puede traer guiones o prefijos; la normalización a dígitos
es del caso de uso de emisión (hito H2), no de esta migración.

Esta migración toca una tabla del padrón compartido: dejá el cambio documentado en
`docs/CONTRATOS_ENTRE_CONTEXTOS.md` como ampliación coordinada con el contexto de clientes, y
aclaralo en el comentario de la migración.

### 2. `facturacion_referencias_contables`

Alícuotas de IVA por empresa.

- `id`, `empresa_id`, `codigo_arca` (INT), `nombre`, `porcentaje` (`DECIMAL(6,3)`), `activo`, timestamps.
- Único por `(empresa_id, codigo_arca)`.
- Seeder con las alícuotas estándar de ARCA: código 3 = 0 %, 4 = 10,5 %, 5 = 21 %, 6 = 27 %,
  8 = 5 %, 9 = 2,5 %. Idempotente: no duplica si ya existe.

### 3. `facturacion_formas_pago`

- `id`, `empresa_id`, `descripcion`, `activo`, timestamps. Único por `(empresa_id, descripcion)`.

### 4. `comprobantes_venta`

Encabezado del comprobante y su estado.

- `id`, `empresa_id`, `cliente_id` (FK a `clientes.id`), `tipo_comprobante` (INT), `punto_venta` (INT),
  `numero` (INT, **NULL** hasta que ARCA responda),
  `external_reference` (VARCHAR 64, obligatorio), `fecha` (DATE), `concepto` (INT),
  `moneda` (VARCHAR 3, default `'PES'`), `cotizacion` (`DECIMAL(18,4)`, default 1),
  `imp_total`, `imp_neto`, `imp_iva`, `imp_trib`, `imp_tot_conc`, `imp_op_ex` (`DECIMAL(18,2)`),
  `estado` (VARCHAR 20: `BORRADOR`, `AUTORIZADO`, `RECHAZADO`, `PENDIENTE`, `ERROR`),
  `cae` (VARCHAR 20, NULL), `cae_vencimiento` (DATE, NULL), `observaciones` (TEXT, NULL),
  `anulado` (TINYINT, default 0), `anulacion_motivo` (VARCHAR 255, NULL), timestamps.
- Único por `(empresa_id, tipo_comprobante, punto_venta, numero)`. Como `numero` es NULL en los
  borradores, MySQL admite varios sin número: documentalo en el comentario de la migración.
- Único por `(empresa_id, external_reference)`: es la clave de idempotencia de la emisión.

### 5. `comprobantes_venta_detalle`

- `id`, `comprobante_id` (FK a `comprobantes_venta.id`, cascade), `secuencia` (INT),
  `descripcion` (VARCHAR 255), `cantidad` (`DECIMAL(18,4)`), `precio_unitario` (`DECIMAL(18,4)`),
  `importe` (`DECIMAL(18,2)`), `alicuota_iva_id` (FK a `facturacion_referencias_contables.id`, NULL),
  `equipo_id` (FK a `equipos.id`, NULL).
- Único por `(comprobante_id, secuencia)`.

### 6. `comprobantes_venta_estados`

Historial append-only de estados y de respuestas de ARCA.

- `id`, `comprobante_id` (FK), `estado` (VARCHAR 20), `fecha` (DATETIME),
  `codigo` (VARCHAR 20, NULL), `detalle` (TEXT, NULL).
- Sin `updated_at` y sin borrado: es traza.

### 7. Permisos

Migración que crea `facturacion.ver`, `facturacion.emitir`, `facturacion.imprimir` y
`facturacion.configurar`. **No las asignes a ningún rol por defecto**: la funcionalidad queda
apagada hasta que el administrador las habilite a propósito.

## Fuera del alcance de este hito

Casos de uso, dominio, pantallas, PDF, notas de crédito, bonificaciones, retenciones y DGR,
`facturacion_numeraciones` (decidido: la numeración la asigna ARCA), límite de crédito y saldo,
informe de ingresos por unidad, datos de clientes reales.

## Reglas

- Importes en `DECIMAL`, nunca `FLOAT` ni `DOUBLE`.
- Toda migración nueva con `down()` seguro. **No edites ninguna migración ya aplicada.**
- Foreign keys con nombre en MySQL y sin nombre en SQLite, como en `CreateFacturacionConexiones`.
- Índices que expresen los accesos reales, no decorativos.
- Nada de credenciales, URLs reales ni datos de clientes reales en el código o en los tests.

## Pruebas requeridas

Un test en `tests/database/` por migración: subir, verificar estructura e índices, bajar y volver
a subir. El schema SQLite de los tests **replica el tipo real de las columnas** de la migración
(punto 9 de la Definition of Done de `AGENTS.md`). Cubrí explícitamente:

- Que la unicidad de `external_reference` y la de `(tipo, punto de venta, numero)` se sostienen.
- Que las dos columnas nuevas de `clientes` son nullables y que el importador de clientes y los
  lectores actuales siguen funcionando sin cambios.
- Que el seeder de alícuotas es idempotente.
- Que los permisos se crean y que no quedan asignados a ningún rol.

## Comandos que deben pasar

```
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit --no-coverage -c phpunit.dist.xml"
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && find app tests -name '*.php' -print0 | xargs -0 -n1 php -l"
```

## Si algo no cierra

Si el brief contradice el código real o la especificación, **pará y reportá** la contradicción con
la evidencia. No inventes una salida ni amplíes el alcance.

## No hagas

Commit, push, deploy, ni cambios fuera de `app/Database/Migrations`, `app/Database/Seeds`,
`tests/database` y la nota en `docs/CONTRATOS_ENTRE_CONTEXTOS.md`.

## Qué entregás

Un resumen con: migraciones y seeder creados, decisiones de esquema que tomaste, resultado de los
dos comandos, y qué quedó pendiente o sin verificar.
