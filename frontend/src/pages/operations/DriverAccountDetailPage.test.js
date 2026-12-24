import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import DriverAccountDetailPage from './DriverAccountDetailPage.vue'

const baseData = (overrides = {}) => ({
  driver: { id: 1, nombre: 'Ana', apellido: 'Alvarez', nombre_completo: 'Ana Alvarez', documento: '30000001', legajo: 'L1', activo: true, dado_de_baja: false, fecha_baja: null },
  current_balance_ars: 1500,
  previous_balance_ars: 100,
  final_balance_ars: 1600,
  movements: [
    { fecha: '2026-11-01', viaje_id: 10, viaje_numero: 110, numero_renglon: 1, concepto: 'Comisión', importe_ars: 1000, direccion: 'A_FAVOR', saldo_ars: 1100, trip_url: '/viajes/operativos/10', settlement_url: '/viajes/operativos/10/liquidacion-chofer' },
    { fecha: '2026-11-06', viaje_id: 20, viaje_numero: 120, numero_renglon: 6, concepto: 'Pago', importe_ars: 500, direccion: 'EN_CONTRA', saldo_ars: 600, fecha_pago: '2026-11-06 10:00:00', medio_pago: 'Transferencia', comprobante: 'R-1', trip_url: '/viajes/operativos/20', settlement_url: '/viajes/operativos/20/liquidacion-chofer' },
  ],
  pending_payments: [
    { viaje_id: 10, viaje_numero: 110, estado: 'FINALIZADO', fecha: '2026-11-01', total_ars: 1500, trip_url: '/viajes/operativos/10', settlement_url: '/viajes/operativos/10/liquidacion-chofer' },
  ],
  open_trips: [
    { viaje_id: 30, viaje_numero: 130, estado: 'EN_CURSO', fecha: '2026-11-08', entregado_ars: 400, devuelto_ars: 5, gastado_ars: 10, trip_url: '/viajes/operativos/30', settlement_url: '/viajes/operativos/30/liquidacion-chofer' },
  ],
  unsettled_trips: [
    { viaje_id: 40, viaje_numero: 140, estado: 'FINALIZADO', fecha: '2026-11-09', motivo: 'Falta el porcentaje del chofer', trip_url: '/viajes/operativos/40', settlement_url: '/viajes/operativos/40/liquidacion-chofer' },
  ],
  filters: { from: '2026-11-01', to: '2026-11-30' },
  limited_to_branches: true,
  links: { accounts: '/viajes/cuentas-choferes', tripsBase: '/viajes/operativos' },
  ...overrides,
})

describe('DriverAccountDetailPage', () => {
  it('muestra saldo en palabras, aviso de sucursales, pendientes con enlace y movimientos', () => {
    const wrapper = mount(DriverAccountDetailPage, { props: { data: baseData() } })

    expect(wrapper.get('[data-testid="driver-account-scope"]').text()).toBe('Solo incluye los viajes de tus sucursales.')
    expect(wrapper.get('[data-testid="account-current-balance"]').text()).toBe('Le debemos ARS 1.500,00')
    expect(wrapper.get('[data-testid="account-previous-balance"]').text()).toBe('Le debemos ARS 100,00')
    expect(wrapper.get('[data-testid="account-final-balance"]').text()).toBe('Le debemos ARS 1.600,00')
    expect(wrapper.get('[data-testid="account-pending-panel"]').text()).toContain('Viaje #110')
    expect(wrapper.get('[data-testid="pending-settlement-link"]').attributes('href')).toBe('/viajes/operativos/10/liquidacion-chofer')
    const movements = wrapper.get('[data-testid="account-movements-table"]')
    expect(movements.text()).toContain('Comisión')
    expect(movements.text()).toContain('A favor ARS 1.000,00')
    expect(movements.text()).toContain('En contra ARS 500,00')
    expect(movements.text()).toContain('06/11/2026')
    expect(movements.text()).toContain('Transferencia · Comprobante R-1')
    expect(movements.text()).not.toContain('Pagado el')
    expect(movements.text()).not.toContain('Renglón')
    expect(wrapper.get('[data-testid="account-movements-cards"]').text()).not.toContain('renglón')
    expect(wrapper.get('[data-testid="account-movements-table"]').text()).toContain('Le debemos ARS 1.100,00')
  })

  it('separa viajes abiertos y sin liquidar aclarando que no están en el saldo', () => {
    const wrapper = mount(DriverAccountDetailPage, { props: { data: baseData() } })

    const open = wrapper.get('[data-testid="account-open-trips"]')
    expect(open.text()).toContain('No están en el saldo')
    expect(open.text()).toContain('Viaje #130')
    expect(open.text()).toContain('Entregado ARS 400,00 · Devuelto ARS 5,00 · Gastado ARS 10,00')

    const unsettled = wrapper.get('[data-testid="account-unsettled-trips"]')
    expect(unsettled.text()).toContain('No están en el saldo')
    expect(unsettled.get('[data-testid="unsettled-reason"]').text()).toBe('Falta el porcentaje del chofer')
  })

  it('distingue nos debe y al día con palabras y no con el color', () => {
    const owes = mount(DriverAccountDetailPage, { props: { data: baseData({ current_balance_ars: -250 }) } })
    expect(owes.get('[data-testid="account-current-balance"]').text()).toBe('Nos debe ARS 250,00')
    expect(owes.text()).not.toContain('-ARS')
    const zero = mount(DriverAccountDetailPage, { props: { data: baseData({ current_balance_ars: 0 }) } })
    expect(zero.get('[data-testid="account-current-balance"]').text()).toBe('Al día')
  })

  it('muestra estados vacíos claros y el filtro apunta a la cuenta', () => {
    const wrapper = mount(DriverAccountDetailPage, {
      props: {
        data: baseData({
          movements: [],
          pending_payments: [],
          open_trips: [],
          unsettled_trips: [],
          limited_to_branches: false,
        }),
      },
    })
    expect(wrapper.find('[data-testid="driver-account-scope"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="account-movements-empty"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('No hay liquidaciones pendientes de pago')
    expect(wrapper.text()).toContain('No hay viajes abiertos.')
    expect(wrapper.text()).toContain('No hay viajes sin liquidar.')
    expect(wrapper.get('[data-testid="account-date-filter"]').attributes('action')).toBe('/viajes/cuentas-choferes/1')
  })
})
