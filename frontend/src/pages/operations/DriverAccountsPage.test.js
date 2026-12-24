import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import DriverAccountsPage from './DriverAccountsPage.vue'

const baseData = (overrides = {}) => ({
  search: '',
  balance: 'todos',
  rows: [
    { id: 1, nombre_completo: 'Ana Alvarez', nombre: 'Ana', apellido: 'Alvarez', documento: '30000001', legajo: 'L1', activo: true, dado_de_baja: false, fecha_baja: null, saldo_ars: 1500, pending_payments_count: 2, open_trips_count: 1, unsettled_count: 3, last_payment_at: '2026-11-10 10:00:00', last_payment_ars: 125 },
    { id: 2, nombre_completo: 'Beto Benitez', nombre: 'Beto', apellido: 'Benitez', documento: null, legajo: null, activo: false, dado_de_baja: true, fecha_baja: '2026-10-01', saldo_ars: -250, pending_payments_count: 0, open_trips_count: 1, unsettled_count: 0, last_payment_at: null, last_payment_ars: null },
    { id: 3, nombre_completo: 'Carla Costa', nombre: 'Carla', apellido: 'Costa', documento: null, legajo: null, activo: true, dado_de_baja: false, fecha_baja: null, saldo_ars: 0, pending_payments_count: 0, open_trips_count: 0, unsettled_count: 0, last_payment_at: null, last_payment_ars: null },
  ],
  totals: { we_owe_ars: 1500, they_owe_ars: 250 },
  pagination: { page: 1, perPage: 25, total: 3, pages: 1, from: 1, to: 3 },
  limited_to_branches: true,
  links: { accounts: '/viajes/cuentas-choferes', tripsBase: '/viajes/operativos' },
  ...overrides,
})

describe('DriverAccountsPage', () => {
  it('dice el saldo con palabras y en importe positivo, y avisa el alcance de sucursales', () => {
    const wrapper = mount(DriverAccountsPage, { props: { data: baseData() } })

    expect(wrapper.get('[data-testid="driver-accounts-scope"]').text()).toBe('Solo incluye los viajes de tus sucursales.')
    const table = wrapper.get('[data-testid="driver-accounts-table"]')
    expect(table.text()).toContain('Le debemos ARS 1.500,00')
    expect(table.text()).toContain('Nos debe ARS 250,00')
    expect(table.text()).toContain('Al día')
    expect(table.text()).toContain('Dado de baja')
    expect(table.text()).not.toContain('-ARS')
    expect(wrapper.get('[data-testid="driver-accounts-we-owe"]').text()).toBe('ARS 1.500,00')
    expect(wrapper.get('[data-testid="driver-accounts-they-owe"]').text()).toBe('ARS 250,00')
    // También hay tarjetas para móvil, sin depender del color.
    expect(wrapper.get('[data-testid="driver-accounts-cards"]').text()).toContain('Le debemos ARS 1.500,00')
  })

  it('muestra el enlace a la cuenta de cada chofer y el estado vacío claro', () => {
    const wrapper = mount(DriverAccountsPage, { props: { data: baseData() } })
    expect(wrapper.find('a[href="/viajes/cuentas-choferes/1"]').exists()).toBe(true)
    expect(wrapper.get('form').attributes('action')).toBe('/viajes/cuentas-choferes')
    expect(wrapper.get('[data-testid="driver-accounts-search"]').attributes('name')).toBe('q')
    expect(wrapper.get('[data-testid="driver-accounts-balance-filter"]').attributes('name')).toBe('saldo')

    const empty = mount(DriverAccountsPage, { props: { data: baseData({ rows: [], totals: { we_owe_ars: 0, they_owe_ars: 0 }, pagination: { page: 1, perPage: 25, total: 0, pages: 1, from: 0, to: 0 } }) } })
    expect(empty.find('[data-testid="driver-accounts-empty"]').exists()).toBe(true)
    expect(empty.text()).toContain('No hay choferes para mostrar')
  })

  it('muestra el total de choferes con cuenta, no solo la página visible', () => {
    const wrapper = mount(DriverAccountsPage, {
      props: {
        data: baseData({
          rows: [baseData().rows[0]],
          pagination: { page: 1, perPage: 25, total: 30, pages: 2, from: 1, to: 25 },
        }),
      },
    })
    const panel = wrapper.findAll('section').find((section) => section.text().includes('Choferes con cuenta'))
    expect(panel.text()).toContain('Choferes con cuenta')
    expect(panel.get('header span').text()).toBe('30')
  })

  it('oculta el aviso de sucursales cuando ve todas', () => {
    const wrapper = mount(DriverAccountsPage, { props: { data: baseData({ limited_to_branches: false }) } })
    expect(wrapper.find('[data-testid="driver-accounts-scope"]').exists()).toBe(false)
  })
})
