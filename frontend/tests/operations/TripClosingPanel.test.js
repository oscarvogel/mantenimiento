import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import TripClosingPanel from '../../src/pages/operations/components/TripClosingPanel.vue'

if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
  HTMLDialogElement.prototype.showModal = vi.fn(function () { this.open = true })
  HTMLDialogElement.prototype.close = vi.fn(function () { this.open = false })
}

const data = {
  csrf: { name: 'csrf_test_name', hash: 'abc' },
  links: { index: '/mantenimiento/viajes/operativos' },
  returnTo: '/viajes/operativos?estado=FINALIZADO',
}
const returnPath = '/viajes/operativos?estado=FINALIZADO&cierre=42'
const detailHref = '/mantenimiento/viajes/operativos/42?volver=%2Fviajes%2Foperativos'

const accountRow = (overrides = {}) => ({
  tramo_id: 9, viaje_id: 42, numero: 7, orden: 1, origen: 'Rosario', destino: 'Córdoba',
  cliente_id: 4, cliente: 'Grupo Pluma', sucursal: 'Argentina',
  fecha_regreso_real: '2026-11-03 18:00:00', fecha_inicio: '2026-11-01', fecha_fin: '2026-11-03',
  moneda: 'USD', flete_estimado: 2800, cotizacion_estimada: 1530, flete_estimado_ars: 4284000,
  estado_comercial: 'PENDIENTE', estado_comercial_label: 'Pendiente de formalizar',
  cargo: null, comprobante: null, motivo_no_cobrable: null, puede_formalizar: true,
  ...overrides,
})

const leg = (overrides = {}) => ({
  id: 9, orden: 1, origen: 'Rosario', destino: 'Córdoba',
  cliente_id: 4, cliente: 'Grupo Pluma', cliente_facturacion_id: 4,
  moneda: 'USD', cotizacion: 1530, flete_facturacion: 2800, flete_facturacion_ars: 4284000,
  flete_liquidacion_ars: null, fecha_inicio: '2026-11-01', fecha_fin: '2026-11-03',
  facturacion: null, puede_facturar: true, motivo_bloqueo: null,
  cuenta_corriente: accountRow(),
  ...overrides,
})

const summary = (overrides = {}) => ({
  trip: {
    id: 42, numero: 7, estado: 'FINALIZADO', estado_label: 'Finalizado', sucursal: 'Argentina',
    fecha_salida_real: '2026-11-01 08:00:00', fecha_regreso_real: '2026-11-03 18:00:00',
    tractor: 'AA111AA · T01', acoplados: [], choferes: ['Pérez, Juan'],
  },
  legs: [
    leg(),
    leg({
      id: 10, orden: 2, origen: 'Córdoba', destino: 'Mendoza', moneda: 'ARS', cotizacion: 1,
      flete_facturacion: 500000, flete_facturacion_ars: 500000,
      cuenta_corriente: accountRow({
        tramo_id: 10, orden: 2, origen: 'Córdoba', destino: 'Mendoza', moneda: 'ARS',
        flete_estimado: 500000, cotizacion_estimada: 1, flete_estimado_ars: 500000,
      }),
    }),
  ],
  facturacion: { estado: 'sin_facturar', estado_label: 'Sin facturar', puede_emitir: true },
  cuentaCorriente: {
    visible: true, canFormalize: true, canOperateTrips: true,
    modalities: [
      { value: 'MEMO_AUTORIZADO', label: 'Memo autorizado' },
      { value: 'FACTURA_EMITIDA', label: 'Factura emitida' },
      { value: 'CIERRE_COMERCIAL_APROBADO', label: 'Cierre comercial aprobado' },
    ],
    invoiceTypes: ['FACTURA_A', 'FACTURA_B'],
    currencies: ['ARS', 'USD'],
    currentRates: { USD: 1578 },
  },
  settlement: {
    available: true, driver: 'Pérez, Juan', total_ars: 674000, payment: null, paid: false,
    canMarkSettlementPaid: true, canVoidSettlementPayment: false, multiple_drivers: false,
    driver_percentage: 14, legs_without_amounts: [],
  },
  options: { paymentMethods: [{ id: 3, label: 'Transferencia' }] },
  links: {
    legsBase: '/mantenimiento/viajes/cierre-comercial/tramos/',
    markSettlementPaid: '/mantenimiento/viajes/operativos/42/liquidacion/pagar',
    voidSettlementPayment: '/mantenimiento/viajes/operativos/42/liquidacion/revertir',
    billingCreate: '/mantenimiento/facturacion/emitir',
    billingBase: '/mantenimiento/facturacion/',
  },
  ...overrides,
})

const mountPanel = async (payload = summary(), props = {}) => {
  const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => payload })
  vi.stubGlobal('fetch', fetchMock)
  const wrapper = mount(TripClosingPanel, {
    props: { data, tripId: 42, returnPath, detailHref, ...props },
    attachTo: document.body,
  })
  await flushPromises()
  return { wrapper, fetchMock }
}

let mounted = []

afterEach(() => {
  for (const wrapper of mounted) wrapper?.unmount?.()
  mounted = []
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

const track = (wrapper) => { mounted.push(wrapper); return wrapper }

describe('panel Cierre del viaje', () => {
  it('consulta el cierre del viaje y muestra la guía de pendientes', async () => {
    const { wrapper, fetchMock } = await mountPanel()
    track(wrapper)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock.mock.calls[0][0]).toBe('/mantenimiento/viajes/operativos/42/cierre')
    expect(fetchMock.mock.calls[0][1].credentials).toBe('same-origin')

    expect(wrapper.get('#trip-closing-title').text()).toContain('Cierre del viaje #7')
    expect(wrapper.text()).toContain('Rosario → Mendoza')
    expect(wrapper.text()).toContain('AA111AA · T01')
    expect(wrapper.text()).toContain('Pérez, Juan')

    const guide = wrapper.get('[data-testid="closing-pending-guide"]').text()
    expect(guide).toContain('Falta facturar los tramos del viaje.')
    expect(guide).toContain('Falta formalizar tramos en la cuenta corriente del cliente.')
    expect(guide).toContain('Falta marcar como pagada la liquidación del chofer.')

    expect(wrapper.get('[data-testid="closing-billing-state"]').text()).toBe('Sin facturar')
    expect(wrapper.get('[data-testid="closing-settlement-pending"]').text()).toContain('674.000,00')
  })

  it('arma el link de facturación con los tramos del mismo cliente y vuelve al panel', async () => {
    const { wrapper } = await mountPanel()
    track(wrapper)

    await wrapper.get('[data-testid="closing-facturar-tramo-9"]').setValue(true)
    const url = new URL(wrapper.get('[data-testid="closing-facturar-seleccionados"]').attributes('href'), 'http://localhost')
    expect(url.pathname).toBe('/mantenimiento/facturacion/emitir')
    expect(url.searchParams.get('viaje')).toBe('42')
    expect(url.searchParams.getAll('tramos[]')).toEqual(['9'])
    expect(url.searchParams.get('volver')).toBe(returnPath)

    const direct = new URL(wrapper.get('[data-testid="closing-facturar-solo-10"]').attributes('href'), 'http://localhost')
    expect(direct.searchParams.getAll('tramos[]')).toEqual(['10'])
    expect(direct.searchParams.get('volver')).toBe(returnPath)
  })

  it('no permite elegir dos clientes distintos en la misma factura', async () => {
    const payload = summary({
      legs: [
        leg(),
        leg({ id: 10, cliente_id: 5, cliente: 'Otro Cliente', cliente_facturacion_id: 5 }),
      ],
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    await wrapper.get('[data-testid="closing-facturar-tramo-9"]').setValue(true)
    const other = wrapper.get('[data-testid="closing-facturar-tramo-10"]')
    expect(other.attributes('disabled')).toBeDefined()
  })

  it('abre el diálogo de formalización con la factura electrónica sugerida', async () => {
    const payload = summary({
      legs: [leg({
        cuenta_corriente: accountRow({
          comprobante: {
            id: 71, tipo: 'FACTURA_A', punto_venta: 1, numero: 18, numero_documento: '0001-00000018',
            fecha: '2026-12-23', moneda: 'ARS', cotizacion: null,
            importe_neto_tramo: 300000, importe_neto_total: 500000, importe_total: 605000,
            importe_proporcional: true, importe_sugerido: 363000,
          },
        }),
      })],
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    const button = wrapper.get('[data-testid="closing-account-formalize-9"]')
    expect(button.text()).toBe('Formalizar con factura electrónica')
    await button.trigger('click')
    await nextTick()

    const form = wrapper.get('[data-testid="formalize-form"]')
    expect(form.attributes('action')).toBe('/mantenimiento/viajes/cierre-comercial/tramos/9/formalizar')
    expect(form.get('input[name="volver"]').element.value).toBe(returnPath)
    expect(form.get('input[name="importe"]').element.value).toBe('363000')
    expect(form.get('input[name="comprobante_id"]').element.value).toBe('71')
    expect(wrapper.get('[data-testid="formalize-invoice-source"]').text()).toContain('0001-00000018')
  })

  it('marca pagado la liquidación y envía la vuelta al panel', async () => {
    const { wrapper } = await mountPanel()
    track(wrapper)

    await wrapper.get('[data-testid="closing-settlement-pay"]').trigger('click')
    await nextTick()

    expect(document.body.querySelector('[data-testid="trip-settlement-payment-modal"]')).not.toBeNull()
    const form = document.body.querySelector('[data-testid="trip-settlement-payment-modal"] form')
    expect(form.getAttribute('action')).toBe('/mantenimiento/viajes/operativos/42/liquidacion/pagar')
    expect(form.querySelector('input[name="volver"]').value).toBe(returnPath)
  })

  it('con la liquidación pagada muestra el pago y permite revertirlo con vuelta al panel', async () => {
    const payload = summary({
      settlement: {
        available: true, driver: 'Pérez, Juan', total_ars: 674000,
        payment: { id: 9, total_ars: 674000, fecha_pago: '2026-12-03 10:00:00', medio_pago: 'Transferencia', comprobante: 'REC-1', pagado_por_nombre: 'Administración' },
        paid: true, canMarkSettlementPaid: false, canVoidSettlementPayment: true, multiple_drivers: false,
        driver_percentage: 14, legs_without_amounts: [],
      },
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    const banner = wrapper.get('[data-testid="closing-settlement-paid"]').text()
    expect(banner).toContain('Liquidación pagada')
    expect(banner).toContain('REC-1')
    await wrapper.get('[data-testid="closing-settlement-void"]').trigger('click')
    await nextTick()

    const form = document.body.querySelector('[data-testid="trip-settlement-payment-modal"] form')
    expect(form.getAttribute('action')).toBe('/mantenimiento/viajes/operativos/42/liquidacion/revertir')
    expect(form.querySelector('input[name="volver"]').value).toBe(returnPath)
  })

  it('avisa cuando no hay permiso para ver la cuenta corriente y no ofrece formalizar', async () => {
    const payload = summary({
      legs: [leg({ cuenta_corriente: null })],
      cuentaCorriente: { visible: false, canFormalize: false, canOperateTrips: false, modalities: [], invoiceTypes: [], currencies: [], currentRates: {} },
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    expect(wrapper.get('[data-testid="closing-account-forbidden"]').text()).toContain('No tenés permiso para consultar la cuenta corriente')
    expect(wrapper.find('[data-testid="closing-account-formalize-9"]').exists()).toBe(false)
    const guide = wrapper.get('[data-testid="closing-pending-guide"]').text()
    expect(guide).not.toContain('cuenta corriente')
  })

  it('muestra «El viaje está cerrado» cuando no quedan pasos pendientes', async () => {
    const payload = summary({
      legs: [leg({
        id: 9,
        facturacion: { comprobante_id: 71, numero: 18, numero_visible: '0001-00000018', estado: 'AUTORIZADO', cae: '74000000000001' },
        puede_facturar: false,
        cuenta_corriente: accountRow({
          estado_comercial: 'FORMALIZADO', estado_comercial_label: 'Formalizado',
          cargo: { id: 31, modalidad: 'MEMO_AUTORIZADO', modalidad_label: 'Memo autorizado', documento_numero: 'M-77', documento_fecha: '2026-11-10', importe: 2800, moneda: 'USD', cotizacion: 1530, importe_ars: 4284000 },
          puede_formalizar: false,
        }),
      })],
      facturacion: { estado: 'facturado', estado_label: 'Facturado', puede_emitir: true },
      settlement: {
        available: true, driver: 'Pérez, Juan', total_ars: 674000,
        payment: { total_ars: 674000, fecha_pago: '2026-12-03 10:00:00' },
        paid: true, canMarkSettlementPaid: false, canVoidSettlementPayment: false, multiple_drivers: false,
        driver_percentage: 14, legs_without_amounts: [],
      },
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    expect(wrapper.get('[data-testid="closing-pending-guide"]').text()).toContain('El viaje está cerrado')
    expect(wrapper.get('[data-testid="closing-factura-9"]').text()).toContain('Factura 0001-00000018')
    expect(wrapper.get('[data-testid="closing-account-formalized"]').text()).toContain('M-77')
  })

  it('explica por qué la liquidación todavía no se puede calcular', async () => {
    const payload = summary({
      settlement: {
        available: false, driver: null, total_ars: null, payment: null, paid: false,
        canMarkSettlementPaid: false, canVoidSettlementPayment: false, multiple_drivers: true,
        driver_percentage: null, legs_without_amounts: [2, 3],
      },
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    const unavailable = wrapper.get('[data-testid="closing-settlement-unavailable"]').text()
    expect(unavailable).toContain('un solo chofer')
    expect(wrapper.find('[data-testid="closing-settlement-pay"]').exists()).toBe(false)
    const action = wrapper.get('[data-testid="closing-pending-action-liquidacion"]')
    expect(action.text()).toBe('Revisar liquidación')
    expect(action.attributes('href')).toBe(`${detailHref}#viaje-liquidacion`)
  })

  it('la guía lleva directo a facturar los tramos del mismo cliente y vuelve al panel', async () => {
    const { wrapper } = await mountPanel()
    track(wrapper)

    const action = wrapper.get('[data-testid="closing-pending-action-facturacion"]')
    expect(action.element.tagName).toBe('A')
    expect(action.text()).toBe('Facturar 2 tramos')
    const url = new URL(action.attributes('href'), 'http://localhost')
    expect(url.pathname).toBe('/mantenimiento/facturacion/emitir')
    expect(url.searchParams.get('viaje')).toBe('42')
    expect(url.searchParams.getAll('tramos[]')).toEqual(['9', '10'])
    expect(url.searchParams.get('volver')).toBe(returnPath)
  })

  it('la guía factura solo los tramos del primer cliente facturable', async () => {
    const payload = summary({
      legs: [
        leg(),
        leg({ id: 10, orden: 2, cliente_id: 5, cliente: 'Otro Cliente', cliente_facturacion_id: 5 }),
        leg({ id: 11, orden: 3, cliente_id: 5, cliente: 'Otro Cliente', cliente_facturacion_id: 5 }),
      ],
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    const action = wrapper.get('[data-testid="closing-pending-action-facturacion"]')
    expect(action.text()).toBe('Facturar')
    const url = new URL(action.attributes('href'), 'http://localhost')
    expect(url.searchParams.getAll('tramos[]')).toEqual(['9'])
    expect(url.searchParams.get('volver')).toBe(returnPath)
  })

  it('la guía enlaza al comprobante en proceso de ARCA cuando no hay tramos para facturar', async () => {
    const payload = summary({
      legs: [leg({
        facturacion: { comprobante_id: 71, numero_visible: null, estado: 'PENDIENTE' },
        puede_facturar: false,
        cuenta_corriente: accountRow({
          estado_comercial: 'NO_COBRABLE', estado_comercial_label: 'No cobrable', puede_formalizar: false,
        }),
      })],
      facturacion: { estado: 'en_proceso', estado_label: 'En proceso', puede_emitir: true },
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    const action = wrapper.get('[data-testid="closing-pending-action-facturacion"]')
    expect(action.element.tagName).toBe('A')
    expect(action.text()).toBe('Ver comprobante')
    expect(action.attributes('href')).toBe('/mantenimiento/facturacion/71')
  })

  it('la guía formaliza el tramo pendiente directo en el diálogo', async () => {
    const { wrapper } = await mountPanel()
    track(wrapper)

    await wrapper.get('[data-testid="closing-pending-action-cc-pendiente"]').trigger('click')
    await nextTick()

    const form = wrapper.get('[data-testid="formalize-form"]')
    expect(form.attributes('action')).toBe('/mantenimiento/viajes/cierre-comercial/tramos/9/formalizar')
    expect(form.get('input[name="volver"]').element.value).toBe(returnPath)
  })

  it('no ofrece formalizar en la guía sin permiso para el tramo pendiente', async () => {
    const payload = summary({
      legs: [leg({ cuenta_corriente: accountRow({ puede_formalizar: false }) })],
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    expect(wrapper.find('[data-testid="closing-pending-action-cc-pendiente"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="closing-pending-cc-pendiente"]').text())
      .toContain('Falta formalizar tramos en la cuenta corriente del cliente.')
  })

  it('la guía enlaza el tramo sin cliente con la carga del cliente en el viaje', async () => {
    const payload = summary({
      legs: [leg({
        cuenta_corriente: accountRow({
          estado_comercial: 'SIN_CLIENTE', estado_comercial_label: 'Sin cliente', puede_formalizar: false,
        }),
      })],
    })
    const { wrapper } = await mountPanel(payload)
    track(wrapper)

    const action = wrapper.get('[data-testid="closing-pending-action-cc-sin-cliente"]')
    expect(action.element.tagName).toBe('A')
    expect(action.text()).toBe('Cargar cliente')
    expect(action.attributes('href')).toBe(`${detailHref}#viaje-tramos`)
  })

  it('la guía marca pagada la liquidación directo en el modal', async () => {
    const { wrapper } = await mountPanel()
    track(wrapper)

    await wrapper.get('[data-testid="closing-pending-action-liquidacion"]').trigger('click')
    await nextTick()

    const modal = document.body.querySelector('[data-testid="trip-settlement-payment-modal"]')
    expect(modal).not.toBeNull()
    expect(modal.querySelector('form').getAttribute('action')).toBe('/mantenimiento/viajes/operativos/42/liquidacion/pagar')
  })

  it('muestra el error del servidor y reintenta al pedirlo', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: false, json: async () => ({ message: 'No tenés permiso para consultar viajes.' }) })
      .mockResolvedValueOnce({ ok: true, json: async () => summary() })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(TripClosingPanel, {
      props: { data, tripId: 42, returnPath, detailHref },
      attachTo: document.body,
    })
    track(wrapper)
    await flushPromises()

    expect(wrapper.get('[data-testid="closing-error"]').text()).toContain('No tenés permiso para consultar viajes.')
    await wrapper.get('[data-testid="closing-retry"]').trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="closing-pending-guide"]').exists()).toBe(true)
  })
})
