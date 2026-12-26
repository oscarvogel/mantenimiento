import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import TripCompanyResultPage from './TripCompanyResultPage.vue'

const baseLeg = (overrides = {}) => ({
  id: 1,
  orden: 1,
  origen: 'Rosario',
  destino: 'Córdoba',
  cliente: 'Cliente Sur',
  moneda: 'ARS',
  cotizacion: 1,
  flete_facturacion: 1000000,
  flete_facturacion_ars: 1000000,
  moneda_liquidacion: 'ARS',
  cotizacion_liquidacion: 1,
  flete_liquidacion: 800000,
  flete_liquidacion_ars: 800000,
  modo_liquidacion: 'MONTO_ACORDADO',
  modo_liquidacion_label: 'Monto acordado',
  commission_ars: 112000,
  assigned_costs_ars: 200000,
  margin_ars: 688000,
  margin_pct: 68.8,
  ...overrides,
})

const baseData = (legs = [baseLeg()]) => ({
  trip: { id: 55, numero: 42, estado: 'FINALIZADO', estado_label: 'Finalizado' },
  draft: false,
  totals: {
    has_legs: true,
    invoice_ars: 1000000,
    operating_cost_ars: 362000,
    margin_ars: 638000,
    margin_pct: 63.8,
    commission_ars: 112000,
    other_earnings_ars: 0,
    fuel_amount_ars: 200000,
    expense_amount_ars: 50000,
    assigned_costs_ars: 200000,
    unassigned_costs_ars: 50000,
    legs_without_amounts: [],
    fuel_without_price: 0,
  },
  legs,
  kpis: { km: 1000, tons: 30, invoice_per_km: 1000, cost_per_km: 362, fuel_cost_per_km: 200, margin_per_km: 638 },
  links: { back: '/viajes/operativos/55', summaryPdf: null },
})

describe('TripCompanyResultPage · margen por tramo', () => {
  it('en ARS muestra un solo importe y encabezados sin (ARS) fijo', () => {
    const wrapper = mount(TripCompanyResultPage, { props: { data: baseData() } })

    const headers = wrapper.find('[data-testid="company-result-legs"] thead').text()
    expect(headers).toContain('Flete facturación')
    expect(headers).toContain('Flete liquidación')
    expect(headers).not.toContain('(ARS)')

    expect(wrapper.find('[data-testid="company-leg-invoice-primary"]').text()).toBe('ARS $ 1.000.000,00')
    expect(wrapper.find('[data-testid="company-leg-invoice-ars"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="company-leg-liquidation-primary"]').text()).toBe('ARS $ 800.000,00')
    expect(wrapper.find('[data-testid="company-leg-liquidation-ars"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="company-leg-basis-mode"]').text()).toBe('Monto acordado')
  })

  it('en BRL/USD muestra original con código y debajo el equivalente en ARS', () => {
    const wrapper = mount(TripCompanyResultPage, {
      props: {
        data: baseData([baseLeg({
          moneda: 'BRL',
          cotizacion: 290,
          flete_facturacion: 4970,
          flete_facturacion_ars: 1441300,
          moneda_liquidacion: 'USD',
          cotizacion_liquidacion: 1250,
          flete_liquidacion: 640,
          flete_liquidacion_ars: 800000,
        })]),
      },
    })

    expect(wrapper.find('[data-testid="company-leg-invoice-primary"]').text()).toBe('BRL 4.970,00')
    expect(wrapper.find('[data-testid="company-leg-invoice-ars"]').text()).toBe('ARS $ 1.441.300,00')
    expect(wrapper.find('[data-testid="company-leg-liquidation-primary"]').text()).toBe('USD 640,00')
    expect(wrapper.find('[data-testid="company-leg-liquidation-ars"]').text()).toBe('ARS $ 800.000,00')
    expect(wrapper.find('[data-testid="company-leg-basis-mode"]').text()).toBe('Monto acordado')
  })
})

describe('TripCompanyResultPage · carga del flete de facturación', () => {
  const editable = (leg = {}, extra = {}) => ({
    ...baseData([baseLeg(leg)]),
    canEditInvoice: true,
    invoiceReasonRequired: true,
    csrf: { name: 'csrf_test_name', hash: 'abc' },
    options: { currencies: [{ code: 'ARS', label: 'Peso' }, { code: 'USD', label: 'Dólar', rate: 1530 }] },
    links: { back: '/v/55', summaryPdf: null, legsBase: '/viajes/operativos/55/tramos/' },
    ...extra,
  })
  const open = async (data) => {
    HTMLDialogElement.prototype.showModal ??= function showModal() { this.open = true }
    const wrapper = mount(TripCompanyResultPage, { props: { data }, attachTo: document.body })
    await wrapper.get('[data-testid="company-leg-invoice-edit-1"]').trigger('click')
    await nextTick()
    return wrapper
  }

  it('carga el flete que faltaba en un viaje cerrado sin pedir motivo', async () => {
    const wrapper = await open(editable({ flete_facturacion: null, flete_facturacion_ars: null }))
    const form = wrapper.get('[data-testid="company-invoice-form"]')
    expect(form.attributes('action')).toBe('/viajes/operativos/55/tramos/1/flete-facturacion')
    expect(form.get('input[name="csrf_test_name"]').element.value).toBe('abc')
    expect(form.text()).toContain('Cargar flete de facturación')
    await form.get('select[name="moneda"]').setValue('USD')
    expect(form.get('input[name="cotizacion"]').element.value).toBe('1530')
    expect(form.find('input[name="motivo_correccion"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('pide motivo para cambiar un flete ya cargado en un viaje cerrado', async () => {
    const wrapper = await open(editable())
    expect(wrapper.get('input[name="motivo_correccion"]').attributes('required')).toBeDefined()
    wrapper.unmount()
  })

  it('no pide motivo con el viaje abierto', async () => {
    const wrapper = await open(editable({}, { invoiceReasonRequired: false }))
    expect(wrapper.find('input[name="motivo_correccion"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('no ofrece editar un tramo con comprobante ni sin permiso', () => {
    for (const data of [editable({ facturacion: { comprobante_id: 7 } }), editable({}, { canEditInvoice: false })]) {
      const wrapper = mount(TripCompanyResultPage, { props: { data } })
      expect(wrapper.find('[data-testid="company-leg-invoice-edit-1"]').exists()).toBe(false)
    }
  })
})
