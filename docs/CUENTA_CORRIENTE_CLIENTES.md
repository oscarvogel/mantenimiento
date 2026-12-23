# Cuenta corriente de clientes en ARS — etapa 1 (#530)

**Fecha:** 17/11/2026 · **Contexto:** `CustomerAccounts` (Domain / Application / Infrastructure).

## Decisiones confirmadas con Oscar (17/11/2026)

- La deuda se genera **por tramo** (cada tramo tiene su cliente y su flete).
- **Memo autorizado:** lo carga Administración y al cargarlo queda autorizado.
- **Factura emitida:** se registra a mano (tipo, punto de venta y número, fecha) mientras no
  haya emisión electrónica (D1, ARCA).
- **Saldo inicial por cliente:** a cobrar o a favor, con fecha y referencia. Uno vigente por cliente.

## Reglas implementadas

1. Cerrar un viaje **no** genera deuda. El tramo queda en *Cierre comercial → Pendientes*.
2. Formalizar el tramo (memo, factura o cierre comercial aprobado) genera **un único Debe en ARS**
   con la cotización de la fecha del documento, congelada con su fuente (`MANUAL`,
   `CATALOGO_EMPRESA` o `PESOS`). La estimación del viaje queda guardada aparte, sin reescribirse.
3. El cierre comercial aprobado emite una liquidación interna no fiscal `LI-000123`.
4. *No cobrable* cierra el tramo sin deuda, con motivo. Se puede reabrir con motivo.
5. Corregir = **anular con contraasiento** (fecha del día) y volver a formalizar. Nada se edita ni se borra.
6. El saldo se deriva del libro (`cliente_cc_movimientos`, solo inserciones); cada asiento tiene
   una clave única por empresa (idempotencia). `clave_vigente` impide dos cargos vigentes por tramo.
7. Cada alta, anulación, no cobrable y reapertura queda en `auditoria` (`cliente_cc.*`).

## Tablas y permisos

- `cliente_cc_cargos`, `cliente_cc_movimientos`, `cliente_cc_tramos_no_cobrables`
  (migración `2026-11-18-090000_CreateCustomerAccounts`, aditiva; `down()` se niega con datos).
- `clientes.cc.ver`: Administrador y roles con `viajes.economico.ver` (Gerencial).
- `clientes.cc.formalizar`: Administrador.

## Pantallas

- `viajes/cierre-comercial`: Pendientes / Sin cliente / Formalizados / No cobrables.
- `clientes/cuenta-corriente`: saldo único ARS por cliente.
- `clientes/cuenta-corriente/{id}`: estado de cuenta con saldo acumulado, saldo inicial y anulación.

## Deuda prevista (#589, 02/12/2026)

Decisiones de Oscar (02/12/2026):

- **El saldo del cliente incluye lo cargado en los viajes:** saldo = formalizado (el libro) +
  previsto. Cambiar el flete de un tramo cambia el saldo. Siempre se muestra el desglose.
- La deuda prevista **no entra al libro**: así no hay asientos ni contraasientos por cada
  edición del viaje. El libro sigue teniendo solo hechos definitivos y la deuda exigible nace,
  como hasta ahora, al formalizar el tramo (memo, factura o cierre interno).
- **No se imputan cobros a la deuda prevista.** Un cobro anticipado queda como saldo a favor en
  su moneda, **descuenta del saldo total** y se imputa cuando el tramo se formaliza.
- **Política única para todos los clientes:** el previsto nace cuando el tramo tiene cliente y
  flete de facturación. No hay configuración por cliente.
- **Excepción por viaje:** con motivo, la autoriza quien tiene `clientes.cc.formalizar`. El
  viaje exceptuado no prevé deuda; levantar la excepción la vuelve a calcular.

Reglas implementadas:

1. Un tramo con cliente y flete prevé deuda en su moneda original, con la cotización del viaje.
   Sin cotización en otra moneda se guarda el importe y no se inventa el equivalente en pesos.
2. Un tramo con cliente y sin flete queda **sin valorizar**: no prevé deuda y se lista aparte.
3. Cambiar cliente, moneda, flete o cotización **reemplaza** el previsto: la versión anterior
   queda `REEMPLAZADO` y la nueva la referencia (`reemplaza_id`). Repetir el aviso sin cambios
   no hace nada.
4. Se **cancela** con su motivo al anular el tramo, cancelar el viaje, quitar cliente o flete,
   cerrar como no cobrable o exceptuar el viaje.
5. **Formalizar no duplica:** el previsto pasa a `FORMALIZADO` y guarda el cargo definitivo. La
   diferencia entre previsto y definitivo (en la moneda y en pesos) queda en la auditoría.
   Anular el cargo o reabrir un no cobrable vuelve a prever la deuda con los datos actuales.
6. Un previsto vigente por tramo, garantizado por `clave_vigente` única por empresa.
7. Todo queda en `auditoria` (`cliente_cc.previsto_*`).
8. **No se generan previstos de viajes ya cargados.** Un tramo existente empieza a prever deuda
   la próxima vez que se edita.

Pantallas: en el listado, «Saldo total» (con el desglose formalizado/previsto), las columnas por
moneda con lo previsto incluido y la valorización actual sobre el saldo total. En el estado de
cuenta, las tarjetas por moneda y el saldo total con su desglose; los tramos previstos van en la
tabla de documentos marcados como «Previsto · A formalizar». Si un previsto en otra moneda no
tiene cotización, el saldo total en pesos se informa como no disponible. El cálculo está en
`CustomerBalanceTotals`.

Tablas: `cliente_cc_previstos` y `cliente_cc_previstos_excepciones` (migración
`2026-12-02-100000_CreateCustomerLegForecasts`, aditiva; `down()` se niega con datos).

Diferencia con `docs/INTEGRACION_588_589_536.md` §6: ese plan suponía el previsto como un cargo
`PREVISTA` en `cliente_cc_cargos` con asiento en el libro y ajuste al formalizar. Con la decisión
de no asentarlo, el previsto vive en su propia tabla y ninguna consulta de documentos, saldos o
imputaciones lo ve. La constante `CustomerCharge::PREVISTA` queda sin uso.

## Formalización con factura electrónica vinculada (#662, 23/12/2026)

- Si un tramo de la cola de cierre comercial está vinculado en `comprobantes_venta_viajes`
  a un comprobante `AUTORIZADO`, no anulado y con número, la cola ofrece «Formalizar con
  factura electrónica» y prellena el formulario existente. El operador confirma; no hay
  formalización automática.
- Solo se ofrecen los tipos `FACTURA_A` (1), `FACTURA_B` (6), `FACTURA_C` (11) y `FACTURA_E`
  (19). La moneda del comprobante se mapea `PES -> ARS`, `DOL -> USD`, `EUR -> EUR`; si el
  tipo o la moneda no se pueden mapear, o falta número, el tramo sigue por el circuito manual.
- El importe sugerido es la **parte proporcional del total de la factura (con IVA)** según el
  neto facturado de cada tramo: `round(imp_total * importe_facturado_tramo /
  suma_importe_facturado_del_comprobante, 2)`. Con un solo tramo coincide con `imp_total`.
  El operador puede editarlo antes de confirmar. Para monedas distintas de ARS se usa la
  `cotizacion` del comprobante (obligatoria y mayor que cero).
- El navegador envía `comprobante_id` junto con los datos del documento. El servidor revalida
  dentro de la transacción que el vínculo siga autorizado y que modalidad, tipo, número, fecha,
  moneda y cotización coincidan con el comprobante; si no, rechaza con `DomainException` y no
  crea el cargo. El importe queda libre porque lo confirma el operador.
- Contrato de lectura: `LegAuthorizedInvoiceLookup` (Cuenta corriente ← Facturación, solo
  lectura), adaptador `CodeIgniterLegAuthorizedInvoiceLookup`. El mapeo compartido vive en
  `AuthorizedInvoiceMapping`. Sin cambios de esquema ni de los permisos de #530.
- Los tramos sin vínculo mantienen exactamente el circuito manual de siempre. Esta tarea no
  agrega capacidades al agente.

## Fuera de esta etapa

- Cobros, recibos y cheques: implementados en la etapa 2 (#536), ver
  `docs/RECIBOS_COBRANZAS_CLIENTES.md`. La cartera completa de cheques (#537) y la
  tesorería (#538) siguen fuera.
- Un documento que agrupe varios tramos con vínculo N:M (hoy cada tramo lleva su referencia).
- Modalidad tentativa al planificar el viaje; PDF/Excel del estado de cuenta; reporte estimado vs. definitivo.
- País y moneda habitual del cliente, CNPJ/CPF.
