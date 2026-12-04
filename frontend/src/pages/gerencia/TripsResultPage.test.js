import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsResultPage from './TripsResultPage.vue'

const data = (overrides = {}) => ({
  filters: { from: '2026-12-01', to: '2026-12-31', branchId: null, equipmentId: null, driverId: null, customerId: null, sort: 'margen_desc', includeParts: true, branchName: null },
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
    maintenance: {
      orders: 2, orders_with_amount: 1, orders_without_amount: 1, orders_without_conversion: 0,
      orders_without_parts_breakdown: 0, cost: 100, cost_including_parts: 100, parts_identified: 20,
      preventive_cost: 60, corrective_cost: 40, other_origin_cost: 0,
      has_valued_cost: true, all_without_amount: false, is_partial: true, included_parts: true, reasons: [],
    },
    margin_after_maintenance: 650,
    margin_after_maintenance_pct: 65,
    maintenance_applied: true,
    maintenance_informational: false,
  },
  maintenance: {
    include_parts: true,
    attribution_blocked: false,
    attribution_message: null,
    zero_ambiguity: 'El cierre de OT guarda 0 cuando no se informa el costo.',
    overlap_warning: 'No existe un vínculo verificable entre los gastos de viaje y las OT.',
    missing_amount_total: 1,
    missing_conversion_total: 0,
    missing_parts_total: 0,
    maintenance_only_equipment: 0,
    equipment_with_maintenance: 1,
    can_open_orders: true,
    links: {
      missing_amount: '/gerencial/viajes/ordenes-sin-monto?motivo=sin_monto',
      missing_conversion: '/gerencial/viajes/ordenes-sin-monto?motivo=sin_conversion',
      missing_parts: '/gerencial/viajes/ordenes-sin-monto?motivo=sin_desglose',
    },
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
  equipment: [{
    key: 'equipment:20', equipment_id: 20, label: 'AA111AA', has_trips: true,
    trips: 2, trips_with_result: 1, revenue: 1000, operating_cost: 250, margin: 750, margin_pct: 75,
    margin_after_maintenance: 650, margin_after_maintenance_pct: 65, maintenance_informational: false,
    maintenance: {
      orders: 2, orders_with_amount: 1, orders_without_amount: 1, orders_without_conversion: 0,
      orders_without_parts_breakdown: 0, cost: 100, cost_including_parts: 100, parts_identified: 20,
      preventive_cost: 60, corrective_cost: 40, other_origin_cost: 0,
      has_valued_cost: true, all_without_amount: false, is_partial: true, included_parts: true, reasons: [],
    },
    links: {
      missing_amount: '/gerencial/viajes/ordenes-sin-monto?motivo=sin_monto&equipo=20',
      missing_conversion: '/gerencial/viajes/ordenes-sin-monto?motivo=sin_conversion&equipo=20',
      missing_parts: '/gerencial/viajes/ordenes-sin-monto?motivo=sin_desglose&equipo=20',
    },
  }],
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
    expect(wrapper.text()).toContain('Resultado por camión')
    expect(wrapper.text()).toContain('Margen después de mantenimiento')
    expect(wrapper.text()).toContain('Del margen de viajes al margen después de mantenimiento')
    expect(wrapper.text()).toContain('OT sin monto / revisar')
    expect(wrapper.text()).toContain('1 revisar')
  })

  it('no inventa margen cuando el viaje no tiene resultado', () => {
    const wrapper = mountPage()
    const rows = wrapper.findAll('section[aria-labelledby="trips-detail"] tbody tr')

    expect(rows[1].text()).toContain('Facturación incompleta')
    expect(rows[1].text()).toContain('Sin datos')
  })

  it('avisa por combustible sin precio y por los viajes sin resultado', () => {
    const wrapper = mountPage()

    expect(wrapper.text()).toContain('Combustible sin precio')
    expect(wrapper.text()).toContain('Calidad de los datos')
    expect(wrapper.text()).toContain('Facturación incompleta: 1')
  })

  it('muestra el costo de mantenimiento y los repuestos identificados en la tarjeta', () => {
    const wrapper = mountPage()
    const card = wrapper.get('[data-testid="card-maintenance"]')

    expect(card.text()).toMatch(/\$\s*100/)
    expect(card.text()).toMatch(/\$\s*20 en repuestos identificados/)
    expect(card.text()).toContain('con repuestos incluidos')
  })

  it('al excluir repuestos muestra el costo sin repuestos en la tarjeta', () => {
    const base = data()
    const wrapper = mountPage({
      filters: { ...base.filters, includeParts: false },
      summary: { ...base.summary, maintenance: { ...base.summary.maintenance, cost: 80 } },
      maintenance: { ...base.maintenance, include_parts: false },
    })
    const card = wrapper.get('[data-testid="card-maintenance"]')

    expect(card.text()).toMatch(/\$\s*80/)
    expect(card.text()).toContain('sin repuestos')
  })

  it('muestra el estado vacío cuando no hay viajes cerrados ni mantenimiento', () => {
    const wrapper = mountPage({
      trips: [],
      monthly: [],
      branches: [],
      equipment: [],
      maintenance: { ...data().maintenance, equipment_with_maintenance: 0, missing_amount_total: 0 },
      summary: { ...data().summary, trips: 0, trips_with_result: 0, trips_without_result: 0, revenue: null, operating_cost: null, margin: null, margin_pct: null, maintenance: null, margin_after_maintenance: null },
      quality: { rows: [], without_result: 0, with_warnings: 0 },
      pagination: { page: 1, perPage: 25, total: 0, pages: 1 },
    })

    expect(wrapper.text()).toContain('No hay viajes cerrados ni OT finalizadas en el período')
  })

  it('en una vista por cliente no descuenta el mantenimiento del margen filtrado', () => {
    const base = data()
    const wrapper = mountPage({
      filters: { ...base.filters, customerId: 1 },
      maintenance: { ...base.maintenance, attribution_blocked: true, attribution_message: 'El mantenimiento es del camión, no del subconjunto de viajes filtrado.' },
      summary: { ...base.summary, margin_after_maintenance: null, maintenance_informational: true },
      equipment: [{ ...base.equipment[0], margin_after_maintenance: null, maintenance_informational: true }],
    })

    expect(wrapper.text()).toContain('No atribuible')
    expect(wrapper.text()).toContain('El mantenimiento es del camión')
  })

  it('incluye un camión con mantenimiento y sin viajes', () => {
    const base = data()
    const wrapper = mountPage({
      equipment: [...base.equipment, {
        key: 'equipment:21', equipment_id: 21, label: 'BB222BB', has_trips: false,
        trips: 0, trips_with_result: 0, revenue: null, operating_cost: null, margin: null, margin_pct: null,
        margin_after_maintenance: null, maintenance_informational: false,
        maintenance: { ...base.equipment[0].maintenance, orders: 1, orders_with_amount: 1, orders_without_amount: 0, cost: 500 },
        links: { missing_amount: '/gerencial/viajes/ordenes-sin-monto?equipo=21' },
      }],
    })

    expect(wrapper.text()).toContain('BB222BB')
    expect(wrapper.text()).toContain('Solo mantenimiento en el período')
    expect(wrapper.text()).toContain('500')
  })
})
