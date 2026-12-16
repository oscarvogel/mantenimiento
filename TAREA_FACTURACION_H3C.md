# TAREA — Facturación H3c: facturar tramos de viajes y marcarlos como facturados

## Objetivo

Permitir que un operador emita una factura **desde un viaje operativo**, vinculando la
factura a uno o más tramos cerrados del mismo cliente, y que el viaje muestre si sus
tramos fueron facturados. La factura sigue siendo un comprobante del contexto
Facturación; el vínculo es una relación explícita con el viaje operativo.

## Decisiones confirmadas (11-12/12/2026, Oscar)

1. **Por tramo y cliente.** Se factura por tramo. Si dos o más tramos del **mismo
   cliente** están cerrados y sin facturar, se pueden seleccionar juntos en una sola
   factura (un renglón por tramo).
2. **Importe neto.** `flete_facturacion_ars` es el importe **neto** del flete. El
   operador elige la alícuota de IVA; el total del comprobante es neto + IVA.
3. **Solo tramos cerrados.** El tramo debe tener `fecha_fin` y no estar anulado; el
   viaje no debe estar cancelado.
4. **Total por ahora.** No hay facturación parcial: el tramo se factura completo y
   queda vinculado. Una factura por tramo; no se puede volver a facturar el mismo
   tramo.
5. **Formulario prellenado y editable.** La acción abre el formulario de emisión de
   H3a con el cliente, los renglones y los importes del viaje; el operador puede
   modificar todo antes de emitir.
6. **Todo en pesos.** Los importes de los tramos se toman en ARS
   (`flete_facturacion_ars`), moneda `PES`, cotización `1`. No se factura en la moneda
   original del tramo.
7. **Sin datos fiscales, bloqueado.** Si el cliente del tramo no tiene tipo/número de
   documento o condición de IVA, no se puede abrir la emisión; se muestra el motivo y
   el acceso a completar el cliente.

## Modelo de datos

Nueva tabla **`comprobantes_venta_viajes`** (Facturación):

- `id`, `empresa_id`, `comprobante_id`, `viaje_id`, `tramo_id`, `cliente_id`,
  `importe_facturado` (DECIMAL(18,2), neto ARS al emitir), `created_at`.
- Único `(empresa_id, tramo_id)` para impedir dos facturas del mismo tramo.
- Índices por `(empresa_id, viaje_id)` y por `comprobante_id`.
- FKs: `comprobante_id` → `comprobantes_venta` (CASCADE), `viaje_id` →
  `viajes_operativos` (RESTRICT), `tramo_id` → `viaje_operativo_tramos` (RESTRICT),
  `cliente_id` → `clientes` (RESTRICT), `empresa_id` → `empresas` (RESTRICT).
- No se reutilizan `viajes_facturas` ni `viaje_factura_viaje`: son el historial legacy
  importado, de solo lectura.
- `down()` seguro: no revierte si ya hay vínculos.

## Contratos entre contextos

- **Viajes → Facturación:** un puerto de lectura `TramoFacturable` con viaje (id,
  número, estado), tramo (id, orden, origen, destino, fecha_fin, anulado), cliente
  (id, nombre, documento, tipo, condición IVA, `puede_facturar`), `flete_facturacion_ars`
  y si ya está facturado.
- **Facturación → Viajes:** un puerto de lectura `EstadoFacturacionDeViaje` que
  devuelve, por `tramo_id`, el comprobante vinculado (id, número, CAE, estado) y el
  estado agregado del viaje (`sin_facturar`, `parcial`, `facturado`, `en_proceso`,
  `no_facturable`).
- Los adaptadores viven en Infraestructura y filtran siempre por `empresa_id`. La
  Presentación no consulta tablas del otro contexto.

## Aplicación

- `ListarTramosFacturables(viajeId)`: tramos cerrados, no anulados, viaje no cancelado,
  sin vínculo vigente, con flete ARS > 0 y datos fiscales del cliente.
- `PrepararFacturaDeViaje(viajeId, tramoIds[], clienteId, ...)`: valida que todos los
  tramos sean de la empresa y del viaje, estén cerrados, no estén vinculados, tengan
  flete ARS y compartan el mismo cliente. Arma un `EmitirComprobanteCommand` con un
  renglón por tramo:
  - descripción: `Flete viaje #<numero> tramo <orden>: <origen> → <destino>`;
  - cantidad `1`;
  - precio unitario: `flete_facturacion_ars`;
  - alícuota: la que elija el operador (por defecto 0 % para Factura C y 21 % para A/B);
  - moneda `PES`, cotización `1`.
- `EmitirFacturaDeViaje`: ejecuta el caso de uso de emisión y, si el resultado es
  `AUTORIZADO` o `PENDIENTE`, inserta los vínculos de los tramos. Si es `RECHAZADO` o
  `ERROR`, no vincula: el tramo queda disponible para reintentar. Un `PENDIENTE`
  vincula como “en proceso” y no permite reemitir hasta consultar el estado.
- `ConsultarEstadoComprobante` libera automáticamente los vínculos de los tramos
  cuando la consulta deja el comprobante en `RECHAZADO` o `ERROR` definitivo. Así un
  pendiente que ARCA rechaza después vuelve a quedar facturable. Si la consulta sigue
  `PENDIENTE`, el vínculo se conserva.

## Presentación

### Ficha del viaje

- Por cada tramo: estado de facturación, número/CAE del comprobante si existe, y
  acciones.
- Checkboxes para seleccionar tramos cerrados sin facturar del **mismo cliente**.
- Botón “Facturar seleccionados” (visible solo con `facturacion.emitir`).
- Si el cliente no tiene datos fiscales o el tramo no está cerrado, el tramo se
  muestra bloqueado con el motivo.
- Si el viaje está cancelado, no se ofrece facturar.
- Al volver de la emisión, el tramo muestra “Facturado” y el enlace a la factura.

### Formulario de emisión

- Ruta `GET /mantenimiento/facturacion/emitir?viaje=<id>&tramos[]=<id>...`, con
  `facturacion.emitir` y `viajes.ver`.
- Prellena cliente, renglones, descripciones, precios netos ARS, moneda PES y
  cotización 1; el operador puede modificar cliente, tipo, punto de venta, fecha,
  concepto, renglones, cantidades, precios, alícuota y total.
- Los IDs de viaje/tramos viajan como campos ocultos y se revalidan en el servidor:
  siguen cerrados, sin vínculo, de la empresa, del viaje y con el mismo cliente entre
  sí. Si algo cambió, se rechaza con un mensaje humano y no se emite.
- La referencia externa de idempotencia se genera al abrir el formulario y se
  conserva en el reintento.

### Ficha de la factura

- Muestra el viaje y los tramos vinculados, con enlace al viaje.
- El renglón del PDF ya incluye el viaje/tramo en la descripción.

### Listado de viajes

- Columna/indicador de facturación por viaje (`sin facturar`, `parcial`, `facturado`,
  `en proceso`, `no facturable`).
- Filtro por estado de facturación (si el costo de la consulta lo permite; primera
  iteración puede ser solo indicador).

## Reglas y casos límite

- Tramo no cerrado, anulado o viaje cancelado: bloqueado.
- Tramo ya vinculado (autorizado o pendiente): bloqueado con el comprobante que lo
  facturó.
- Varios tramos con clientes distintos: rechazado; se factura uno por cliente.
- Cliente sin CUIT/DNI o condición IVA: bloqueado antes de abrir el formulario.
- Flete ARS nulo o cero: bloqueado (“El tramo no tiene flete de facturación en pesos”).
- El operador modifica el cliente o los importes: se permite; el vínculo conserva los
  tramos elegidos y el importe de flete acordado al emitir.
- Emisión rechazada: no deja vínculo; el tramo sigue disponible.
- Emisión pendiente: vincula como en proceso; no reemitir.
- Consulta posterior que rechaza o da error: libera el vínculo del tramo.
- Empresa/sucursal: todo filtrado por `empresa_id`; el viaje y la factura deben ser de
  la misma empresa.
- CSRF, permisos y aislamiento se validan en servidor.

## Pruebas

- Migración: tabla, únicos, FKs, `down()` seguro.
- Reader de tramos facturables: cerrados, anulados, cancelados, ya vinculados, otra
  empresa, cliente sin datos, flete cero.
- `EmitirFacturaDeViaje`: un tramo; dos tramos mismo cliente; dos clientes rechazado;
  no cerrado rechazado; ya vinculado rechazado; sin datos fiscales; flete cero;
  autorizado vincula; pendiente vincula; rechazado no vincula.
- Repositorio de vínculos: único por tramo y aislamiento por empresa.
- HTTP: ficha del viaje con estados/acciones; ruta de prellenado; POST con vínculo;
  permiso `facturacion.emitir`; CSRF; cross-tenant; reintento.
- Ficha de factura con viaje/tramos; PDF con la descripción del viaje.
- Vitest/build de la selección de tramos y el formulario prellenado.
- Suite completa, lint, migraciones desde cero.

## Fuera de alcance

- Facturación parcial o saldos por tramo.
- Selección de tramos de viajes distintos en una misma factura.
- Vinculación automática con el historial legacy.
- Notas de crédito, retenciones, DGR, reportes de facturación por viaje más allá del
  indicador.
- Deploy y carga de datos.

## Comandos

```bash
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage"
cd frontend && npm test && npm run build
```
