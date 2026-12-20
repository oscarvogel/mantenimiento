# Plan: tajada vertical de Facturación para emitir comprobantes

**Fecha:** 11/12/2026
**Bounded context:** 14. Facturación electrónica. Agente propietario: Facturación.
**Estado:** plan para ejecutar. No hay código de este plan escrito todavía.
**Base:** se apila sobre `feat/facturacion-arca-gateway` (PR #643, abierto), no sobre `main`.

---

## 1. Punto de partida verificado

| Hecho | Evidencia |
|---|---|
| En `main` solo existe el puerto `ArcaGateway` y tres DTO. Sin dominio, tablas, casos de uso, pantallas, permisos ni tests. | `app/Application/Facturacion/` (4 archivos); `docs/CONTRATOS_ENTRE_CONTEXTOS.md:54` |
| El adaptador contra la API del Portal Vogel existe pero **no está mergeado ni verificado**. | PR #643, abierto el 10/12, MERGEABLE, +2.329/−75 |
| El PR declara como no verificado: migración en MariaDB real, emisión de homologación en `fasa_189`, pantalla de conexión para producción y PDF con QR. | Cuerpo del PR #643 |
| El padrón de clientes **no tiene condición de IVA del receptor ni tipo de documento**, y el DTO del PR los exige obligatorios. | `2026-10-16-120001_CreateCustomersAndImports.php`; `ComprobanteParaAutorizar` del PR |
| No existe ningún permiso `facturacion.*`. | `app/Database/Seeds/InitialSeeder.php` |
| Ya están disponibles las librerías que hacen falta: `setasign/fpdf` y `endroid/qr-code` ^5.1. | `composer.json` |
| El patrón de módulo ya está probado: controlador + `renderApp` + página Vue + rutas con filtro de permiso + puerto de PDF. | `CustomerAccounts` / `CustomerReceipts`, `FpdfCustomerReceiptPdfGenerator` |

## 2. Qué significa "emitir" en esta tajada

Un operador de la empresa, desde el sistema, carga un comprobante, lo autoriza contra ARCA
a través del portal, obtiene el CAE y lo reimprime en PDF con QR fiscal. Nada más.

**Alcance incluido:** datos fiscales del cliente, catálogos mínimos de IVA y forma de pago,
persistencia del comprobante con su historial de estados, cálculo de netos, caso de uso de
emisión idempotente, pantallas de emisión/listado/ficha, PDF con QR y configuración de la
conexión por pantalla.

**Alcance excluido (siguientes tajadas):** notas de crédito y anulación, bonificaciones por
cliente, retenciones DGR automáticas, límite de crédito y saldo del cliente, informe de
ingresos por unidad, reimpresión de los 1.783 comprobantes históricos del legacy.

## 3. Decisiones tomadas (11/12/2026, Oscar)

**Numeración: ARCA es la fuente de verdad.** Se acepta la decisión del PR #643 y se descarta
`facturacion_numeraciones` de §5.14. El riesgo se compensa con dos garantías locales:

1. Índice único en `comprobantes_venta` por `(empresa_id, tipo_comprobante, punto_venta, numero)`.
   Como `numero` es `NULL` hasta que ARCA responde, MySQL admite varios borradores sin número.
2. Índice único por `(empresa_id, external_reference)`, que es la clave de idempotencia.

**Los datos fiscales del cliente se amplían sobre `clientes`, no en una tabla aparte.** Se descarta
`facturacion_clientes` de §5.14: el número de documento ya vive en `clientes.identificacion_fiscal`
y hoy se usa como "CUIT / ID" en Viajes, en la cuenta corriente y en el PDF de recibos. Duplicarlo
en otra tabla dejaría el mismo dato en dos lugares.

Se agregan dos columnas **nullables** a `clientes`: `identificacion_fiscal_tipo` y
`condicion_iva_receptor_id`. Al ser nullables, el importador y los lectores actuales no cambian, y
un cliente sin datos fiscales todavía no puede ser receptor (que es la realidad de D4).

Dos consecuencias:

- `identificacion_fiscal` es `VARCHAR(50)` de texto libre y puede traer guiones o prefijos: la
  emisión tiene que normalizar a dígitos y rechazar si no queda un documento válido para el tipo
  declarado. Es regla del caso de uso (H2), no de la migración.
- Es una migración sobre una tabla del padrón compartido: va en el mismo PR, documentada en
  `CONTRATOS_ENTRE_CONTEXTOS.md` como ampliación coordinada con el contexto de clientes.

**Desviaciones pendientes de documentar** en `ESPECIFICACION_SISTEMA_MANTENIMIENTO.md` §5.14 y en
`DECISIONES_PENDIENTES_FASE_0.md`: la numeración no es un recurso local (la asigna ARCA) y no
existe `facturacion_clientes` (los datos fiscales viven en el padrón compartido).

## 4. Hitos, en orden

### H0 — Prerrequisito: cerrar y verificar el PR #643

- Mergear #643 (o dejar la rama como base de la tajada).
- En `fasa_189`: correr la migración `2026-12-10-100000_CreateFacturacionConexiones` contra
  MariaDB real y hacer **una emisión de homologación real** contra el portal.
- Sin esta verificación, todo lo que sigue se prueba contra un puerto falso y no prueba nada.

**Hecho cuando:** hay un CAE de homologación obtenido desde `fasa_189` y registrado.

### H1 — Datos y esquema

- Migración aditiva sobre `clientes`, con dos columnas nullables: `identificacion_fiscal_tipo`
  (80 CUIT, 96 DNI, 99 otro) y `condicion_iva_receptor_id` (1 responsable inscripto,
  4 exento, 5 consumidor final, 6 monotributo, 7 no categorizado, 8 proveedor exterior,
  9 cliente exterior, 10 IVA liberado, 11 monotributista social, 13 monotributo independiente).
  El número de documento se sigue usando desde `identificacion_fiscal`.
- Catálogos: `facturacion_referencias_contables` (alícuotas de IVA), `facturacion_formas_pago`.
  Semilla con las alícuotas estándar de ARCA (0 %, 2,5 %, 5 %, 10,5 %, 21 %, 27 %).
- `comprobantes_venta`, `comprobantes_venta_detalle`, `comprobantes_venta_estados`.
  Importes en `DECIMAL`; índices únicos de la sección 3; `down()` seguro.
- Migración de permisos: `facturacion.ver`, `facturacion.emitir`, `facturacion.imprimir`,
  `facturacion.configurar`. Sin asignarlos a ningún rol por defecto salvo decisión explícita.
- Completar los datos fiscales de los clientes reales: sin esto no hay receptor válido (D4).

**Hecho cuando:** la migración corre desde cero y en MariaDB real, y hay al menos un cliente
con CUIT y condición de IVA cargados.

### H2 — Dominio y caso de uso

- `Comprobante` como raíz de agregado, con `DetalleComprobante` y el historial de estados.
- `CalculoDeNetos` como servicio de dominio puro: importes como string decimal, redondeo una
  sola vez al resultado. Sin base, sin framework, sin reloj global.
- `EmitirComprobante`: transacción que crea el borrador con `external_reference`, llama al
  puerto `ArcaGateway`, y persiste el resultado. Un rechazo de ARCA es un resultado guardado,
  no una excepción. Si el portal no responde, se consulta por `statusByReference` antes de
  reintentar con la misma referencia.
- Puertos: repositorio de comprobantes, unidad de trabajo, renderizador de PDF.

**Hecho cuando:** los tests de dominio y de caso de uso pasan con un `ArcaGateway` falso que
cubre aprobado, rechazado, pendiente y portal caído.

### H3 — Pantallas y PDF

- Emisión con cálculo de netos en vivo, listado con filtros por tipo/cliente/período/estado,
  ficha con CAE, estado ante ARCA y reimpresión.
- PDF con FPDF y QR fiscal con `endroid/qr-code`. El QR exige datos fiscales de la empresa
  (CUIT, domicilio fiscal, ingresos brutos): hay que confirmarlos antes de cerrar el PDF.
- Selector de cliente con búsqueda (autocomplete), no un desplegable largo.

**Hecho cuando:** un operador sin ayuda emite un comprobante en homologación y lo reimprime.

### H4 — Conexión por pantalla

- Pantalla de configuración de `facturacion_conexiones` para reemplazar el comando
  `facturacion:conexion`, porque **en Ferozo no hay CLI**. La API key se guarda cifrada y
  nunca se muestra ni se registra.

**Hecho cuando:** la conexión de producción se configura desde el navegador.

**Hecho el 20/12/2026 (código):** pantalla «Configuración de facturación»
(`mantenimiento/facturacion/configuracion`, permiso `facturacion.configurar`) con conexión al
Portal Vogel (vista enmascarada, clave cifrada y conservable vacía, auditoría sin la clave),
emisor fiscal y carga idempotente de las alícuotas estándar de ARCA; más los datos fiscales del
cliente (tipo de documento y condición de IVA) editables desde Viajes → Maestros. Detalle y
pruebas en `docs/BITACORA_2026-12-20_CONFIGURACION_FACTURACION.md`.

**Pendientes reales de H4/H5:** emisión de homologación en `fasa_189`, piloto con un
comprobante real y deploy a producción (asignar los permisos `facturacion.*`, cargar la
conexión real y el emisor, y completar los datos fiscales de los clientes reales — D4).

### H5 — Verificación y piloto

- Migraciones desde cero, suite PHPUnit completa, vitest, build de `assets/dashboard/`.
- En `fasa_189`: emisión real en homologación desde la pantalla.
- Piloto con un comprobante real en producción, con el cliente mirando.

## 5. Bloqueantes que no se resuelven con código

| # | Bloqueante | Quién lo resuelve |
|---|---|---|
| D1 | Certificado vigente cargado en el portal y punto de venta habilitado | Cliente / Oscar |
| D4 | Padrón de clientes reales con CUIT y condición de IVA | Cliente / Oscar |
| — | Datos fiscales de la empresa para el QR (CUIT, domicilio, ingresos brutos) | Cliente / Oscar |
| — | ~~Decisión de numeración~~ | **Cerrada** el 11/12 (sección 3) |

## 6. Definición de hecho

La de `AGENTS.md`: invariantes de dominio sin base, casos de uso con dobles solo en los puertos,
adaptadores contra MariaDB real, pruebas HTTP de rutas/permisos/CSRF/empresa, regresión,
lint, suite completa, migraciones desde cero, verificación HTTP real, escritorio y móvil,
documentación actualizada. Los schemas SQLite de los tests replican el tipo real de las
columnas.

## 7. Cómo se ejecuta

La implementación la hace **OpenCode CLI** (`@opencode/cli@2.5.1`, ya instalado), un hito por
corrida, sobre la rama de la tajada. Mavis supervisa: revisa el diff, corre las pruebas y
verifica los criterios de aceptación de cada hito antes de habilitar el siguiente.

```
opencode run --auto "<instrucción del hito, con archivos, criterios y comandos que deben pasar>"
```

La instrucción de cada hito tiene que incluir: bounded context, skill `clean-ddd-hexagonal`,
dirección de dependencias, qué archivos tocar, criterios de aceptación, casos límite, pruebas
requeridas, qué queda fuera de alcance y la prohibición de commitear.

## 8. Estado de ejecución

| Hito | Estado | Nota |
|---|---|---|
| H0 | **Bloqueado por acceso** | PR #643 mergeado el 11/12 (`160e15f2`, CI verde). Falta desplegar `main` en Coolify, correr la migración en MariaDB real y hacer una emisión de homologación. Todo eso exige SSH o terminal de Coolify, y desde esta máquina el puerto 22 de `fasa_189` no responde. La app de staging sí responde por HTTPS (`/login` 200). |
| H1 | **En curso** | Brief en `TAREA_FACTURACION_H1.md`, rama `feat/facturacion-emision`. |
| H4 | **Hecho (código, 20/12/2026)** | Pantalla de configuración de la conexión (más emisor y alícuotas) y datos fiscales del cliente en Maestros de Viajes, en `feat/facturacion-configuracion-pantallas`. Pendientes reales: homologación en `fasa_189`, piloto y deploy (H5). |

### Lo que falta para cerrar H0

1. Desplegar `main` en el stack `mantenimiento-staging` desde Coolify (Auto Deploy está OFF).
2. `php spark migrate` dentro del contenedor y confirmar `facturacion_conexiones`.
3. Cargar la conexión de homologación con `php spark facturacion:conexion` (URL del portal,
   ambiente y API key). **La API key no viaja por chat ni por el repositorio.**
4. Emitir un comprobante de homologación y registrar el CAE obtenido.
