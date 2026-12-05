# Estado de esta rama: obsoleta, no mergear

**Rama:** `wip/viajes-cotizacion-costos-20261203`
**Base:** `d5dee521` (rama de #536, anterior al merge de #619)
**Último commit:** `95f3a3df` — «preserva trabajo local incompleto de cotización de costos»

## Por qué queda archivada y no se publica

Auditoría del 05/12/2026 sobre `main`: **el trabajo que esta rama intentaba hacer ya está implementado en `main`, con otra forma.**

| Pieza de esta rama | Estado en `main` |
|---|---|
| `app/Application/Trips/TripCostExchangeRate.php` | Existe, **reescrito**: la firma pasó de `fromInput(mixed $value, string $currency): float` a `fromInput(mixed $value): ?float`. La regla de negocio (ARS vale 1, la moneda extranjera usa la cotización de la empresa, la cotización 1 exige confirmación) quedó en `App\Application\Trips\TripMoneyRules`. |
| `app/Controllers/Traits/InterpretsTripCostInput.php` | Ya importa `TripCostExchangeRate` y llama `rate()` con el argumento resuelto. El problema que esta rama dejó abierto —«falta el import» y «las 8 llamadas siguen con `rate()` sin argumento»— no existe. |
| `tests/unit/Application/Trips/TripCostExchangeRateTest.php` | Existe y es **PHP válido**. La copia de esta rama está **corrupta**: 1.930 bytes en cero. |
| `docs/GUIA_CARGA_VIAJE_COMPLETO.md` | No es una guía: es un **JavaScript de Lighthouse renombrado**. No hay contenido recuperable. |

El trabajo equivalente entró por el [PR #623](https://github.com/oscarvogel/mantenimiento/pull/623) («la alta de precios de combustible usa `TripMoneyRules` y ya no inventa cotización 1 en moneda extranjera») y se siguió ajustando en los PR #627, #628 y #631.

## Qué hacer con esta rama

- **No mergear.** Si alguien la mergea, revierte `TripCostExchangeRate` a una versión anterior y rompe la regla de cotización.
- No hay nada que rescatar: los tres archivos con contenido real están superados en `main`, y los dos artefactos corruptos no tienen valor.
- Se conserva en `origin` como archivo. Si alguna vez hay que recuperar una idea de acá, el punto de partida correcto es `main`, no esta rama.

## Si hay que rehacer algo de esto

Partir de `main`, que ya tiene:

- `App\Application\Trips\TripMoneyRules` — la regla de valor y confirmación de la cotización.
- `App\Application\Trips\TripCostExchangeRate` — el lector del texto del formulario.
- `App\Controllers\Traits\InterpretsTripCostInput` — el uso en la ficha del viaje.
