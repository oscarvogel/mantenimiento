import { beforeAll, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import TripOperationsDetailPage from './TripOperationsDetailPage.vue'

beforeAll(() => {
  if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
    HTMLDialogElement.prototype.showModal = function showModal() { this.open = true }
    HTMLDialogElement.prototype.close = function close() { this.open = false }
  }
})

const baseLeg = (overrides = {}) => ({
  id: 9,
  orden: 1,
  origen: 'Rosario',
  destino: 'Córdoba',
  cliente: 'Cliente Sur',
  cliente_id: 3,
  localidad_origen_id: 1,
  localidad_destino_id: 2,
  km: 320,
  toneladas: 30,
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
  fecha_inicio: '2026-11-01',
  fecha_fin: '2026-11-05',
  commission_ars: 112000,
  puede_facturar: false,
  facturacion: null,
  ...overrides,
})

const baseData = (overrides = {}) => ({
  csrf: { name: 'csrf_test_name', hash: 'HASH123' },
  trip: {
    id: 55,
    numero: 42,
    estado: 'FINALIZADO',
    estado_label: 'Finalizado',
    sucursal_id: 10,
    sucursal: 'Argentina',
    fecha_salida_planificada: '2026-11-01 00:00:00',
    fecha_regreso_planificada: '2026-11-05 00:00:00',
    fecha_salida_real: '2026-11-01 00:00:00',
    fecha_regreso_real: '2026-11-05 00:00:00',
    km_salida: 145300,
    km_regreso: 145620,
    observaciones: '',
  },
  assignments: [],
  stops: [],
  fuel: [],
  expenses: [],
  cashMovements: [],
  otherEarnings: [],
  logbook: [],
  legs: [baseLeg()],
  cancelled_legs: [],
  totals: {
    fuel_liters: 0,
    fuel_amount_ars: 0,
    expense_amount_ars: 0,
    commission_ars: 112000,
    legs_without_amounts: [],
    fuel_without_price: 0,
  },
  settlement: null,
  settlement_payment: null,
  facturacion: { estado: 'no_facturable', estado_label: 'No facturable', puede_emitir: false },
  consumption: {},
  options: {
    currencies: [
      { code: 'ARS', label: 'Peso argentino' },
      { code: 'BRL', label: 'Real' },
      { code: 'USD', label: 'Dólar' },
    ],
    customers: [{ id: 3, label: 'Cliente Sur', code: 'C3' }],
    localities: [
      { id: 1, label: 'Rosario', name: 'Rosario' },
      { id: 2, label: 'Córdoba', name: 'Córdoba' },
    ],
  },
  links: {
    detail: '/viajes/operativos/55',
    legs: '/viajes/operativos/55/tramos',
    update: '/viajes/operativos/55',
    localities: '/viajes/operativos/localidades',
  },
  canEdit: false,
  canRegisterCosts: false,
  canAddLegs: false,
  canCancelLegs: false,
  canCancel: false,
  canCorrectLegs: false,
  canOperate: true,
  ...overrides,
})

describe('TripOperationsDetailPage · tramos', () => {
  it('muestra el snack de corrección solo para un viaje finalizado con permiso', () => {
    const finalized = mount(TripOperationsDetailPage, {
      props: { data: baseData({ canCorrectLegs: true }) },
    })
    expect(finalized.text()).toContain('Corregir tramo')

    const openTrip = mount(TripOperationsDetailPage, {
      props: {
        data: baseData({
          trip: { ...baseData().trip, estado: 'EN_CURSO', estado_label: 'En curso' },
          canEdit: true,
          canCancelLegs: true,
          canCorrectLegs: false,
        }),
      },
    })
    expect(openTrip.text()).not.toContain('Corregir tramo')

    const cancelled = mount(TripOperationsDetailPage, {
      props: {
        data: baseData({
          trip: { ...baseData().trip, estado: 'CANCELADO', estado_label: 'Cancelado' },
          canCorrectLegs: false,
        }),
      },
    })
    expect(cancelled.text()).not.toContain('Corregir tramo')
  })

  it('abre el modal reutilizado, exige motivo de 5 a 255 caracteres y envía el campo correcto', async () => {
    const wrapper = mount(TripOperationsDetailPage, {
      props: { data: baseData({ canCorrectLegs: true }) },
      attachTo: document.body,
    })

    const button = wrapper.findAll('button').find((item) => item.text().trim() === 'Corregir tramo')
    await button.trigger('click')
    await nextTick()

    const form = wrapper.find('dialog form')
    expect(form.exists()).toBe(true)
    expect(form.attributes('action')).toBe('/viajes/operativos/55/tramos/9/corregir')
    expect(wrapper.find('input[name="motivo_correccion"]').exists()).toBe(true)
    expect(wrapper.find('input[name="motivo_correccion"]').attributes('required')).toBeDefined()
    expect(wrapper.find('input[name="motivo_correccion"]').attributes('minlength')).toBe('5')
    expect(wrapper.find('input[name="motivo_correccion"]').attributes('maxlength')).toBe('255')

    await form.trigger('submit')
    await nextTick()
    expect(wrapper.find('[data-testid="leg-correction-error"]').text()).toContain('Indicá el motivo')

    await wrapper.find('input[name="motivo_correccion"]').setValue('abc')
    await form.trigger('submit')
    await nextTick()
    expect(wrapper.find('[data-testid="leg-correction-error"]').text()).toContain('al menos 5')

    await wrapper.find('input[name="motivo_correccion"]').setValue('Error en la moneda del flete')
    await form.trigger('submit')
    await nextTick()
    expect(wrapper.find('[data-testid="leg-correction-error"]').exists()).toBe(false)
    expect(wrapper.find('input[name="motivo_correccion"]').element.value).toBe('Error en la moneda del flete')
    wrapper.unmount()
  })

  it('en ARS muestra un solo importe, sin encabezados fijos (ARS) y conserva el modo de liquidación', () => {
    const wrapper = mount(TripOperationsDetailPage, {
      props: { data: baseData({ canCorrectLegs: true }) },
    })

    const headers = wrapper.find('[data-testid="trip-legs-table"] thead').text()
    expect(headers).toContain('Flete facturación')
    expect(headers).toContain('Flete liquidación')
    expect(headers).not.toContain('(ARS)')

    expect(wrapper.find('[data-testid="leg-invoice-primary"]').text()).toBe('ARS $ 1.000.000,00')
    expect(wrapper.find('[data-testid="leg-invoice-ars"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="leg-liquidation-primary"]').text()).toBe('ARS $ 800.000,00')
    expect(wrapper.find('[data-testid="leg-liquidation-ars"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="leg-basis-mode"]').text()).toBe('Monto acordado')
  })

  it('en moneda extranjera muestra el original con su código y debajo el equivalente en ARS', () => {
    const data = baseData({
      canCorrectLegs: true,
      legs: [baseLeg({
        moneda: 'BRL',
        cotizacion: 290,
        flete_facturacion: 4970,
        flete_facturacion_ars: 1441300,
        moneda_liquidacion: 'USD',
        cotizacion_liquidacion: 1250,
        flete_liquidacion: 640,
        flete_liquidacion_ars: 800000,
        modo_liquidacion_label: 'Monto acordado',
      })],
    })
    const wrapper = mount(TripOperationsDetailPage, { props: { data } })

    expect(wrapper.find('[data-testid="leg-invoice-primary"]').text()).toBe('BRL 4.970,00')
    expect(wrapper.find('[data-testid="leg-invoice-ars"]').text()).toBe('ARS $ 1.441.300,00')
    expect(wrapper.find('[data-testid="leg-liquidation-primary"]').text()).toBe('USD 640,00')
    expect(wrapper.find('[data-testid="leg-liquidation-ars"]').text()).toBe('ARS $ 800.000,00')
    expect(wrapper.find('[data-testid="leg-basis-mode"]').text()).toBe('Monto acordado')
  })
})

describe('TripOperationsDetailPage · pago de liquidación desde el listado', () => {
  const settlementData = (overrides = {}) => baseData({
    settlement: {
      driver: 'Juan Pérez',
      commission_ars: 112000,
      other_earnings_ars: 0,
      driver_expenses_ars: 0,
      cash_expenses_ars: 0,
      advances_ars: 0,
      returns_ars: 0,
      account_balance_ars: 0,
      total_ars: 112000,
    },
    links: { ...baseData().links, markSettlementPaid: '/viajes/operativos/55/liquidacion/pagar' },
    ...overrides,
  })

  const paymentModal = () => document.querySelector('[data-testid="trip-settlement-payment-modal"]')

  it('abre el modal de pago con pagar-liquidacion=1 cuando el usuario puede marcarlo y limpia el parámetro', async () => {
    window.history.replaceState({}, '', '/viajes/operativos/55?pagar-liquidacion=1&volver=/viajes/operativos%3Fpagina%3D2')
    const wrapper = mount(TripOperationsDetailPage, {
      props: { data: settlementData({ canMarkSettlementPaid: true }) },
      attachTo: document.body,
    })
    await nextTick()

    expect(paymentModal()).not.toBeNull()
    expect(paymentModal().textContent).toContain('Total a pagar')

    const params = new URLSearchParams(window.location.search)
    expect(params.has('pagar-liquidacion')).toBe(false)
    expect(params.get('volver')).toBe('/viajes/operativos?pagina=2')

    wrapper.unmount()
    window.history.replaceState({}, '', '/viajes/operativos/55')
  })

  it('ignora pagar-liquidacion=1 sin permiso para marcar el pago', async () => {
    window.history.replaceState({}, '', '/viajes/operativos/55?pagar-liquidacion=1&volver=/viajes/operativos%3Fpagina%3D2')
    const wrapper = mount(TripOperationsDetailPage, {
      props: { data: settlementData({ canMarkSettlementPaid: false }) },
      attachTo: document.body,
    })
    await nextTick()

    expect(paymentModal()).toBeNull()
    expect(new URLSearchParams(window.location.search).has('pagar-liquidacion')).toBe(false)

    wrapper.unmount()
    window.history.replaceState({}, '', '/viajes/operativos/55')
  })

  it('sin el parámetro no abre el modal aunque el usuario pueda marcar el pago', async () => {
    window.history.replaceState({}, '', '/viajes/operativos/55')
    const wrapper = mount(TripOperationsDetailPage, {
      props: { data: settlementData({ canMarkSettlementPaid: true }) },
      attachTo: document.body,
    })
    await nextTick()

    expect(paymentModal()).toBeNull()

    wrapper.unmount()
  })
})
