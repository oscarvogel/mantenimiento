# Bitácora 19/12/2026 — Factura desde viaje con moneda DOL/EUR

**Contexto:** Facturación electrónica (agente 14) + Viajes y costos operativos (agente 12).
**Origen:** `TAREA_FACTURACION_VIAJE_MONEDA.md`, `docs/CONTRATOS_ENTRE_CONTEXTOS.md` §4.19 y §4.20.
**Alcance de esta entrega:** la factura desde viaje (H3c) toma la moneda y la cotización de los
tramos elegidos. Sin migraciones: el esquema de `viajes_operativo_tramos` y
`comprobantes_venta_viajes` ya tenía las columnas necesarias.

---

## 1. Qué se hizo

1. `TramoFacturable` expone la moneda del tramo (`ARS`, `USD`, `EUR`, etc.), su cotización de 6
   posiciones y su flete de facturación en esa moneda, además del equivalente en pesos. Incorpora
   `monedaArca()`, `montoFacturable($monedaComprobante)` y `importeNeto($monedaComprobante)`.
2. El adaptador de Viajes (`CodeIgniterTramoFacturableReader`) lee `moneda`, `cotizacion` y
   `flete_facturacion` con sus escalas reales; los valores vacíos o inválidos se normalizan a
   `ARS`, `0.000000` y `0.0000`. La regla de `puedeFacturar` no cambió: sigue exigiendo
   `flete_facturacion_ars > 0`.
3. `PrepararFacturaDeViajeForm` decide la moneda del comprobante: si todos los tramos elegidos
   están en `USD` o `EUR`, comparten moneda y cotización normalizada half-up a 4 decimales y tienen
   flete positivo en esa moneda, prellena en `DOL` o `EUR`; en cualquier otro caso usa `PES` con
   cotización `1.0000` y los importes en pesos.
4. `EmitirFacturaDeViaje` revalida en servidor, después de preparar el formulario y antes de
   llamar al portal, que una factura en `DOL`/`EUR` tenga todos los tramos elegidos cargados en
   esa moneda y con flete positivo en ella. En `PES` no agrega restricciones.
5. `ComprobanteViajeRepository::vincular` recibe la moneda del comprobante y guarda en
   `importe_facturado` el neto del tramo en esa moneda, nunca el precio editado en pantalla.
6. El formulario de emisión muestra el banner con la unidad de la moneda prellenada y, cuando el
   prellenado viene en dólares o euros, permite pasar a pesos convirtiendo los precios con la
   cotización vigente (BigInt, half-up a 4 decimales) y restaurar los importes originales al volver
   a la moneda prellenada.

## 2. Decisiones tomadas

| Tema | Decisión | Motivo |
|---|---|---|
| Moneda del comprobante | Sale de los tramos elegidos; no la fija `PES` ni la elige libremente el operador | Un comprobante de ARCA lleva una sola moneda y una sola cotización. |
| Tramos mixtos o no soportados | Mezcla de monedas/cotizaciones, `ARS`, `BRL`/`PYG` u otra fuera de catálogo se factura en `PES` con `flete_facturacion_ars` | Es el único equivalente en pesos homogéneo y ya guardado; evita inventar conversiones. |
| Mapeo Viajes → ARCA | `ARS → PES`, `USD → DOL`, `EUR → EUR` | ARCA usa `DOL` para el dólar; `USD` es el código de Viajes. |
| Escalas | Cotización de tramo `DECIMAL(18,6)` normalizada half-up a 4 decimales; importes siempre string decimal | La validación de Facturación admite hasta 4 decimales en el formulario y se evita punto flotante. |
| Validación de servidor | `DOL`/`EUR` exigen todos los tramos en esa moneda y flete positivo; `PES` siempre se acepta | El formulario es editable y el navegador no es fuente de verdad. |
| Vínculo de tramos | `vincular(..., string $monedaComprobante)` guarda el neto en la moneda del comprobante | El importe del vínculo debe representar lo facturado, no el precio que el operador pudo editar. |
| Cambio de moneda en pantalla | `DOL`/`EUR` → `PES` convierte con la cotización del formulario o, si no es válida, con la del prefill; volver a la moneda prellenada restaura los originales. Otros cambios no convierten | No hay cotización conocida entre dólares y euros, y cambiar la etiqueta sin convertir distorsionaría los importes. |
| Camino `old` tras error de validación | No se tocan los precios del usuario | Se conserva lo cargado y editado antes del rechazo. |

## 3. Cambios por capa

Sin migraciones: no hay cambio de esquema.

- **Aplicación (Facturación):**
  - `app/Application/Facturacion/TramoFacturable.php`: campos `moneda`, `cotizacion`,
    `fleteFacturacion`; `monedaArca()`, `montoFacturable()` e `importeNeto($monedaComprobante)`.
  - `app/Application/Facturacion/PrepararFacturaDeViajeForm.php`: cálculo de moneda/cotización y
    renglones con `montoFacturable` e `importeNeto`.
  - `app/Application/Facturacion/EmitirFacturaDeViaje.php`: revalidación de moneda antes de
    emitir y paso de la moneda a `vincular`.
  - `app/Application/Facturacion/Port/ComprobanteViajeRepository.php`: nueva firma de `vincular` y
    documentación de `importe_facturado`.
- **Infraestructura:**
  - `app/Infrastructure/Trips/CodeIgniterTramoFacturableReader.php`: SELECT y mapeo de los campos
    nuevos con normalización de moneda, cotización y flete; `decimal()` generalizado por escala.
  - `app/Infrastructure/Facturacion/CodeIgniterComprobanteViajeRepository.php`: usa
    `importeNeto($monedaComprobante)`.
- **Presentación / Frontend:**
  - `frontend/src/pages/facturacion/netos.js`: `formatScaled` y `multiplyPriceByRate` con BigInt.
  - `frontend/src/pages/facturacion/ComprobanteFormPage.vue`: banner dinámico por moneda y handler
    `@change` del selector de moneda para prellenados en `DOL`/`EUR`.
- **Soporte de pruebas y documentación:**
  - `tests/_support/Facturacion/InMemoryComprobanteViajeRepository.php`: `vincular` y
    `vincularTramo` adaptados a la moneda del comprobante.
  - `docs/CONTRATOS_ENTRE_CONTEXTOS.md` §4.19 y §4.20 actualizados.

## 4. Pruebas agregadas y actualizadas

- `tests/unit/Infrastructure/Trips/CodeIgniterTramoFacturableReaderTest.php`: schema SQLite con
  tipos reales, tramo `USD` y verificación de `moneda`, `cotizacion` (6 posiciones),
  `fleteFacturacion` (4 posiciones) y defaults `ARS` / `1.000000` / `0.0000`.
- `tests/unit/Application/Facturacion/PrepararFacturaDeViajeFormTest.php`: regresión en pesos,
  prellenado en dólares y euros, distinta cotización, mezcla de monedas, moneda fuera de catálogo
  (`BRL`), cotización cero/inválida, flete en moneda cero y cotizaciones que redondean a la misma
  cotización de 4 decimales.
- `tests/unit/Infrastructure/Facturacion/CodeIgniterComprobanteViajeRepositoryTest.php`: llamadas
  actualizadas y caso de vínculo en `DOL` con `importe_facturado` en dólares.
- `tests/unit/Application/Facturacion/EmitirFacturaDeViajeTest.php`: emisión `DOL` con tramos
  `USD` (gateway y vínculo en dólares), rechazo `DOL` con tramo `ARS`, rechazo `EUR` con tramo
  `USD`, rechazo de tramo `USD` sin flete en dólares y emisión `PES` con tramo `USD` vinculado en
  pesos.
- `tests/feature/FacturacionComprobantesHttpTest.php`: schema ampliado, prellenado HTTP en `DOL`,
  POST en `DOL` con tramos `USD` y rechazo de POST en `DOL` con tramo `ARS` sin comprobante nuevo.
- `tests/unit/Application/Trips/TripBillingEnrichmentTest.php` y
  `tests/unit/Application/Trips/ListOperationalTripsBillingTest.php`: helpers actualizados con los
  campos nuevos.
- `frontend/src/pages/facturacion/netos.test.js`: `formatScaled` y conversión de precios con
  redondeo half-up.
- `frontend/src/pages/facturacion/ComprobanteFormPage.test.js`: prellenado en dólares, conversión
  `DOL → PES → DOL`, fallback de cotización del prefill, regresión de prellenado en pesos y de
  camino `old`.

## 5. Validaciones ejecutadas

- Backend (WSL, PHP 8.5.4):

  ```text
  php vendor/bin/phpunit --no-coverage tests/unit/Application/Facturacion \
    tests/unit/Infrastructure/Trips/CodeIgniterTramoFacturableReaderTest.php \
    tests/unit/Infrastructure/Facturacion/CodeIgniterComprobanteViajeRepositoryTest.php \
    tests/feature/FacturacionComprobantesHttpTest.php tests/unit/Application/Trips
  ```

  Resultado: `OK (500 tests, 1854 assertions)`.

- Frontend (PowerShell):

  ```text
  npx vitest run src/pages/facturacion
  ```

  Resultado: `3` archivos y `27` pruebas aprobadas.

No se ejecutó `git commit` ni `git push`; los cambios quedaron en el worktree
`facturacion-viaje-moneda`.

## 6. Riesgos y pendientes

- Cambiar entre `DOL` y `EUR` (o de `PES` prellenado a moneda extranjera) no convierte precios
  porque no hay cotización cruzada conocida; el servidor rechaza la emisión si los tramos no están
  cargados en la moneda solicitada.
- La conversión en pantalla es una ayuda visual: el importe persistido en el vínculo y el neto del
  comprobante siempre se derivan de los tramos en el servidor.
- Sigue fuera del alcance el circuito de aprobación y pago de liquidaciones y cualquier cambio de
  esquema de monedas de Viajes.
