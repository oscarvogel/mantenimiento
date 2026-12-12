/**
 * Reglas de presentación de la facturación desde viajes (H3c).
 *
 * La decisión de negocio vive en el backend: acá solo se traduce para la
 * pantalla, se arma la URL del formulario prellenado y se evita que el
 * operador seleccione tramos de clientes distintos en una misma factura.
 */

export const billingStateLabels = Object.freeze({
  no_facturable: 'No facturable',
  sin_facturar: 'Sin facturar',
  parcial: 'Parcial',
  facturado: 'Facturado',
  en_proceso: 'En proceso',
})

export const billingStateTones = Object.freeze({
  no_facturable: 'bg-surface-muted text-ink-muted',
  sin_facturar: 'bg-warning-subtle text-warning-strong',
  parcial: 'bg-info-subtle text-info-strong',
  facturado: 'bg-success-subtle text-success-strong',
  en_proceso: 'bg-info-subtle text-info-strong',
})

export const billingStateLabel = (estado) => billingStateLabels[estado] ?? (estado || 'Sin dato')

export const billingStateTone = (estado) => billingStateTones[estado] ?? 'bg-surface-muted text-ink-muted'

/** Un tramo se puede elegir si el backend lo habilitó y no tiene comprobante. */
export const puedeSeleccionarTramo = (leg) => Boolean(leg?.puede_facturar) && !leg?.facturacion?.comprobante_id

/** Clientes distintos de los tramos elegidos, sin repetir. */
export const clientesDeTramos = (legs) => {
  const clientes = new Set()
  for (const leg of legs ?? []) {
    const id = leg?.cliente_facturacion_id ?? leg?.cliente_id
    if (id !== null && id !== undefined && id !== '') clientes.add(String(id))
  }

  return [...clientes]
}

/** Mientras haya un cliente elegido, solo se suman tramos de ese cliente. */
export const puedeSeleccionarAhora = (leg, seleccionados) => {
  if (!puedeSeleccionarTramo(leg)) return false
  const clientes = clientesDeTramos(seleccionados)
  if (clientes.length === 0) return true

  return clientes.includes(String(leg?.cliente_facturacion_id ?? leg?.cliente_id))
}

/** URL del formulario de emisión prellenado: un renglón por tramo. */
export const facturaDeViajeUrl = (base, viajeId, tramoIds) => {
  const [prefix, existente] = String(base || '/mantenimiento/facturacion/emitir').split('?')
  const params = new URLSearchParams(existente ?? '')
  params.set('viaje', String(viajeId))
  for (const id of tramoIds ?? []) {
    params.append('tramos[]', String(id))
  }

  return `${prefix}?${params.toString()}`
}

export const comprobanteUrl = (base, comprobanteId) => `${base ?? '/mantenimiento/facturacion/'}${comprobanteId}`
