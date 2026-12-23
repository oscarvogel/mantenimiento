# Bitácora 2026-12-23 — “Registrar km/horas” no encontraba equipos fuera de la página 1 (HWW968)

## Síntoma

Un operador buscó `HWW968` en **Campo → Registrar km/horas** (`/mantenimiento/lecturas/rapidas`)
y la pantalla respondió **“No hay coincidencias”**, con la paginación indicando
“Página 1 de 3 · 54 registros”. El equipo existía: es el mismo por el que el sistema envió el aviso
de WhatsApp de lecturas semanales.

## Causa raíz

- `frontend/src/pages/operations/QuickReadingsPage.vue` (computed `visibleEquipment`) filtraba
  **solamente** `props.data.equipment.items`, que trae la página actual (25 equipos de 54).
- El buscador era un `ref` local: no enviaba `q` al servidor ni navegaba.
- El backend ya soportaba la búsqueda de flota: `QuickReadings::index()` lee `q`,
  `ListEquipment` → `CodeIgniterEquipmentSearch::search()` filtra por código, patente y chasis
  ordenando por `codigo`, y `QuickReadingsPayload` conserva `q` en la paginación.

### Evidencia en datos reales (staging `fasa_189`, MariaDB `mantenimiento_staging`, solo lectura)

- Empresa 4: **54** equipos `ACTIVO` sin `deleted_at` (coincide con la captura).
- `HWW968` (id 13, código y patente `HWW968`): posición **29** ordenado por `codigo`
  → con `per_page=25` cae en la página 2 y el filtro local de la página 1 nunca lo ve.

## Solución

1. **Frontend** (`QuickReadingsPage.vue`):
   - El buscador ahora consulta al servidor con `q` (debounce 350 ms al escribir y `Enter` inmediato),
     usando `window.location.assign` igual que el patrón de `RegisterReadingPage.vue`.
   - La URL preserva `sucursal_id`, `tipo_id`, `per_page` y `accion=falla` (modo Informar falla),
     y no arrastra `page` (vuelve a página 1). Si el texto se vacía, navega sin `q`.
   - Se mantiene el filtrado local inmediato sobre los ítems ya cargados mientras se escribe.
   - `changeCatalogFilter()` ahora conserva `q` al cambiar sucursal o tipo.
   - Se cancela el timer de debounce al desmontar el componente.
2. **Backend** (`CodeIgniterEquipmentSearch.php`):
   - El `LIKE` sobre `codigo`, `patente` y `chasis` compara sin espacios, guiones ni mayúsculas:
     `hww 968`, `HWW-968` y `hww968` encuentran `HWW968`. Se conserva el escape literal de `%` y `_`.
3. **Tests**:
   - `QuickReadingsPage.test.js`: debounce + URL con `q` y filtros, Enter, búsqueda vacía,
     modo `accion=falla` y conservación de `q` al cambiar filtros (12 tests verdes).
   - `CodeIgniterEquipmentSearchTest.php`: casos de espacios y guiones en código, patente y chasis,
     más la regresión de wildcards (27 tests / 83 aserciones en Assets + `EquipmentQuickSearchTest`).
4. **Assets**: `npm run build` regeneró los bundles versionados; `npm run verify:build-sync` → `BUILD_SYNC=OK`.

## Validación

- PHPUnit (WSL): `tests/unit/Infrastructure/Assets` + `tests/feature/EquipmentQuickSearchTest.php`
  → **OK (27 tests, 83 assertions)**.
- Vitest: `src/pages/operations/QuickReadingsPage.test.js` → **12 passed**.
- `npm run verify:build-sync` → **OK**.
- Consulta de solo lectura contra MariaDB de staging con la expresión final del `LIKE`
  (`REPLACE(REPLACE(LOWER(...), ' ', ''), '-', '') LIKE '%hww968%'`) → devuelve `id 13 / HWW968`.

## Pendientes / observaciones

- Los chips de estado del plan preventivo (“Vencidos”, “Próximos”, “Sin plan”, “Todos 25”) siguen
  contando solo los equipos de la página cargada, no de toda la flota. Queda fuera de este arreglo.
- Deploy a producción/staging: no ejecutado en este cambio; el flujo acordado es PR → merge →
  deploy con verificación.
