/**
 * Presentación compartida del cierre comercial y del panel de cierre del viaje.
 * La decisión de negocio (importe sugerido, estado comercial, permisos) vive en
 * el backend; acá solo se formatea y se arma el texto para la pantalla.
 */
import * as format from '../../ui/format.js'

export const money = (value, currency = 'ARS') => format.formatMoney(value ?? 0, { currency, cents: true })

export const signedMoney = (value) => `${value > 0 ? '+' : '−'}${money(Math.abs(value))}`

export const rateText = (value) => Number(value ?? 0).toLocaleString('es-AR', { maximumFractionDigits: 6 })

export const invoiceTypeLabel = (type) => String(type ?? '').replace('_', ' ').replace('FACTURA', 'Factura')

/** Estimación del flete de un tramo, tal como se muestra en la cola y en el panel. */
export const estimateLeg = (row) => {
  if (row?.flete_estimado === null || row?.flete_estimado === undefined) return 'Sin flete cargado'
  if ((row.moneda ?? 'ARS') === 'ARS') return money(row.flete_estimado)

  return `${money(row.flete_estimado, row.moneda)} · est. ${money(row.flete_estimado_ars)}`
}
