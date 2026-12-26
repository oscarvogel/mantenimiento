# Cierre del viaje sin flete de facturación — 26/12/2026

## Problema
Quien opera viajes ya no ve ni carga el flete de facturación, pero el cierre lo exigía: dependía de que Administración lo cargara antes.

## Decisión (Oscar)
- El viaje se puede cerrar aunque falte el flete de facturación. El de liquidación y la fecha de fin siguen siendo obligatorios.
- Administración carga el flete de facturación después del cierre, en «Resultado para la empresa», y lo puede modificar aunque el viaje esté cerrado: muchas veces depende del memo que emite el cliente.
- Reemplaza, solo para ese flete, la decisión del 12/11/2026 de no cerrar con fletes faltantes.

## Cambios
- `FinishTrip` consulta `ordersWithMissingLiquidation()` (antes `ordersWithMissingAmounts()`).
- `SetTripLegInvoice`: en un viaje finalizado, la primera carga no pide motivo (`EDICION`) y modificarla sí (`CORRECCION`). La liquidación pagada ya no bloquea ninguna de las dos, porque no cambia. Con comprobante o cargo formalizado se bloquea siempre.
- La pantalla del viaje y el panel de cierre ya no reciben qué tramos no tienen flete de facturación.
- Guía del asistente actualizada. Sin migración.

## Consecuencia
Mientras falte el flete, el viaje cerrado queda con «Facturación incompleta» en el resultado gerencial y sin margen. El total facturado del tablero de viajes no lo incluye.
