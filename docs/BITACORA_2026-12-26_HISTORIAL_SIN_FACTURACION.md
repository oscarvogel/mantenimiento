# Bitácora — Rentabilidad e historial importado sin datos de la empresa

**Fecha:** 26/12/2026
**Rama:** `fix/viajes-historial-datos-empresa`
**Contexto:** Viajes y costos operativos. Sin migraciones ni permisos nuevos.

## Problema

Revisando qué datos de la empresa ve el Responsable de mantenimiento aparecieron dos pantallas abiertas con solo `viajes.ver`: «Rentabilidad» (ingresos y margen) y el detalle del historial importado (importes facturables de los tramos y comprobantes).

## Qué se hizo

- `/viajes/rentabilidad` exige `viajes.ver` y `viajes.economico.ver` en ruta y caso de uso. Sin ese permiso no aparece en el menú, en Informes ni en el historial.
- El detalle del historial sigue disponible, pero sin permiso económico el servidor no envía precio, importes, % de facturación ni cobro de los tramos, ni los comprobantes asociados.

## Alcance

También cambia para el rol Consulta. Administrador y Gerencial ven lo mismo que antes.
