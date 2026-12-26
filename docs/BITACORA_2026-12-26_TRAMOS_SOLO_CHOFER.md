# Bitácora — La pantalla del viaje muestra solo lo del chofer

**Fecha:** 26/12/2026
**Rama:** `claude/liquidacion-chofer-tramos-280d1c`
**Contexto:** Viajes y costos operativos. Sin migraciones ni permisos nuevos.

## Pedido

El flete de facturación se veía en «Tramos», la pantalla con la que se liquida al chofer. El cliente pidió que no se vea ahí bajo ningún punto de vista.

## Qué se hizo

- El servidor quita importe, moneda y cotización de facturación, y el estado de facturación al cliente, de la pantalla del viaje, para todos los usuarios.
- Alta, edición y corrección de tramos ya no reciben esos campos; al editar o corregir se conserva lo guardado.
- El flete de facturación se carga en «Resultado para la empresa» (`SetTripLegInvoice`, permiso `viajes.economico.ver`), con auditoría y motivo si el viaje está finalizado.
- El panel de cierre muestra el importe solo con ese permiso.

## Consecuencia operativa

Para cerrar un viaje siguen haciendo falta los dos fletes: el de facturación lo carga ahora Administrador o Gerencial.

## Pendiente

- Rol «Liquidador de choferes»: ver viajes y liquidar, sin editar ni anular.
- Llevar los botones y el estado de facturación al cliente a «Resultado para la empresa»; mientras tanto se factura desde el panel de cierre.

## Pruebas

PHPUnit 4056 (55 omitidas), Vitest 1161, sin fallas. Falta la revisión visual en navegador.
