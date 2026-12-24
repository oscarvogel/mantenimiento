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

## Decisión

- Todas las acciones de la fila viven en una única columna, renombrada **Acciones**
  (alineada a la derecha), en un `flex-col items-end gap-1`.
- Orden fijo y uniforme para viajes finalizados: **Ver viaje**, **Cierre del viaje**,
  **Marcar pagado**. Las tres usan exactamente la misma clase de enlace
  (`font-semibold text-primary hover:text-primary-hover`), sin íconos ni píldoras.
- «Marcar pagado» conserva su condición de visibilidad (permiso `canMarkSettlementPaid`,
  viaje `FINALIZADO` y liquidación no pagada) y el mismo destino de siempre
  (`?pagar-liquidacion=1` con `volver`), pero ya no se muestra dentro de Estado.
- La columna **Estado** queda solo con píldoras de estado (Finalizado, Pago pendiente,
  Recorrido cerrado, Liquidación pagada). Se elimina el import de `primaryButtonSm` que
  quedó sin uso.
- Los botones de encabezado de página («Tablero» y «Nuevo viaje») mantienen su patrón
  de píldora con ícono; las acciones de fila son enlaces, mismo patrón que ya usaba la
  celda derecha.
- En la verificación a 1366x768 los enlaces se partían en varias líneas dentro de la
  columna estrecha («Cierre del / viaje», «Marcar / pagado»): se agrega
  `whitespace-nowrap` al contenedor de acciones y el test lo cubre.

## Archivos

- `frontend/src/pages/operations/TripOperationsIndexPage.vue`: encabezado «Detalle» →
  «Acciones»; se quita el enlace de la celda Estado; se agrega «Marcar pagado» como
  tercer enlace de la celda Acciones; se quita `primaryButtonSm` del import.
- `frontend/tests/operations/TripOperationsIndexPage.test.js`: test nuevo «agrupa las
  acciones de la fila en la columna Acciones y deja Estado solo con los badges»
  (encabezado, celda Estado sin el enlace, celda Acciones con los tres controles en orden).
- `assets/dashboard`: build regenerado (`main-CVJe7qXU.js` y perfiles nuevos).
  `verify:build-sync` → `BUILD_SYNC=OK`.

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
