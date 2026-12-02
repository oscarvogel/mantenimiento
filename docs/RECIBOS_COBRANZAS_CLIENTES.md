# Recibos y cobranzas de clientes — etapa 2 (#536), sobre el libro multimoneda (#588)

**Fecha:** 25/11/2026 · **Contexto:** `CustomerAccounts` (Domain / Application / Infrastructure).
**Depende de:** #530 (`docs/CUENTA_CORRIENTE_CLIENTES.md`).
**Prepara:** #537 (cartera de cheques) y #538 (cajas, bancos y conciliación).

---

## 1. Regla central

> **Adaptado a #588/#589 el 02/12/2026.** El recibo es el **documento** del cobro; el hecho
> económico vive en la capa de cobranzas de #588. Cada medio del recibo es un cobro de
> `cliente_cc_pagos`, en su moneda, registrado, acreditado, imputado y anulado por
> `CustomerPaymentLedger` —el mismo camino que el cobro suelto—. El recibo no escribe en el
> libro ni lleva saldos propios.

Consecuencias:

- Cada medio conserva su moneda, su importe original y su cotización congelada. El total en
  ARS del recibo es **informativo** (suma de equivalentes).
- Las imputaciones van **en la moneda de cada documento** y se reparten entre los medios del
  recibo de la misma moneda. **Un recibo no compensa monedas distintas**: un documento en USD
  solo se imputa con medios en USD.
- Las diferencias de cambio entre la cotización del documento y la del medio se asientan como
  en #588, y se revierten al anular.
- Lo acreditado, pendiente, imputado y disponible de un recibo se **derivan** de sus cobros,
  por moneda.

| Estado | Significado |
|---|---|
| `BORRADOR` | Sin número y sin cobros. Se puede descartar. |
| `CONFIRMADO` | Consumió su número correlativo. Cada medio es un cobro (`VIGENTE` o `PENDIENTE`). |
| `ANULADO` | Cada cobro se revirtió con su contraasiento y sus diferencias de cambio. No se edita ni se borra. |

---

## 2. Política de acreditación de medios (decisión del 26/11/2026)

Recepción, confirmación, acreditación y disponibilidad **no son lo mismo**. Se separa el
crédito comercial (reduce la deuda) de la disponibilidad financiera (tesorería, #537/#538).

| Medio | ¿Reduce la deuda al confirmar el recibo? | Si no, ¿cuándo? |
|---|---|---|
| Efectivo | **Sí.** | — |
| Cheque físico | **Sí**: confirmar el recibo es confirmar que se recibió. | — |
| eCheq | No. | Al **aceptarlo** (acción «Aceptar eCheq»). |
| Transferencia | Solo si se carga ya **verificada**. | Al **verificarla** (acción «Verificar transferencia»). |

1. Depositar, endosar o acreditar en el banco **no genera un segundo haber**: es tesorería.
2. Un medio pendiente es un cobro `PENDIENTE` de #588: no impacta el libro, pero sus
   imputaciones quedan **reservadas** contra el documento.
3. Al verificar/aceptar se revalidan las imputaciones y se asienta el haber una sola vez.
4. Un rechazo de cheque (#537) restituye la deuda con contraasiento en la moneda original de
   la deuda y con trazabilidad de imputaciones: corresponde a #537, que reutilizará
   `CustomerPaymentLedger::annul`.
5. Si el cheque ya fue depositado, endosado, acreditado o rechazado, o la transferencia ya
   fue conciliada, el recibo no se anula: primero se resuelve en tesorería.

---

## 3. Modelo de datos (aditivo)

Migración `2026-12-02-190000_CreateCustomerReceipts` (reemplaza a `2026-11-25-160000` del
PR original, que nunca se aplicó en staging ni en producción).

| Tabla | Rol |
|---|---|
| `cliente_recibos` | Cabecera: cliente, sucursal, serie, número, fechas, estado, total ARS informativo, responsable, confirmación y anulación. |
| `cliente_recibo_medios` | Una línea por medio: moneda, importe original, cotización congelada, equivalente ARS, datos de transferencia y `pago_id` → `cliente_cc_pagos`. |
| `cliente_cheques` | Identidad propia del cheque/eCheq (tipo, banco, número, librador, CUIT, fechas, estado de cartera). **Superficie de #537.** |
| `cliente_recibo_imputaciones` | Lo que el borrador pide imputar, en la moneda de cada documento (`moneda`, `importe_original`). Al confirmar queda `APLICADA`. |
| `cliente_recibo_adjuntos` | Comprobantes privados del recibo o de un medio. |
| `cliente_recibos_numeracion` | Contador correlativo por empresa, sucursal y serie, bloqueado al confirmar. |

No se toca el libro: los cobros de #588 ya tienen `recibo_id` y `recibo_medio_id`.
Idempotencia: el recibo se bloquea y debe estar en `BORRADOR` para confirmarse; cada medio
admite un solo cobro (`uq_cliente_recibo_medios_pago` y `pago_id` nulo al vincular); los
asientos usan las claves de #588 (`COBRANZA:{pago}`, `DIFERENCIA:{imputación}`, …).

---

## 4. Reglas de imputación

- Contra cargos `VIGENTE` y `DEBE` del **mismo cliente y empresa**, en la moneda del cargo.
- Por moneda, lo imputado no puede superar lo que el recibo cobra en esa moneda.
- Un documento puede quedar cubierto por varios medios de su moneda y por varios recibos.
- Lo no imputado queda como anticipo, en su moneda, y **descuenta del saldo total** del
  cliente. Se imputa después desde el detalle del recibo, sin generar otro haber (solo la
  diferencia de cambio, si la hay).
- No se imputa a deuda prevista (#589): solo a documentos formalizados.
- Un cargo con cobros imputados vigentes no se puede anular: primero se anulan esos cobros o
  recibos.

---

## 5. Anulación

- Solo recibos confirmados, con motivo (5 a 500 caracteres) y permiso.
- Cada cobro del recibo se anula con `CustomerPaymentLedger::annul`: contraasiento del haber y
  reversión de sus diferencias de cambio. Los cobros pendientes se anulan sin asiento.
- Los cheques en cartera pasan a `ANULADO`. El recibo conserva número, medios y auditoría.
- Bloqueos de tesorería del punto 2.5.

---

## 6. Precisión monetaria

`App\Domain\CustomerAccounts\Money` trabaja en **centavos enteros** y cotizaciones en
millonésimas enteras. La conversión a ARS usa redondeo half-up entero. Los `float` solo se
usan en el borde de persistencia (`DECIMAL(18,4)` / `DECIMAL(18,6)`). Los tests cubren
`0,10 + 0,20`, redondeos de media unidad y multomoneda.

---

## 7. Permisos

| Permiso | Administrador | Gerencial | Consulta |
|---|---|---|---|
| `clientes.recibos.ver` | Sí | Sí | No |
| `clientes.recibos.registrar` | Sí | No | No |
| `clientes.recibos.confirmar` | Sí | No | No |
| `clientes.recibos.anular` | Sí | No | No |
| `clientes.recibos.imputar` | Sí | No | No |
| `clientes.recibos.imprimir` | Sí | Sí | No |

Se validan en el backend en cada caso de uso y también en las rutas (`permission:`). La UI
oculta acciones, pero no es la autoridad.

---

## 8. Rutas

| Método | Ruta | Permiso |
|---|---|---|
| GET | `clientes/recibos` | `clientes.recibos.ver` |
| GET | `clientes/recibos/nuevo/{cliente}` | `clientes.recibos.registrar` |
| POST | `clientes/recibos` | `clientes.recibos.registrar` |
| GET | `clientes/recibos/{id}` | `clientes.recibos.ver` |
| POST | `clientes/recibos/{id}/confirmar` | `clientes.recibos.confirmar` |
| POST | `clientes/recibos/{id}/anular` | `clientes.recibos.anular` |
| POST | `clientes/recibos/{id}/descartar` | `clientes.recibos.registrar` |
| POST | `clientes/recibos/{id}/medios/{medio}/acreditar` | `clientes.recibos.confirmar` |
| POST | `clientes/recibos/{id}/imputar` | `clientes.recibos.imputar` |
| GET | `clientes/recibos/{id}/imprimir` | `clientes.recibos.imprimir` |
| POST | `clientes/recibos/{id}/adjuntos` | `clientes.recibos.registrar` |
| GET | `clientes/recibos/{id}/adjuntos/{adjunto}` | `clientes.recibos.ver` |

---

## 9. Pantallas

- `clientes/cuenta-corriente/{cliente}`: botón «Nuevo recibo», panel de recibos con lo
  cobrado por moneda y aviso de medios pendientes, y enlace «Ver recibo» en cada movimiento
  de cobro. Documentos, cobros y saldos son los de #588/#589.
- `clientes/recibos/nuevo/{cliente}`: formulario con líneas dinámicas de medios, cotización
  precargada, resumen por moneda (lo que reduce la deuda al confirmar y lo que queda
  pendiente) e imputación por documento en su moneda.
- `clientes/recibos`: listado paginado con búsqueda y filtros.
- `clientes/recibos/{id}`: detalle por moneda, estado de cada medio, «Verificar
  transferencia» / «Aceptar eCheq», imputación de lo disponible con su diferencia de cambio,
  adjuntos, impresión y anulación.

El comprobante PDF es interno: **no declara ser un comprobante fiscal autorizado por ARCA**.
Se imprime con estado `BORRADOR` o `ANULADO` bien visible. El maestro de empresas no tiene
archivo de logo, por lo que se usa una marca tipográfica con las iniciales, el nombre y el
CUIT; incorporar el logo real queda como pendiente de datos del cliente.

---

## 10. Integración con #537 y #538

- **#537 (cartera de cheques):** `cliente_cheques` ya contiene la identidad y el estado
  (`EN_CARTERA`, `DEPOSITADO`, `ENDOSADO`, `ACREDITADO`, `RECHAZADO`, `ANULADO`). El #537
  debe agregar sus movimientos y usar `recibo_medio_id` para no duplicar el cheque. El
  cheque físico ya redujo la deuda al recibirse: depositarlo o acreditarlo no genera haber.
  Al rechazarlo debe anular el cobro del medio con `CustomerPaymentLedger::annul` (restituye
  la deuda en la moneda original y revierte imputaciones y diferencias de cambio). El recibo
  no podrá anularse una vez que el cheque salió de `EN_CARTERA`.
- **#538 (cajas, bancos y conciliación):** `cliente_recibo_medios` ya reserva
  `conciliado_at`/`conciliado_por` para transferencias y `cuenta_destino`. La conciliación
  debe marcar esos campos y, si la transferencia estaba pendiente, verificarla por
  `AccreditReceiptInstrument`.
  Una transferencia conciliada bloquea la anulación.

---

## 11. Despliegue y rollback

1. Ejecutar `php spark migrate` en staging `fasa_189` (Docker/Coolify). La migración es
   aditiva y requiere las de #588 (`cliente_cc_pagos`).
2. Verificar que los seis permisos nuevos existan y que Administrador/Gerencial los tengan.
3. Publicar PHP + `assets/dashboard` reconstruido.
4. Rollback: `php spark migrate:rollback` solo si no hay recibos. Con recibos, `down()` se
   niega a propósito: el rollback de código debe mantener las tablas y columnas nuevas.

**Producción Ferozo:** no se ejecutó ninguna migración en producción. El procedimiento es el
habitual de `docs/DEPLOY_MIGRACIONES_FEROZO.md`, con backup previo y sin CLI.

---

## 12. Riesgos y pendientes

| Riesgo / pendiente | Estado |
|---|---|
| Política de acreditación por medio | **Aprobada el 26/11/2026** (punto 2). La transferencia se carga `PENDIENTE` por defecto. |
| Logo real de la empresa en el PDF | **Pendiente de datos.** No existe archivo de logo en el esquema; se usa marca tipográfica. |
| Adjuntos en el alta inicial | Se adjuntan desde el detalle (con asociación opcional al medio). No se suben en el mismo POST de creación para no mezclar archivos con la transacción contable. |
| Rechazo de cheque y conciliación | Fuera del #536; columnas y bloqueos preparados para #537/#538. |
| Numeración con huecos por anulación | El número se consume al confirmar y no se reutiliza: un hueco es preferible a duplicar un comprobante. |
| Concurrencia real | Por diseño: bloqueo del recibo, sus medios, los cargos y el contador; un medio admite un solo cobro. La suite SQLite no ejecuta dos conexiones simultáneas. |
| Fuente de la cotización en el cobro | El medio guarda su fuente (catálogo o informada); el cobro de #588 la registra como informada (`MANUAL`) con el mismo valor. |

---

## 13. Pruebas

- `tests/unit/Domain/CustomerAccounts/MoneyTest.php`
- `tests/unit/Domain/CustomerAccounts/PaymentInstrumentTest.php`
- `tests/unit/Domain/CustomerAccounts/CustomerReceiptTest.php`
- `tests/unit/Infrastructure/CustomerAccounts/FpdfCustomerReceiptPdfGeneratorTest.php`
- `tests/database/CustomerReceiptsIntegrationTest.php` (25 pruebas sobre el libro de #588:
  cada medio es un cobro, transferencia verificada y pendiente, cheque físico y eCheq,
  varios medios y monedas con cotizaciones congeladas, recibo USD contra factura USD con
  diferencia de cambio, rechazo de compensación entre monedas, pagos parciales y totales,
  varios cargos, un cargo cubierto por dos medios, anticipo en ARS y en USD imputado después
  sin otro haber, excedente, anulación con reversión de la diferencia, cargo con
  imputaciones, sobreimputación, confirmación fallida sin cobros a medias, numeración, doble
  confirmación, aislamiento, permisos, bloqueo de tesorería, filtros y paginación). Corre en
  SQLite y, con `CUSTOMER_ACCOUNTS_MYSQL`, contra MariaDB/MySQL real.
- `tests/feature/CustomerReceiptsHttpTest.php`
- `frontend/tests/operations/CustomerReceipts.test.js`
- Regresión completa: `php vendor/bin/phpunit --no-coverage` (2727 pruebas, 1 error
  ambiental de symlinks en Windows) y `npm test` (857 pruebas).
