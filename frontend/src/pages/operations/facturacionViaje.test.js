import { describe, expect, it } from 'vitest'
import {
  billingStateLabel,
  clientesDeTramos,
  comprobanteUrl,
  facturaDeViajeUrl,
  puedeSeleccionarAhora,
  puedeSeleccionarTramo,
} from './facturacionViaje.js'

const leg = (overrides = {}) => ({
  id: 11,
  orden: 1,
  cliente_facturacion_id: 10,
  puede_facturar: true,
  facturacion: null,
  motivo_bloqueo: null,
  ...overrides,
})

describe('selección de tramos para facturar', () => {
  it('solo deja elegir tramos facturables sin comprobante', () => {
    expect(puedeSeleccionarTramo(leg())).toBe(true)
    expect(puedeSeleccionarTramo(leg({ puede_facturar: false, motivo_bloqueo: 'El tramo no está cerrado.' }))).toBe(false)
    expect(puedeSeleccionarTramo(leg({ facturacion: { comprobante_id: 42 } }))).toBe(false)
  })

  it('no permite sumar tramos de otro cliente a la misma factura', () => {
    const primero = leg()
    const mismoCliente = leg({ id: 12, cliente_facturacion_id: 10 })
    const otroCliente = leg({ id: 13, cliente_facturacion_id: 17 })

    expect(puedeSeleccionarAhora(primero, [])).toBe(true)
    expect(puedeSeleccionarAhora(mismoCliente, [primero])).toBe(true)
    expect(puedeSeleccionarAhora(otroCliente, [primero])).toBe(false)
    expect(clientesDeTramos([primero, mismoCliente, otroCliente])).toEqual(['10', '17'])
  })

  it('arma la URL del formulario con viaje y un tramo[] por renglón', () => {
    const url = facturaDeViajeUrl('/mantenimiento/facturacion/emitir', 1, [11, 12])
    const params = new URLSearchParams(url.split('?')[1])

    expect(url.startsWith('/mantenimiento/facturacion/emitir?')).toBe(true)
    expect(params.get('viaje')).toBe('1')
    expect(params.getAll('tramos[]')).toEqual(['11', '12'])
  })

  it('conserva el prefijo absoluto de la URL de emisión', () => {
    const url = facturaDeViajeUrl('https://vogel.test/mantenimiento/facturacion/emitir', 3, [7])

    expect(url.startsWith('https://vogel.test/mantenimiento/facturacion/emitir?')).toBe(true)
    expect(url).toContain('viaje=3')
    expect(url).toContain('tramos%5B%5D=7')
  })

  it('traduce los estados de facturación y los enlaces al comprobante', () => {
    expect(billingStateLabel('facturado')).toBe('Facturado')
    expect(billingStateLabel('en_proceso')).toBe('En proceso')
    expect(billingStateLabel('sin_facturar')).toBe('Sin facturar')
    expect(comprobanteUrl('/mantenimiento/facturacion/', 42)).toBe('/mantenimiento/facturacion/42')
  })
})
