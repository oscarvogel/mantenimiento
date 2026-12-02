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
