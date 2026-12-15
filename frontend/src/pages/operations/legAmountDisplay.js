/**
 * Presentación de los dos fletes de un tramo en su moneda original y en ARS.
 *
 * Si el flete está en pesos se muestra un solo importe con el código ARS. Si
 * está en otra moneda se muestra el original con su código y, debajo, el
 * equivalente en ARS. Nunca se muestra un `$` sin moneda explícita.
 */

const AMOUNT_FORMAT = new Intl.NumberFormat('es-AR', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
})

export const formatCurrencyWithCode = (value, currency = 'ARS', empty = 'Sin datos') => {
  if (value === null || value === undefined || value === '') return empty
  const number = Number(value)
  if (!Number.isFinite(number)) return empty
  const code = String(currency || 'ARS').toUpperCase()
  const formatted = AMOUNT_FORMAT.format(number)
  return code === 'ARS' ? `ARS $ ${formatted}` : `${code} ${formatted}`
}

/**
 * Devuelve el importe principal y, si corresponde, el equivalente en ARS.
 * `kind` es `invoice` (flete de facturación) o `liquidation` (flete de liquidación).
 */
export const legAmountDisplay = (leg, kind, empty = 'Sin datos') => {
  const isInvoice = kind === 'invoice'
  const amount = isInvoice ? leg?.flete_facturacion : leg?.flete_liquidacion
  const ars = isInvoice ? leg?.flete_facturacion_ars : leg?.flete_liquidacion_ars
  const currency = String(
    (isInvoice ? leg?.moneda : (leg?.moneda_liquidacion || leg?.moneda)) || 'ARS',
  ).toUpperCase()

  const hasAmount = amount !== null && amount !== undefined && amount !== ''
  const hasArs = ars !== null && ars !== undefined && ars !== ''
  if (!hasAmount && !hasArs) {
    return { primary: empty, secondary: null }
  }

  if (currency === 'ARS') {
    return { primary: formatCurrencyWithCode(hasArs ? ars : amount, 'ARS', empty), secondary: null }
  }

  return {
    primary: formatCurrencyWithCode(amount, currency, empty),
    secondary: formatCurrencyWithCode(ars, 'ARS', empty),
  }
}
