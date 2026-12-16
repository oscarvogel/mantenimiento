# Conceptos de costo y valorización del preventivo — 07/12/2026

**Pedido del usuario.** En el mantenimiento preventivo hoy no se pide el precio: la orden se
cierra con los tres importes vacíos y queda en `0.00`. Gerencia lo lee como `SIN_MONTO` y no se
puede establecer el gasto por camión. La idea es tener un concepto con su valor, que se guarde y
que permita valorizar.

## Decisión

Entre tres alternativas —precio único por tipo de servicio, solo exigir el costo con motivo, y
**catálogo de conceptos + snapshot**— el usuario eligió la tercera.

- **Catálogo por empresa** (`costos_conceptos`): nombre, categoría, unidad, importe unitario y si
  admite que el operador le cambie el importe. Se inactiva, no se borra.
- **Plantilla por tipo de servicio** (`tipo_servicio_costos_conceptos`): los conceptos que llegan
  precargados al cierre, con su cantidad y su orden.
- **Snapshot en la orden** (`orden_costos`): al cerrar se congela concepto, nombre, categoría,
  cantidad, importe unitario, importe y `origen_precio`. Cambiar el catálogo después no reescribe
  la historia.
- **Cierre sin costo con motivo** (`ordenes_trabajo.costo_sin_monto_motivo`): con el catálogo
  habilitado, cerrar sin conceptos, sin importes y sin motivo se rechaza. Se elimina el cero
  ambiguo: o hay costo, o está escrito por qué no lo hay.
- **Moneda ARS** en v1, sin conversión (§16.9 de la especificación).
- **Feature apagada por defecto**: los permisos `costos_conceptos.ver` y `costos_conceptos.editar`
  se crean sin asignar a ningún rol. Sin `costos_conceptos.ver`, el cierre se comporta exactamente
  como hoy.

## Cambios

**Migraciones** (`app/Database/Migrations/`)

- `2026-12-07-100000_CreateCostosConceptos.php` — catálogo con `importe_unitario DECIMAL(18,4)`,
  unique por empresa + nombre y clave `(empresa_id, id)` para que el snapshot pueda referenciarlo
  con foreign key compuesta.
- `2026-12-07-100100_CreateTipoServicioCostosConceptos.php` — plantilla, `cantidad DECIMAL(10,3)`.
- `2026-12-07-100200_CreateOrdenCostos.php` — snapshot + columna `costo_sin_monto_motivo`.
- `2026-12-07-100300_AddCostosConceptosPermissions.php` — crea los dos permisos, sin asignarlos.

**Dominio** (`app/Domain/WorkOrders/`)

- `OrderCostLine.php` — línea de costo. Aritmética entera: cantidad con 3 decimales e importe
  unitario con 4 se llevan a enteros y se redondea una sola vez, al centavo. El importe se calcula
  acá; no se acepta del exterior. `origen_precio` distingue `LISTA` / `AJUSTADO` / `INFORMADO`.
- `OrderCostBreakdown.php` — totales por categoría y total de la orden.
- `OrderCostClosureInput.php` — la regla del cierre sin costo vive acá y en ningún otro lado: la
  usan tanto el preventivo como el correctivo.

**Aplicación**

- `Port/CostConceptCatalog.php` — puerto del catálogo y de las plantillas, scopeado por empresa.
- `OrderCostLinesResolver.php` — traduce las filas del cierre en líneas de dominio. Nombre,
  categoría e importe de lista salen siempre del catálogo; un concepto inexistente, inactivo o que
  no admite cambio de importe se rechaza acá.
- `CostConcepts/` — `CostConceptScope`, `ListCostConcepts`, `SaveCostConcept`,
  `SetCostConceptActive`, `SaveServiceTypeCostTemplate`.

**Infraestructura**

- `CodeIgniterCostConceptCatalog.php` — adaptador del puerto.
- `CodeIgniterPreventiveOrderClosure.php` — resuelve las líneas, calcula los totales y persiste
  `orden_costos` y el motivo dentro de la transacción del cierre.

**Presentación**

- `Controllers/CostConcepts.php` — alta, edición, estado y plantilla.
- `Controllers/CorrectiveWorkOrders.php` — el correctivo usa la misma resolución y persistencia.
- `Controllers/MaintenanceCircuit.php` y `Controllers/WorkOrders.php` — pasan el contexto de costos.
- `Presentation/OrderCostContext.php` — sin el permiso devuelve el contexto apagado.
- Rutas `mantenimiento/conceptos-costo` con filtro `permission:costos_conceptos.ver` /
  `.editar`; ítem `cost-concepts` en la navegación.

**Frontend**

- `ConceptPicker.vue` — combo de búsqueda: se escribe, se filtra y se guarda lo elegido; si el texto
  no coincide con una opción, no se guarda.
- `CostConceptsPage.vue` — catálogo y plantillas por tipo de servicio.
- `WorkOrderClosureModal.vue` — dos variantes: conceptos cuando `useCostConcepts`, los tres importes
  de siempre cuando no. Con el catálogo habilitado, el motivo es obligatorio si no hay costo.
- Bundle de `assets/dashboard` regenerado.

## Pruebas

- `OrderCostLineTest`, `OrderCostBreakdownTest`, `OrderCostClosureInputTest` (dominio puro).
- `OrderCostLinesResolverTest` (caso de uso con puerto falso).
- `CodeIgniterCostConceptCatalogTest` (adaptador con base).
- 6 casos nuevos en `ClosePreventiveOrderTest` y 4 en `WorkOrderClosureModal.test.js`.
- **PHPUnit completo: 2870 pruebas, 0 fallos (52 skipped). Vitest: 902 pruebas en 133 archivos,
  0 fallos. `npm run build` OK.**

## Bugs y hallazgos durante el trabajo

1. **`normalizeRows([], false)` rechazaba la lista vacía.** Con el catálogo apagado, un cierre que
   mandaba `costos: []` caía en la excepción de permiso. Se corrigió tratando `[]` como "sin filas"
   antes del chequeo de permiso.
2. **SQLite devuelve `DECIMAL` como número, MySQL como cadena con escala.** El test del adaptador
   declara `importe_unitario` y `cantidad` como `TEXT` para replicar lo que devuelve MySQL; con el
   tipo nativo el test pasaba en verde y la consulta real podía devolver cero filas.
3. **`verify:build-sync` falla con el árbol sucio, y no es un defecto.** El script compara los
   bundles *unstaged* contra el build del source, así que con cambios sin commitear siempre reporta
   drift. Hay que stagear `assets/dashboard` y volver a correrlo; así dio `BUILD_SYNC=OK`. Además
   reventó con `ENOBUFS` porque el diff del bundle excede el buffer de `spawnSync`: otro motivo para
   correrlo con el árbol ya stageado. Y hay que ejecutarlo **desde `frontend/`**: invocado desde la
   raíz del repo con `node frontend/scripts/verify-build-sync.mjs` el build de Vite falla en 127 ms.
4. **Los scripts temporales `lint-tmp.sh` y `test-tmp.sh` se borraron** (a la papelera, recuperables).
   Existían porque pasar `for` con variables de shell a `wsl.exe` desde PowerShell rompía el comando.

## Pendientes

- **Habilitar la feature:** un administrador tiene que asignar `costos_conceptos.ver` y
  `costos_conceptos.editar` a los roles que correspondan. Hasta entonces, nadie ve la pantalla y el
  cierre sigue como hoy.
- **Migraciones sin aplicar** en staging (`fasa_189`) y producción: se aplican con el deploy.
- **Verificación visual con sesión real** (escritorio y móvil) de la pantalla de catálogo y del
  cierre con conceptos: no se hizo.
- **Gerencial no distingue todavía el motivo:** `MaintenanceCostReadModel` y
  `WorkOrderMaintenanceCost` siguen clasificando `SIN_MONTO` sin exponer `costo_sin_monto_motivo`.
  Con el snapshot ya persistido, el paso siguiente es que el reporte muestre "sin costo informado"
  con su motivo en vez de un cero.
- **No existe todavía un reporte de gasto por camión** que consuma `orden_costos`: hoy se guarda el
  dato y se muestra el desglose por concepto en la ficha y la impresión de la OT (#657, ver
  `BITACORA_2026-12-16_COSTOS_APLICADOS_OT.md`), pero falta la pantalla o el indicador agregado.
- **Sin conversión de moneda:** ARS en v1.
