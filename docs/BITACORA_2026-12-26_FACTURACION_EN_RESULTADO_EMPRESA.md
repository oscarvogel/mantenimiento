# Bitácora — Facturación al cliente en «Resultado para la empresa»

**Fecha:** 26/12/2026
**Rama:** `feat/rol-liquidador-choferes`
**Contexto:** Viajes y costos operativos. Sin migraciones ni permisos nuevos en este paso.

## Qué se hizo

- «Resultado para la empresa» suma la sección «Facturación al cliente»: estado, comprobantes, motivo de bloqueo y botones para facturar uno o varios tramos del mismo cliente. Al volver de la emisión se regresa a esa pantalla.
- El listado de viajes pierde la columna «Facturación» para todos los roles.
- El panel «Cierre del viaje» ya no factura. Con permiso económico avisa si falta facturar y enlaza al resultado; sin ese permiso no recibe datos de facturación.
- La carga de la fecha de fin, que estaba dentro de la tabla de facturación, queda en el panel en su propia sección.
- El enlace al comprobante se ofrece solo con `facturacion.ver`.

## Consecuencias

- Facturar desde un viaje exige `viajes.economico.ver` y `facturacion.emitir`. En los roles estándar solo Administrador tiene ambos.
- El listado ya no permite ver de un vistazo qué viajes faltan facturar.
