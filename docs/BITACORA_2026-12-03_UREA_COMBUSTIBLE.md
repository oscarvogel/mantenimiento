# Urea como destino del combustible — 03/12/2026

**Pedido de Carlos.** En la pantalla de carga de combustible ya existen **Camión** y **Cámara fría**.
Falta **Urea**: se carga en litros, tiene precio por litro y moneda, suma al costo del viaje, pero
**no debe afectar el consumo promedio** del camión.

## Decisión

- Se agrega `UREA` al enum `TripFuelDestination` (`TRACTOR`, `CAMARA_FRIA`, `UREA`).
- `UREA` suma al costo, al importe y al margen del viaje/tramo.
- `UREA` **no** entra al L/100 km, al rendimiento, al promedio de flota ni a la conciliación con el
  sensor del tanque.
- No hay migración: `viaje_operativo_combustible.destino` es `VARCHAR(20)` y ya acepta `UREA`.
- Las cargas existentes conservan su `destino` actual; no se reinterpretan.

## Cambios

- **Dominio:** `TripFuelDestination::Urea`, etiqueta “Urea” y `labelFor()` tolerante.
- **Cálculos:** `GetOperationalTrip` separa `fuel_liters_urea` y `fuel_liters_total`; el consumo
  sigue usando solo `fuel_liters` (tractor). El odómetro de cámara/urea no estima km.
- **Módulo de Combustible:** litros de urea en totales y por viaje; el lector agrega
  `litros_urea`/`litros_total`; la bandeja de precios muestra el destino.
- **Tablero operativo:** `litros_urea` en el resumen y en la pista de la tarjeta de combustible.
- **Conciliación:** solo cargas `TRACTOR`; cámara fría y urea quedan afuera.
- **PDF:** columna Destino, resumen de litros por destino y nota de que cámara/urea no entran al
  consumo.
- **Pantallas:** opción Urea en la ficha del viaje y en el módulo; tabla y tarjetas con el desglose.
- **Documentación:** spec del sistema, circuito de viajes y contratos entre contextos.

## Pruebas

- PHPUnit completo y Vitest completo se ejecutan antes del commit.
- Casos nuevos: `TripFuelDestination::fromInput('urea')`, costo sin consumo, panel con urea,
  lector con `litros_urea`, conciliación que ignora urea y PDF con la columna Destino.

## Despliegue

- Rama `feat/viajes-combustible-urea` desde `main` (`96e45bf0`).
- Sin migraciones nuevas.
- Build de `assets/dashboard` regenerado y `verify:build-sync` antes de publicar.
- Deploy a Ferozo por FTPS según `docs/DEPLOY_FEROZO.md`; no hay CLI ni `php spark` en producción.
