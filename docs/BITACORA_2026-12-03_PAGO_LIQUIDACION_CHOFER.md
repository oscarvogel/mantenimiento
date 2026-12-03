# Bitácora - pago de la liquidación del chofer por viaje

**Fecha:** 03/12/2026  
**Rama:** `feat/viajes-liquidacion-pagada`  
**Origen:** pedido de Carlos Secre TSA (audios del 02/12/2026).

## Problema

En el listado de viajes operativos se ve el estado del viaje (`En curso`,
`Finalizado`) y el estado derivado `Recorrido cerrado`, pero no hay forma de
saber si la liquidación del chofer de ese viaje ya se le pagó. Con el tiempo,
los viajes cerrados se acumulan y queda la duda de si el chofer ya cobró su
comisión o si quedó pendiente.

Carlos aclaró que **no** se refiere a la factura ni al cobro al cliente: se
refiere a la liquidación del chofer, cuyo total es:

```text
comisión + otros haberes + gastos que adelantó el chofer
− anticipos de sueldo − saldo de caja del viaje
```

El cálculo actual de `TripSettlement` ya coincide con esa fórmula. No se
cambia.

## Decisión

- El pago es una **dimensión aparte del estado del viaje**. Un viaje está
  `FINALIZADO` y, además, su liquidación está `Pendiente` o `Pagada`. No se
  agrega un quinto estado al viaje.
- Solo se puede marcar un viaje `FINALIZADO` con un chofer responsable y una
  liquidación definitiva.
- El importe **no se recibe del navegador**: sale de la liquidación calculada
  en el servidor y se guarda como snapshot con su desglose. Así el comprobante
  no depende de un recálculo posterior.
- El combustible no entra en la liquidación del chofer y no afecta el pago.
- La reversión es lógica: exige motivo, guarda responsable y fecha, y conserva
  el registro. No se borra.
- Permiso nuevo `viajes.liquidar` para marcar y revertir. La consulta e
  impresión siguen en `viajes.liquidacion_chofer.ver`. Gerencial no paga.

## Implementación

| Pieza | Dónde |
|---|---|
| Migración de tabla y permiso | `2026-12-03-100000_CreateTripSettlementPayments` |
| Entidad de dominio | `app/Domain/Trips/TripSettlementPayment.php` |
| Casos de uso | `MarkTripSettlementPaid`, `VoidTripSettlementPayment` |
| Puerto y adaptador | `TripSettlementPaymentRepository`, `CodeIgniterTripSettlementPaymentRepository` |
| Lectura del listado y detalle | `CodeIgniterOperationalTripReadModel` |
| Badge y filtro | `TripOperationsIndexPage.vue` |
| Acción y modal | `TripOperationsDetailPage.vue`, `TripSettlementPaymentModal.vue` |
| Pantalla y PDF de liquidación | `TripDriverSettlementPage.vue`, `DriverSettlementPdfGenerator` |
| Permiso en instalación nueva | `InitialSeeder` |

La tabla `viaje_operativo_liquidaciones` guarda: empresa, sucursal, viaje,
chofer, fecha de pago, comisión, otros haberes, gastos del chofer, anticipos,
caja, total, medio de pago, comprobante, observaciones, autor y datos de
anulación.

## Pruebas

- Dominio: conciliación del total, saldo negativo y validaciones.
- Aplicación: pago, viaje no finalizado, pago duplicado, varios choferes,
  permiso, reversión con y sin motivo.
- Infraestructura: alta, lectura con joins y anulación lógica.
- Migración: tabla, permiso, idempotencia y rollback seguro.
- Read model: badge, filtro pagado/pendiente y detalle.
- HTTP: rutas, permiso y CSRF.
- Frontend: modal de pago y de reversión.
- Suite completa: **2.445 pruebas PHP, 0 fallos** (`phpunit.dist.xml`).
  Frontend: **624 pruebas, 0 fallos**; build de `assets/dashboard` regenerado.

> Nota local: `phpunit.xml` de este checkout está corrupto con contenido XML
> ajeno al proyecto. Las pruebas se ejecutaron con `phpunit.dist.xml`. No se
> modificó el archivo del usuario.

## Pendiente

- Aprobación previa de la liquidación y liquidación acumulada por chofer y
  período (Fase 2 de la spec).
- Comprobante de pago como documento separado; hoy el PDF de liquidación se
  sella como `PAGADA`.
- KPI de liquidaciones pendientes en el tablero.
- Validación visual en escritorio y móvil contra el entorno de staging
  `fasa_189` antes de desplegar.
