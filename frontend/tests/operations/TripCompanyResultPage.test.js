import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import TripCompanyResultPage from '../../src/pages/operations/TripCompanyResultPage.vue'
import { resolveOperationPage } from '../../src/pages/operations/index.js'

/** Lo que devuelve GetTripCompanyResult. */
const result = (overrides = {}) => ({
  trip: { id: 42, numero: 7, estado: 'FINALIZADO', estado_label: 'Finalizado', sucursal: 'Argentina', fecha_salida_real: '2026-11-01', fecha_regreso_real: '2026-11-05' },
  draft: false,
  totals: {
    has_legs: true, invoice_ars: 1600000, invoice_complete: true, legs_without_amounts: [],
    commission_ars: 182000, other_earnings_ars: 0, fuel_amount_ars: 320000, expense_amount_ars: 80000,
    assigned_costs_ars: 400000, unassigned_costs_ars: 0, operating_cost_ars: 582000,
    margin_ars: 1018000, margin_pct: 63.6, fuel_without_price: 0,
  },
  legs: [
    { id: 1, orden: 1, origen: 'Rosario', destino: 'Córdoba', cliente: 'Cliente Sur', flete_facturacion_ars: 1000000, flete_liquidacion_ars: 800000, commission_ars: 112000, assigned_costs_ars: 250000, margin_ars: 638000, margin_pct: 63.8 },
    { id: 2, orden: 2, origen: 'Córdoba', destino: 'Rosario', cliente: null, flete_facturacion_ars: 600000, flete_liquidacion_ars: 500000, commission_ars: 70000, assigned_costs_ars: 150000, margin_ars: 380000, margin_pct: 63.3 },
  ],
  kpis: { km: 1200, tons: 30, invoice_per_km: 1333.33, cost_per_km: 485, fuel_cost_per_km: 266.67, margin_per_km: 848.33 },
  links: { back: '/mantenimiento/viajes/operativos/42', summaryPdf: '/mantenimiento/viajes/operativos/42/resumen.pdf' },
  ...overrides,
})

describe('resultado del viaje para la empresa', () => {
  it('está registrada como página del módulo', () => {
    expect(resolveOperationPage('trip-company-result')).toBe(TripCompanyResultPage)
  })

  it('muestra facturación, costo operativo, margen y margen por tramo', () => {
    const wrapper = mount(TripCompanyResultPage, { props: { data: result() } })

    expect(wrapper.text()).toContain('Resultado para la empresa · Viaje #7')
    expect(wrapper.get('[data-testid="company-result-invoice"]').text()).toContain('1.600.000,00')
    expect(wrapper.get('[data-testid="company-result-margin"]').text()).toContain('1.018.000,00')
    expect(wrapper.get('[data-testid="company-result-margin"]').classes()).toContain('text-success-strong')
    expect(wrapper.text()).toContain('63,6 %')
    expect(wrapper.text()).toContain('582.000,00')
    const legs = wrapper.get('[data-testid="company-result-legs"]')
    expect(legs.text()).toContain('Rosario → Córdoba')
    expect(legs.text()).toContain('638.000,00')
    expect(legs.text()).toContain('Cliente Sur')
    expect(wrapper.text()).toContain('1.200 km')
    expect(wrapper.find('[data-testid="company-result-draft"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('ofrece el resumen PDF y vuelve al viaje', () => {
    const wrapper = mount(TripCompanyResultPage, { props: { data: result() } })

    const pdf = wrapper.get('[data-testid="company-result-summary-pdf"]')
    expect(pdf.attributes('href')).toBe('/mantenimiento/viajes/operativos/42/resumen.pdf')
    expect(pdf.text()).toContain('Resumen del viaje (PDF)')
    expect(wrapper.find('a[href="/mantenimiento/viajes/operativos/42"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('marca el viaje en curso como borrador', () => {
    const wrapper = mount(TripCompanyResultPage, {
      props: { data: result({ draft: true, trip: { id: 42, numero: 7, estado: 'EN_CURSO', estado_label: 'En curso' } }) },
    })

    expect(wrapper.get('[data-testid="company-result-draft"]').text()).toContain('los importes pueden cambiar')
    expect(wrapper.get('[data-testid="company-result-summary-pdf"]').text()).toContain('Resumen del viaje (borrador)')
    wrapper.unmount()
  })

  it('no inventa el margen cuando faltan fletes', () => {
    const wrapper = mount(TripCompanyResultPage, {
      props: {
        data: result({
          totals: { has_legs: true, invoice_ars: null, legs_without_amounts: [2], commission_ars: null, operating_cost_ars: null, margin_ars: null, margin_pct: null },
          legs: [],
          kpis: {},
        }),
      },
    })

    expect(wrapper.get('[data-testid="company-result-missing"]').text()).toContain('tramos 2')
    expect(wrapper.get('[data-testid="company-result-margin"]').text()).toBe('Sin datos suficientes')
    expect(wrapper.get('[data-testid="company-result-margin"]').classes()).toContain('text-ink-muted')
    wrapper.unmount()
  })

  it('pinta en rojo un margen negativo', () => {
    const wrapper = mount(TripCompanyResultPage, {
      props: { data: result({ totals: { ...result().totals, margin_ars: -50000, margin_pct: -3.1 } }) },
    })

    expect(wrapper.get('[data-testid="company-result-margin"]').classes()).toContain('text-danger-strong')
    wrapper.unmount()
  })
})

describe('facturación al cliente en el resultado para la empresa', () => {
  const leg = (overrides = {}) => ({ id: 9, orden: 1, origen: 'Rosario', destino: 'Córdoba', cliente: 'Cliente Sur', cliente_facturacion_id: 4, facturacion: null, puede_facturar: true, motivo_bloqueo: null, ...overrides })
  const billing = (legs, overrides = {}) => mount(TripCompanyResultPage, {
    props: {
      data: result({
        legs,
        facturacion: { estado: 'sin_facturar', estado_label: 'Sin facturar', puede_emitir: true },
        links: { back: '/viajes/operativos/42', billingCreate: '/mantenimiento/facturacion/emitir', billingBase: '/mantenimiento/facturacion/' },
        ...overrides,
      }),
    },
  })
  const params = (wrapper, id) => new URL(wrapper.get(`[data-testid="${id}"]`).attributes('href'), 'http://localhost').searchParams

  it('muestra el estado y arma la factura con los tramos de un solo cliente', async () => {
    const wrapper = billing([leg(), leg({ id: 10, orden: 2 }), leg({ id: 11, orden: 3, cliente_facturacion_id: 5 })])

    expect(wrapper.get('[data-testid="billing-state"]').text()).toBe('Sin facturar')
    expect(wrapper.get('[data-testid="billing-create"]').text()).toBe('Facturar 2 tramos')
    expect(params(wrapper, 'billing-create').getAll('tramos[]')).toEqual(['9', '10'])

    await wrapper.get('[data-testid="billing-select-11"]').setValue(true)
    expect(wrapper.get('[data-testid="billing-select-9"]').attributes('disabled')).toBeDefined()
    const query = params(wrapper, 'billing-create')
    expect(query.get('viaje')).toBe('42')
    expect(query.getAll('tramos[]')).toEqual(['11'])
    expect(query.get('volver')).toBe('/viajes/operativos/42/resultado-empresa')
    expect(params(wrapper, 'billing-create-10').getAll('tramos[]')).toEqual(['10'])
    wrapper.unmount()
  })

  it('muestra los comprobantes emitidos y el motivo de los tramos bloqueados', () => {
    const wrapper = billing([
      leg({ puede_facturar: false, facturacion: { comprobante_id: 71, numero_visible: '0001-00000018', estado: 'AUTORIZADO', cae: '74000000000001' } }),
      leg({ id: 10, orden: 2, puede_facturar: false, motivo_bloqueo: 'El tramo no está cerrado.' }),
    ])

    const invoice = wrapper.get('[data-testid="billing-invoice-9"]')
    expect(invoice.text()).toBe('Factura 0001-00000018')
    expect(invoice.attributes('href')).toBe('/mantenimiento/facturacion/71')
    expect(wrapper.get('[data-testid="billing-leg-10"]').text()).toContain('El tramo no está cerrado.')
    expect(wrapper.find('[data-testid="billing-create"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('sin permiso de emitir muestra el estado pero ningún botón', () => {
    const wrapper = billing([leg()], { facturacion: { estado: 'sin_facturar', estado_label: 'Sin facturar', puede_emitir: false } })

    expect(wrapper.get('[data-testid="billing-readonly"]').text()).toContain('no tenés permiso para emitir')
    expect(wrapper.html()).not.toContain('facturacion/emitir')
    expect(wrapper.find('[data-testid="billing-select-9"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
