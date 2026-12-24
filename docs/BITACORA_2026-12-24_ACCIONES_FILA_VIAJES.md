# Bitácora 2026-12-24 — Acciones de la fila ordenadas en Viajes operativos

## Problema reportado

En **Viajes → Operativos** el usuario vio la fila desordenada:

- «Marcar pagado» se dibujaba dentro de la columna **Estado**, al lado de la píldora
  «Pago pendiente» (el `<a>` con `primaryButtonSm` era `inline-flex` dentro del mismo
  `span` del badge), como un botón grande sin ícono.
- Las otras acciones («Ver viaje» y «Cierre del viaje») estaban en la columna derecha
  «Detalle» como enlaces de texto.
- Resultado: acciones repartidas en dos columnas y con estilos distintos (píldora vs
  enlace, con y sin ícono), y filas de distinta altura según el estado de pago.

## Decisión final

- Todas las acciones de la fila viven en una única columna, renombrada **Acciones**
  (alineada a la derecha), en un `flex items-center justify-end gap-1`.
- Orden fijo y uniforme para viajes finalizados: **Ver viaje** (`EyeIcon`),
  **Cierre del viaje** (`ClipboardDocumentCheckIcon`) y **Marcar pagado**
  (`BanknotesIcon`). Las tres son botones-ícono del mismo tamaño (ícono `size-5` dentro
  de un botón `size-9`), mismo color y mismo hover, sin texto visible.
- Cada botón-ícono lleva `title` con el texto humano para el tooltip nativo
  («Ver viaje», «Cierre del viaje», «Marcar pagado») y `aria-label` con el número de
  viaje para lectores de pantalla. `Ver viaje` tiene además
  `data-testid="view-trip-from-list"`.
- Se agrega la clase compartida `iconButtonSm` en `frontend/src/ui/buttons.js`
  (misma base que `iconButton`, `size-9`, `text-primary`, `hover:bg-primary-subtle`).
- «Marcar pagado» conserva su condición de visibilidad (permiso `canMarkSettlementPaid`,
  viaje `FINALIZADO` y liquidación no pagada) y el mismo destino de siempre
  (`?pagar-liquidacion=1` con `volver`), pero ya no se muestra dentro de Estado.
- La columna **Estado** queda solo con píldoras de estado (Finalizado, Pago pendiente,
  Recorrido cerrado, Liquidación pagada). Se elimina el import de `primaryButtonSm` que
  quedó sin uso.

### Historial de la iteración

1. PR #709: se movió «Marcar pagado» a la columna **Acciones** con las tres acciones
   como enlaces de texto uniformes (`font-semibold text-primary hover:text-primary-hover`).
2. PR #710: se agregó `whitespace-nowrap` a la celda para que los enlaces no se partieran
   a 1366x768.
3. Feedback del usuario sobre ese resultado: «no me gusta solo link, no podes poner iconos
   con tooltip». Se reemplazaron los enlaces por los botones-ícono con tooltip descritos
   arriba.

## Archivos

- `frontend/src/pages/operations/TripOperationsIndexPage.vue`: encabezado «Detalle» →
  «Acciones»; Estado sin acciones; celda Acciones con los tres botones-ícono y tooltip;
  íconos `EyeIcon`, `ClipboardDocumentCheckIcon`, `BanknotesIcon`; import de
  `iconButtonSm`.
- `frontend/src/ui/buttons.js`: nueva constante `iconButtonSm`.
- `frontend/tests/operations/TripOperationsIndexPage.test.js`: test de la fila (encabezado,
  Estado sin acciones, orden de las tres acciones, `title` como tooltip, `aria-label`,
  ícono SVG presente y sin texto) y ajustes de los tests que buscaban el texto «Ver viaje»
  o «Marcar pagado».
- `docs/DESIGN_TOKENS.md`: se documenta `iconButtonSm` junto a los botones compartidos.
- `assets/dashboard`: build regenerado; `verify:build-sync` → `BUILD_SYNC=OK`.

## Validación

- `npx vitest run tests/operations/TripOperationsIndexPage.test.js
  tests/operations/TripClosingPanel.test.js
  tests/operations/TripOperationsDetailPage.test.js` → **3 archivos, 96 tests passed**
  (TripOperationsIndexPage: 25).
- `npm run build` → `ENCODING_QA=OK` en source y build, `vite build` OK.
- `npm run verify:build-sync` → `BUILD_SYNC=OK`.
- Cambio solo de presentación (frontend); sin backend, permisos, rutas ni migraciones.

## Pendientes

- Verificar en staging (`fasa_189`) en escritorio 1638x969 y 1366x768.
- Desplegar a producción Ferozo cuando el usuario lo autorice.
- Limpieza pendiente de bundles viejos en Ferozo con `remote-prune`.
