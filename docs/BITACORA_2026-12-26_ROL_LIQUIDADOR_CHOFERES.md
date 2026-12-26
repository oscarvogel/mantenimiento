# Bitácora — Rol «Liquidador de choferes»

**Fecha:** 26/12/2026
**Rama:** `feat/rol-liquidador-choferes`
**Contexto:** Organización, identidad y acceso; Viajes y costos operativos.

## Problema

Quien liquida a los choferes usa «Responsable de mantenimiento», que incluye `viajes.operar`: puede editar, cerrar y anular viajes. El cliente pidió que solo liquide.

## Qué se hizo

- Migración `2026-12-26-150000`: crea el rol con `viajes.ver`, `viajes.liquidacion_chofer.ver` y `viajes.liquidar`. Agrega un rol y tres relaciones; no toca otros roles, usuarios ni permisos, y es repetible.
- `down()` quita el rol solo si nadie lo tiene asignado.
- `InitialSeeder` lo incluye para instalaciones nuevas.

## A tener en cuenta

- Los permisos de varios roles se suman: para limitar a una persona hay que quitarle también «Responsable de mantenimiento», y con eso pierde el acceso a mantenimiento.
- El pago se marca solo en viajes finalizados. Cerrar el viaje y cargar gastos, adelantos, haberes o porcentaje del chofer exige `viajes.operar`: lo hace otra persona.

## Cobertura agéntica

Sin capacidades nuevas: el rol reutiliza permisos existentes (VOP-35 y VOP-36 siguen con la deuda ya registrada).
