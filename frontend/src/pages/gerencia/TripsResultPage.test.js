import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsResultPage from './TripsResultPage.vue'

const data = (overrides = {}) => ({
  filters: { from: '2026-12-01', to: '2026-12-31', branchId: null, equipmentId: null, driverId: null, customerId: null, sort: 'margen_desc', branchName: null },
  options: {
    branches: [{ id: 10, code: 'C', name: 'Central' }],
    equipment: [{ id: 20, label: 'AA111AA', hint: '' }],
    drivers: [{ id: 3, label: 'Juan Pérez' }],
    customers: [{ id: 1, label: 'Cliente A' }],
  },
  summary: {
    trips: 2,
    trips_with_result: 1,
    trips_without_result: 1,
    revenue: 1000,
    fuel: 100,
    expenses: 50,
    commission: 80,
    other_earnings: 20,
    operating_cost: 250,
    margin: 750,
    margin_pct: 75,
    km: 500,
    liters: 50,
    liters_per_100: 10,
    revenue_per_km: 2,
    cost_per_km: 0.5,
    fuel_per_km: 0.2,
    margin_per_km: 1.5,
    cost_per_liter: 5,
    tonnage: 30,
    fuel_without_price_trips: 1,
    trips_without_km: 0,
  },
  quality: {
    rows: [
      { key: 'COMPLETO', label: 'Completo', count: 1, has_result: true },
      { key: 'SIN_FACTURACION', label: 'Facturación incompleta', count: 1, has_result: false },
    ],
    without_result: 1,
    with_warnings: 1,
  },
  monthly: [{ key: '2026-12', label: '2026-12', trips: 2, trips_with_result: 1, revenue: 1000, operating_cost: 250, margin: 750, margin_pct: 75, revenue_per_km: 2, cost_per_km: 0.5, margin_per_km: 1.5 }],
  branches: [{ key: '10', label: 'Central', trips: 2, trips_with_result: 1, revenue: 1000, margin: 750, margin_pct: 75 }],
  equipment: [{ key: 'AA111AA', label: 'AA111AA', trips: 2, trips_with_result: 1, revenue: 1000, margin: 750, margin_pct: 75 }],
  drivers: [{ key: 'Juan Pérez', label: 'Juan Pérez', trips: 2, trips_with_result: 1, revenue: 1000, margin: 750, margin_pct: 75 }],
  customers: [],
  trips: [
    {
      id: 1, numero: 7, fecha_cierre: '2026-12-01', month: '2026-12', branch_id: 10, branch: 'Central',
      tractor: 'AA111AA', equipment_key: 'AA111AA', equipment: 'AA111AA', driver: 'Juan Pérez', driver_key: 'Juan Pérez',
      customer: 'Cliente A', customer_key: 'Cliente A', route: 'Posadas → Córdoba',
      revenue: 1000, fuel: 100, expenses: 50, commission: 80, other_earnings: 20, operating_cost: 250,
      margin: 750, margin_pct: 75, km: 500, liters: 50, liters_per_100: 10, revenue_per_km: 2,
      cost_per_km: 0.5, fuel_per_km: 0.2, margin_per_km: 1.5, cost_per_liter: 5, tonnage: 30,
      has_result: true, quality: 'COMBUSTIBLE_SIN_PRECIO', quality_label: 'Combustible sin precio',
      fuel_without_price: 2, alerts: ['combustible_sin_precio'], url: '/viajes/operativos/1',
    },
    {
      id: 2, numero: 8, fecha_cierre: '2026-12-02', month: '2026-12', branch_id: 10, branch: 'Central',
      tractor: 'AA111AA', equipment_key: 'AA111AA', equipment: 'AA111AA', driver: 'Juan Pérez', driver_key: 'Juan Pérez',
      customer: 'Cliente B', customer_key: 'Cliente B', route: 'Rosario → Mendoza',
      revenue: null, fuel: 10, expenses: 5, commission: 50, other_earnings: 0, operating_cost: null,
      margin: null, margin_pct: null, km: 400, liters: 5, liters_per_100: null, revenue_per_km: null,
      cost_per_km: null, fuel_per_km: null, margin_per_km: null, cost_per_liter: null, tonnage: null,
      has_result: false, quality: 'SIN_FACTURACION', quality_label: 'Facturación incompleta',
      fuel_without_price: 0, alerts: [], url: '/viajes/operativos/2',
    },
  ],
  pagination: { page: 1, perPage: 25, total: 2, pages: 1 },
  links: { index: '/gerencial/viajes', portal: '/inicio', history: '/viajes/operativos' },
  ...overrides,
})

const mountPage = (overrides = {}) => mount(TripsResultPage, { props: { data: data(overrides) } })

describe('TripsResultPage', () => {
  it('muestra los totales del período y el detalle por viaje', () => {
    const wrapper = mountPage()

    expect(wrapper.text()).toContain('Resultado de viajes')
    expect(wrapper.text()).toContain('1.000')
    expect(wrapper.text()).toContain('750')
    expect(wrapper.text()).toContain('75%')
    expect(wrapper.text()).toContain('Viajes cerrados')
    expect(wrapper.text()).toContain('#7')
    expect(wrapper.text()).toContain('#8')
    expect(wrapper.text()).toContain('Evolución mensual')
    expect(wrapper.text()).toContain('Composición del costo')
    expect(wrapper.text()).toContain('Facturación y costo por km')
    expect(wrapper.text()).toContain('De la facturación al margen')
    expect(wrapper.text()).toContain('Margen por equipo')
    expect(wrapper.text()).toContain('Margen por chofer')
  })

  it('no inventa margen cuando el viaje no tiene resultado', () => {
    const wrapper = mountPage()
    const rows = wrapper.findAll('tbody tr')

    expect(rows[1].text()).toContain('Facturación incompleta')
    expect(rows[1].text()).toContain('Sin datos')
  })

  it('avisa por combustible sin precio y por los viajes sin resultado', () => {
    const wrapper = mountPage()

    expect(wrapper.text()).toContain('Combustible sin precio')
    expect(wrapper.text()).toContain('Calidad de los datos')
    expect(wrapper.text()).toContain('Facturación incompleta: 1')
  })

  it('muestra el estado vacío cuando no hay viajes cerrados', () => {
    const wrapper = mountPage({
      trips: [],
      monthly: [],
      branches: [],
      summary: { ...data().summary, trips: 0, trips_with_result: 0, trips_without_result: 0, revenue: null, operating_cost: null, margin: null, margin_pct: null },
      quality: { rows: [], without_result: 0, with_warnings: 0 },
      pagination: { page: 1, perPage: 25, total: 0, pages: 1 },
    })

    expect(wrapper.text()).toContain('No hay viajes cerrados en el período')
  })
})
