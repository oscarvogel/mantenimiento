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
- Suite completa: **2.779 pruebas PHP, 0 fallos** (`phpunit.dist.xml`).
  Frontend: **880 pruebas, 0 fallos**; build de `assets/dashboard` regenerado.

> Nota local: `phpunit.xml` de este checkout está corrupto con contenido XML
> ajeno al proyecto. Las pruebas se ejecutaron con `phpunit.dist.xml`. No se
> modificó el archivo del usuario.

## Staging `fasa_189`

- Rama desplegada: `feat/viajes-liquidacion-pagada-main`, commit
  `572aafb7892bb82eace7e7881eaf43114841e43a`, rebasada sobre `origin/main`
  para no pisar el release vigente.
- Contenedor: `bdqictyu4q5xkfuh6aoh7sr8-20261203T183026`, imagen
  `bdqictyu4q5xkfuh6aoh7sr8:572aafb7892bb82eace7e7881eaf43114841e43a`,
  `healthy`. Deploy finalizado el 03/12/2026 18:43 UTC.
- Migración `2026-12-03-100000 CreateTripSettlementPayments` aplicada
  (`migrate:status` en 74). Tabla `viaje_operativo_liquidaciones` creada y
  permiso `viajes.liquidar` otorgado a Administrador y Responsable de
  mantenimiento; Gerencial no lo recibió.
- Gates HTTP: `/login` 200; `/.env`, `/app`, `/vendor` y `/writable` 403.
  El bundle servido contiene `Liquidación pagada`, `Pago pendiente` y
  `Marcar liquidación como pagada`.
- Prueba funcional con el usuario demo en el viaje #1:
  - el listado mostró el filtro **Pago de liquidación** y el badge
    **Pago pendiente** en los tres viajes finalizados;
  - el detalle mostró **Total a liquidar ARS 112.000,00** y el botón
    **Marcar liquidación como pagada**;
  - al confirmar, el banner mostró **Liquidación pagada** con fecha,
    importe, autor y comprobante, y el botón cambió a **Revertir pago**;
  - al revertir con motivo, el pago dejó de contar y el botón volvió a
    **Marcar liquidación como pagada**.
- La fila de prueba quedó anulada (no borrada): `anulado_at` con el motivo
  `Prueba de reversión en staging`; pagos activos = 0.
- El PAT temporal de Coolify se borró (`PAT_ROWS_DELETED=1`, restantes 0) y
  se limpiaron `/tmp/pat.txt`, `/tmp/pat-host.txt` y los scripts auxiliares.

## Incidente de deploy (03/12/2026)

- El primer deploy aplicó la migración **antes** de subir el archivo de
  migración. El runner no tenía nada nuevo que aplicar y la tabla no se creó.
- Al entrar al listado, la consulta a `viaje_operativo_liquidaciones` falló y
  el controlador redirigió a la misma URL, produciendo
  `ERR_TOO_MANY_REDIRECTS` en el navegador.
- Corrección: se subió el archivo de migración (ya formaba parte del upload de
  `app/`), se ejecutó el portón, se verificó `TABLE_OK` y se confirmó que
  `migrate.php` quedó en 404. El log no registró errores nuevos después de la
  corrección.
- **Orden correcto para próximos deploys:** subir primero
  `app/Database/Migrations/<nueva>.php`, ejecutar la migración y recién
  después subir el resto del código y los assets. El orquestador
  `scripts/deploy-ferozo.py` ya hace el upload antes de migrar; si se hace un
  deploy manual, respetar ese orden o subir solo la migración primero.

## Pendiente

- PR / merge a `main` de la rama rebasada.
- Aprobación previa de la liquidación y liquidación acumulada por chofer y
  período (Fase 2 de la spec).
- Comprobante de pago como documento separado; hoy el PDF de liquidación se
  sella como `PAGADA`.
- KPI de liquidaciones pendientes en el tablero.
- Validación visual de Carlos en escritorio y móvil sobre `fasa_189`.
