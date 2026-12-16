# Costos aplicados por concepto en la ficha y la impresión de OT — 16/12/2026

**Pedido del usuario (#657).** El cierre con conceptos ya guardaba el snapshot en `orden_costos`,
pero nadie lo leía. Se pidió mostrar el desglose de solo lectura en la ficha de la OT
(`/mantenimiento/ordenes`, detalle desplegable) y en la impresión
(`/mantenimiento/ordenes/{id}/imprimir`): categoría, concepto, cantidad, importe unitario,
importe y origen del precio. Las órdenes anteriores sin snapshot no deben romper ni mostrar una
sección vacía, y todo debe respetar el scope de empresa y sucursal.

## Qué se hizo

**Infraestructura (read models)**

- `CodeIgniterWorkOrderDashboardReadModel`: nueva consulta por lote a `orden_costos` con
  `empresa_id = <empresa del actor> AND orden_id IN (...)` ordenada por `id ASC`, adjuntada a cada
  ítem como `cost_lines` (lista vacía si no hay snapshot). Si la tabla no existe, devuelve listas
  vacías sin fallar.
- `CodeIgniterWorkOrderPrintReadModel::findScoped`: después de resolver la orden con su scope de
  empresa/sucursal, lee `orden_costos` con el mismo filtro y orden, y agrega `costLines` en formato
  camelCase con valores numéricos float. Orden sin snapshot → `[]`; fuera de alcance → `null`.

**Presentación**

- `WorkOrdersPayload`: expone `costLines` por orden con
  `{ category, name, quantity, unitPrice, amount, priceOrigin }`, siempre como array.
- `app/Views/maintenance/work_order_print.php`: subsección «Costos aplicados» debajo de «Costos
  del servicio» solo si `costLines` tiene filas. Tabla A4 con `table-layout: fixed`, sin desborde,
  helpers `$fmtMoney`/`$fmtNumber` y etiquetas humanas (`MANO_OBRA` → Mano de obra, `REPUESTO` →
  Repuesto, `OTRO` → Otro; `LISTA` → Lista, `AJUSTADO` → Ajustado, `INFORMADO` → Informado). Un
  valor desconocido se muestra tal cual.
- `WorkOrdersIndexPage.vue`: dentro de «Tareas, repuestos y costos», debajo de los totales (en los
  bloques histórico y normal), se muestra «Costos aplicados» solo con `order.costLines?.length`.
  Misma traducción de etiquetas (incluido AJUSTADO) y helpers de formato existentes. Tabla con
  contenedor desplazable horizontal para móvil.

**Tests**

- `CodeIgniterWorkOrderDashboardReadModelTest`: esquema SQLite con `orden_costos` y columnas
  DECIMAL declaradas `TEXT` para replicar MySQL; cubre orden estable por `id`, lista vacía sin
  snapshot y fila sucia de otra empresa con el mismo `orden_id`.
- `CodeIgniterWorkOrderPrintReadModelTest` (nuevo): líneas de la orden scoped, lista vacía sin
  snapshot, `null` fuera de empresa/sucursal/inexistente y aislamiento de fila ajena con el mismo
  `orden_id`.
- `WorkOrderCostLinesHttpTest` (nuevo): `GET mantenimiento/ordenes` capturando el payload real del
  controlador (scope por empresa y sucursal, `costLines` completos y `[]` sin snapshot) y
  `GET mantenimiento/ordenes/{id}/imprimir` (200 con «Costos aplicados», concepto, origen legible e
  importe; 200 sin la sección para OT sin snapshot; 404 para otra sucursal/empresa).
- `WorkOrdersIndexPage.test.js`: dos casos nuevos en Vitest (desglose con LISTA/AJUSTADO/INFORMADO
  y OT sin `costLines` sin sección ni rotura del detalle).
- `assets/dashboard/` regenerado con `npm run build`.

## Decisiones

- Los valores numéricos del contrato se exponen como `float` en ambos caminos (ficha e impresión),
  igual que `parts`, aunque MySQL devuelva DECIMAL como cadena y SQLite como número.
- La lectura de la ficha usa `tableExists('orden_costos')` como guarda defensiva, coherente con
  `partsByOrder`, para no romper esquemas parciales; la impresión consulta directo porque ya está
  dentro del flujo de una orden existente con la migración aplicada. No se agregaron migraciones.
- La sección de Vue se muestra debajo de los totales tanto en el bloque histórico como en el
  normal: el snapshot es independiente de la moneda original mostrada.
- No se agregó filtro de ruta a la impresión: el permiso lo sigue validando `GetPrintableWorkOrder`
  como hoy.

## Bugs y hallazgos

- No hubo bugs funcionales durante la implementación. Se detectó una expectativa inicial errónea
  en el test HTTP sobre el orden de las OT (el listado ordena por apertura ascendente, no
  descendente) que se corrigió antes de la validación.
- `php` no está en el PATH de Windows; la validación con `php -l` y PHPUnit se ejecutó desde WSL,
  como indica `AGENTS.md`.

## Validación

- `php -l` sobre los 7 archivos PHP modificados/creados: sin errores.
- PHPUnit (`phpunit.dist.xml`, suite completa): **3366 pruebas, 13123 aserciones, 0 fallos,
  52 skipped**.
- Vitest: **140 archivos, 962 pruebas, 0 fallos**.
- `npm run build`: OK; `assets/dashboard/` actualizado.

## Pendientes

- Verificación visual con sesión real (escritorio y móvil) de la ficha y la impresión con una OT
  cerrada con conceptos: no se hizo en esta tarea.
- Sigue faltando el reporte agregado de gasto por camión que consuma `orden_costos` (indicador o
  pantalla gerencial); esta tarea solo muestra el desglose de la orden.
- Las migraciones de conceptos siguen sin aplicarse en staging/producción hasta el deploy.
