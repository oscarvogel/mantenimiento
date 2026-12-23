/**
 * Cálculo de netos en vivo del formulario de emisión.
 *
 * Replica la regla del dominio (`App\Domain\Facturacion\CalculoDeNetos`):
 * cada renglón se multiplica a cuatro decimales, los importes se acumulan a
 * cuatro decimales y el neto, el IVA por alícuota y el total se redondean una
 * sola vez a dos decimales con half-up. Usa BigInt para no depender del punto
 * flotante. El backend sigue siendo la autoridad: este resultado es solo la
 * vista previa.
 */

const ZERO = 0n

const pow10 = (exponent) => 10n ** BigInt(exponent)

/** Convierte "1.234,5" o "1234.5" a un entero escalado. Null si no es válido. */
export function parseScaled(value, scale) {
  if (value === null || value === undefined) return null

  let raw = String(value).trim().replace(/\s/g, '')
  if (raw === '') return null

  if (raw.includes(',') && raw.includes('.')) {
    raw = raw.lastIndexOf(',') > raw.lastIndexOf('.')
      ? raw.replace(/\./g, '').replace(',', '.')
      : raw.replace(/,/g, '')
  } else {
    raw = raw.replace(',', '.')
  }

  const pattern = scale === 0
    ? /^\d+$/
    : new RegExp(`^\\d+(?:\\.\\d{1,${scale}})?$`)
  if (!pattern.test(raw)) return null

  const [integer, fraction = ''] = raw.split('.')
  return BigInt(integer + fraction.padEnd(scale, '0'))
}

/** Re-escala con redondeo half-up, igual que Decimal::rescale del dominio. */
export function rescale(value, fromScale, toScale) {
  if (fromScale === toScale) return value

  if (toScale > fromScale) {
    return value * pow10(toScale - fromScale)
  }

  const divisor = pow10(fromScale - toScale)
  const quotient = value / divisor
  const remainder = value % divisor

  return remainder * 2n >= divisor ? quotient + 1n : quotient
}

/** Multiplica dos escalados y devuelve el resultado en otra escala. */
export function multiply(a, aScale, b, bScale, resultScale) {
  return rescale(a * b, aScale + bScale, resultScale)
}

/** Formatea un entero escalado con punto decimal a la escala indicada. */
export function formatScaled(value, scale) {
  const scaled = typeof value === 'bigint' ? value : BigInt(value)
  if (scale === 0) return scaled.toString()

  const divisor = pow10(scale)
  const integer = scaled / divisor
  const fraction = scaled % divisor

  return `${integer}.${fraction.toString().padStart(scale, '0')}`
}

/**
 * Multiplica un precio a escala 4 por una cotización a escala 4 y devuelve el
 * resultado a escala 4 con redondeo half-up. Null si algún valor no es un
 * decimal válido.
 */
export function multiplyPriceByRate(price, rate) {
  const priceScaled = parseScaled(price, 4)
  const rateScaled = parseScaled(rate, 4)
  if (priceScaled === null || rateScaled === null) return null

  return formatScaled(multiply(priceScaled, 4, rateScaled, 4, 4), 4)
}

/** Aplica un porcentaje (escala 3) a una base escalada. */
export function percentage(base, baseScale, porcentaje, resultScale) {
  const porcentajeEscalado = parseScaled(porcentaje, 3)
  if (porcentajeEscalado === null) return ZERO

  return rescale(base * porcentajeEscalado, baseScale + 5, resultScale)
}

/**
 * Bonificación del renglón a escala 4 (centavos * 100), igual que
 * `DetalleComprobante::importeCuatroDecimales`. Una bonificación vacía,
 * inválida o negativa se toma como cero en la vista previa; el backend
 * valida y rechaza.
 */
function bonificacionCuatro(line) {
  const raw = line?.bonificacion
  if (raw === null || raw === undefined || String(raw).trim() === '') return ZERO

  const centavos = parseScaled(raw, 2)

  return centavos === null || centavos < ZERO ? ZERO : centavos * 100n
}

/** Importe del renglón a escala 4, neto de bonificación. */
function importeCuatro(line, cantidad, precio) {
  return multiply(cantidad, 4, precio, 4, 4) - bonificacionCuatro(line)
}

/**
 * Calcula neto, IVA y total en centavos.
 *
 * @param {Array<{cantidad:string,precioUnitario:string,alicuotaPorcentaje:string,alicuotaIvaId?:number,bonificacion?:string}>} lines
 * @returns {{neto:bigint, iva:bigint, total:bigint, alicuotas:Array<{clave:string,porcentaje:string,base:bigint,importe:bigint}>}}
 */
export function calculateTotals(lines = []) {
  let netoCuatro = ZERO
  const groups = new Map()

  for (const line of lines) {
    const cantidad = parseScaled(line?.cantidad, 4)
    const precio = parseScaled(line?.precioUnitario, 4)
    const porcentajeEscalado = parseScaled(line?.alicuotaPorcentaje, 3)
    if (cantidad === null || precio === null || porcentajeEscalado === null) continue

    const importeCuatroLinea = importeCuatro(line, cantidad, precio)
    netoCuatro += importeCuatroLinea

    const porcentaje = String(line.alicuotaPorcentaje)
    const clave = `${line?.alicuotaIvaId ?? 'sin-id'}:${porcentaje}`
    const group = groups.get(clave) ?? { clave, porcentaje, baseCuatro: ZERO }
    group.baseCuatro += importeCuatroLinea
    groups.set(clave, group)
  }

  const neto = rescale(netoCuatro, 4, 2)
  let ivaTotal = ZERO
  const alicuotas = []

  for (const group of groups.values()) {
    const ivaCuatro = percentage(group.baseCuatro, 4, group.porcentaje, 4)
    const iva = rescale(ivaCuatro, 4, 2)
    ivaTotal += iva
    alicuotas.push({
      clave: group.clave,
      porcentaje: group.porcentaje,
      base: rescale(group.baseCuatro, 4, 2),
      importe: iva,
    })
  }

  return {
    neto,
    iva: ivaTotal,
    total: neto + ivaTotal,
    alicuotas,
  }
}

/** Importe de un renglón en centavos, con la misma regla del dominio. */
export function lineImporteCents(line) {
  const cantidad = parseScaled(line?.cantidad, 4)
  const precio = parseScaled(line?.precioUnitario, 4)
  if (cantidad === null || precio === null) return ZERO

  return rescale(importeCuatro(line, cantidad, precio), 4, 2)
}

/** Formatea centavos sin pasar por float. */
export function formatCents(cents, currency = 'ARS') {
  const value = typeof cents === 'bigint' ? cents : BigInt(Math.trunc(Number(cents) || 0))
  const integer = (value / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.')
  const fraction = (value % 100n).toString().padStart(2, '0')

  return `${currency} ${integer},${fraction}`
}
