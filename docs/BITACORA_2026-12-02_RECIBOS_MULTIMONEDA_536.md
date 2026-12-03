# Bitácora — Recibos sobre el libro multimoneda (#536 / PR #587)

**Fecha:** 02/12/2026 · **Issue:** [#536](https://github.com/oscarvogel/mantenimiento/issues/536) · **PR original:** [#587](https://github.com/oscarvogel/mantenimiento/pull/587)
**Rama:** `feat/536-recibos-multimoneda` (base `main` @ `a5bce6de`, con #588 y #589) · **Contexto:** Cuenta corriente de clientes.

## 1. Punto de partida

El PR #587 se escribió sobre `18d3f859`, antes de #588 y #589, y quedó 170 commits atrás de
`main`. Tenía tres incompatibilidades con lo que se aprobó después:

- **Imputaba en pesos** (`importe_ars`): un cobro en ARS podía cancelar una deuda en USD, la
  compensación cruzada que #588 prohíbe.
- **Escribía el libro por su cuenta** (`postCredit`/`postDebit` con `recibo_id` en
  `cliente_cc_movimientos`), sin moneda original ni diferencias de cambio.
- **El cheque físico quedaba pendiente** hasta acreditarlo, contra la decisión del 26/11/2026.

Se trajo el commit `d5dee521` con `cherry-pick` sobre `main` y se adaptó; el PR #587 no se
tocó.

## 2. Decisión de diseño

El recibo es el **documento** del cobro; el hecho económico es el **cobro de #588**.

| Pieza | Qué hace |
| --- | --- |
| `CustomerPaymentLedger` (nuevo) | Núcleo extraído de `RegisterCustomerPayment`, `CreditCustomerPayment` y `AnnulCustomerPayment`, más `impute` para imputar lo disponible de un cobro sin otro haber. Sin permisos propios. Los tres casos de uso de #588 quedaron como envoltorios que chequean `clientes.cc.cobrar`. |
| `ReceiptSettlement` (nuevo) | Confirma el recibo registrando **un cobro por medio**, con las imputaciones repartidas entre los medios de la misma moneda; verifica/acepta medios pendientes; imputa lo disponible; anula revirtiendo cada cobro. |
| `CustomerReceiptRepository` | Solo el documento: cabecera, medios, cheques, imputaciones pedidas, numeración, adjuntos y el vínculo `pago_id`. Ya no escribe en el libro. |
| `CodeIgniterCustomerReceiptReadModel` | Reescrito: lo acreditado, pendiente, imputado y disponible se derivan de los cobros, **por moneda**. |
| Migración | `2026-11-25-160000` → `2026-12-02-190000_CreateCustomerReceipts` (nunca se había aplicado). Sin totales acreditado/imputado en la cabecera, `pago_id` en los medios, imputación del borrador con `moneda` + `importe_original`, y sin columnas nuevas en el libro. |

Política de acreditación (Oscar, 02/12/2026): **todo medio del recibo reduce la deuda al
confirmarlo**. La transferencia, porque si está en el recibo ya entró; el cheque físico y el
eCheq, porque ya se recibieron. Si un cheque o eCheq se rechaza después, se registra un débito
(#537). Depositar, endosar o acreditar en el banco no genera otro haber. Reemplaza la lectura
del 26/11 (eCheq al aceptarse, transferencia al verificarse), con la que se hizo la primera
prueba de staging.

Arreglo de paso: anular un cargo con cobros imputados ahora se bloquea mirando
`cliente_cc_imputaciones` (antes el PR miraba su tabla propia). Cubre también el cobro suelto
de #588, que no tenía esa protección.

## 3. Pruebas

- `tests/database/CustomerReceiptsIntegrationTest.php`: 25 pruebas reescritas sobre el libro de
  #588 (ver la lista en `docs/RECIBOS_COBRANZAS_CLIENTES.md` §13), incluidas recibo USD contra
  factura USD con diferencia de cambio, rechazo de compensación entre monedas, anticipo en USD
  imputado después que asienta solo la diferencia, anulación que revierte la diferencia y
  confirmación fallida sin cobros a medias.
- Dominio: `CustomerReceiptTest` (imputación por moneda, cheque físico y eCheq) y
  `PaymentInstrumentTest`.
- Suite PHP completa: **2727 pruebas**; un error ambiental preexistente
  (`ArchivoRespaldoBucketsTest`, `symlink()` sin permiso en Windows). Las pruebas de #588 y
  #589 siguen en verde sin cambios de comportamiento.
- Frontend: **857 pruebas**, sin fallos (`CustomerReceipts.test.js` reescrita: 9).

## 4. Pantallas

- Recibo nuevo: resumen por moneda (lo que reduce la deuda al confirmar y lo que queda
  pendiente), imputación por documento en su moneda y aviso cuando falta un medio en esa
  moneda.
- Detalle: tarjetas por moneda, estado de cada medio, botones «Verificar transferencia» /
  «Aceptar eCheq», imputación de lo disponible y diferencia de cambio por imputación.
- Listado: cobrado, acreditado y pendiente por moneda.
- Cuenta corriente del cliente: botón «Nuevo recibo», panel de recibos y «Ver recibo» en los
  movimientos de cobro.

## 5. Memoria compartida

La bóveda Vogel (`D:/notebook/vogel-conocimientos`, anotada en `~/.vogel-knowledge-path`)
describe el PR #587 original como vigente, por ejemplo «el cheque físico queda pendiente
hasta acreditación expresa». Eso quedó superado por la decisión del 26/11/2026 y por esta
adaptación; se registró en la nota de sesión para que el consolidador actualice
`BUSINESS_RULES` y `CURRENT_STATE`.

## 6. Staging (`fasa_189`)

Verificación previa: host `fasa-PowerEdge-T40` (192.168.0.189), aplicación `mantenimiento-staging`
en el environment `staging`, `production` con 0 recursos. Despliegue con PAT temporal de Coolify
(borrado al terminar; quedan los 6 tokens que había). Un primer deploy se disparó con el SHA
completo mal escrito y falló en el checkout sin tocar el contenedor; se corrigió y se volvió a
desplegar.

```text
rama       : feat/536-recibos-multimoneda @ c1f4c237
deployment : uj1zbkvm3599djol3ezdvhl6 (finished)
contenedor : bdqictyu4q5xkfuh6aoh7sr8-20261202T185707   salud: healthy
migración  : 2026-12-02-190000 CreateCustomerReceipts aplicada (batch 73) contra MariaDB 11,
             con sus foreign keys; 0 pendientes; 6 permisos clientes.recibos.*
```

**Prueba con los casos de uso reales, en una transacción revertida al final** (comando temporal
`prueba:536`, copiado al contenedor y borrado). Empresa 7, cliente 358, tramo 12 formalizado con
memo. Se corrió en ARS (deuda 3.000.000) y en USD (deuda USD 2.000 a 1.500):

| Paso | ARS | USD |
| --- | --- | --- |
| Recibo con efectivo (½) y eCheq (¼), todo imputado: confirmado y numerado; un cobro por medio, efectivo `VIGENTE` y eCheq `PENDIENTE`; solo el efectivo impacta el libro | OK | OK |
| Aceptar el eCheq: impacta una vez; la segunda aceptación se rechaza | OK | OK |
| Anticipo en la misma moneda imputado después: sin otro haber; documento cancelado | OK | OK |
| Recibo en pesos contra el documento en USD: rechazado («no se compensan monedas distintas») | — | OK |
| Anular el cargo con cobros imputados: bloqueado | OK | OK |
| Detalle por moneda, listado, estado de cuenta con el recibo y movimientos vinculados, PDF | OK | OK |
| Anular el recibo: sus dos cobros `ANULADO`, dos contraasientos, el documento recupera ese saldo | OK | OK |
| Rollback: recibos, medios, cheques, cobros, imputaciones, libro, cargos, previstos y auditoría iguales que antes | OK | OK |

**21/21 en ARS y 22/22 en USD.**

**HTTP sin sesión:** `/login` 200; `.env`, `app`, `vendor` y `writable` 403; listado, nuevo,
detalle de recibo y cuenta corriente 302 al login; los cinco POST de recibos sin CSRF 403. El
bundle servido (`main-D8td1zsT.js`) contiene los textos nuevos. Log del día sin errores nuevos.

Esa primera corrida se hizo con la política anterior (eCheq pendiente hasta aceptarlo). Ver §6 bis
para la corrida con la política definitiva.

### 6 bis. Corrida con la regla definitiva

Redeploy de `feat/536-recibos-multimoneda @ 684fdd1e` (deployment `9nad9t24osq0eyllvrmf1mqj`,
contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261202T192025`, sano; PAT borrado, quedan los 6 tokens
previos). La migración ya estaba aplicada; 0 pendientes. Con todo medio acreditando al
confirmar:

- El recibo con efectivo y eCheq deja **los dos cobros `VIGENTE`**, dos haberes en el libro, el
  documento baja por ambos y el cheque sigue `EN_CARTERA`.
- Acreditar otra vez el eCheq se rechaza («ya impacta»).
- El resto (anticipo sin otro haber, rechazo de compensación entre monedas, cargo con cobros no
  anulable, lecturas y PDF, anulación con contraasientos) igual que en la corrida anterior.

**20/20 en ARS y 21/21 en USD**, con rollback total.

**Staging queda apuntando a `feat/536-recibos-multimoneda`.** Reapuntarlo a `main` antes de
borrar la rama.

### 6 ter. Revisión visual con sesión iniciada (03/12/2026)

En `https://mantenimiento.staging.186.5.245.12.sslip.io`, con la sesión de una usuaria de TSA
iniciada por el usuario, sobre `baab5372` (deployment `pbf7k2atwolh0e6eizyhmhuo`, contenedor
`bdqictyu4q5xkfuh6aoh7sr8-20261202T195509`). Cliente de prueba con un saldo inicial de
ARS 1.000.000 cargado para la ocasión.

| Paso | Resultado |
|---|---|
| Borrador con efectivo ARS 400.000 imputado y eCheq USD 100 × 1.500 | Cada medio dice «Impacta al confirmar»; ya no aparece «pendiente» |
| «Confirmar y numerar» desde el detalle | PRU-000001; los dos medios «Acreditado»; ARS imputado 400.000, USD disponible 100 |
| Cuenta corriente del cliente | ARS 600.000 a cobrar, USD 100 a favor, saldo total ARS 450.000 |
| Listado de recibos | Totales por moneda; fila con «Efectivo + eCheq» y equivalente ARS 550.000 |
| «Confirmar recibo» desde el formulario (efectivo ARS 1.000) | Confirma y numera directo (PRU-000002), ya no deja un borrador |
| Anular los dos recibos | Cobros y eCheq `Anulado`, contraasientos, el documento recupera su saldo |
| Anular el saldo inicial | Cliente en cero; libro con debe = haber = ARS 1.551.000 |
| Móvil (375 px) | Detalle, listado (en tarjetas), cuenta corriente y formulario se leen sin desborde |

Arreglos que salieron de la revisión (en este PR):

- La fila «Desde / Hasta» del listado se cortaba en 375 px: ahora se acomoda en dos renglones.
- El aviso al confirmar desde el formulario decía «acreditados según corresponda», resto de la
  política anterior: ahora dice que los cobros ya reducen la deuda.

Observaciones ajenas a este PR (de #588), para un arreglo aparte:

- El concepto del movimiento del libro se guarda con el formato técnico: «Cobro ARS 400000.00».
- Un documento anulado sigue mostrando la etiqueta «Pendiente de cobro» (`DocumentBalance`).

Los datos de prueba quedaron anulados, no borrados: los dos recibos y el saldo inicial de
prueba se conservan con su motivo.

## 7. Pendiente

- PR #587 cerrado como reemplazado por #619.
- Reapuntar staging a `main` después del merge de #619.
