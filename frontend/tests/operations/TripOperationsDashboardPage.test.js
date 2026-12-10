import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import TripOperationsDashboardPage from '../../src/pages/operations/TripOperationsDashboardPage.vue'

const data = () => ({
  canOperate: true,
  canSeeEconomics: true,
  links: {
    index: '/mantenimiento/viajes/operativos/dashboard',
    list: '/mantenimiento/viajes/operativos',
    create: '/mantenimiento/viajes/operativos/nuevo',
    history: '/mantenimiento/viajes',
  },
  filters: { from: '2026-10-01', to: '2026-10-31', branchId: 10, status: null, search: null, branchName: 'Argentina' },
  options: {
    branches: [{ id: 10, code: 'AR', name: 'Argentina' }],
    equipment: [{ id: 7, label: 'AA111AA · T01' }, { id: 8, label: 'BB222BB · T02' }],
    customers: [{ id: 3, label: 'Cliente Sur' }],
    drivers: [{ id: 11, label: 'Juan Pérez' }],
  },
  summary: {
    en_curso: 1,
    planificados: 1,
    finalizados: 1,
    cancelados: 1,
    active_total: 2,
    total: 3,
    km: 600,
    km_trips: 1,
    km_coverage: 100,
    liters: 400,
    fuel_trips: 2,
    liters_per_100: 50.5,
    fuel_cost_ars: 400000,
    expenses_ars: 150000,
    billing_ars: 1400000,
  },
  statusBreakdown: [
    { key: 'EN_CURSO', label: 'En curso', value: 1, tone: 'success' },
    { key: 'PLANIFICADO', label: 'Planificado', value: 1, tone: 'info' },
    { key: 'FINALIZADO', label: 'Finalizado', value: 1, tone: 'neutral' },
    { key: 'CANCELADO', label: 'Cancelado', value: 1, tone: 'danger' },
  ],
  monthly: [{ month: '2026-10', trips: 3, km: 600, liters: 400, billing_ars: 1400000 }],
  branches: [{ id: 10, code: 'AR', name: 'Argentina', trips: 3, active: 2, km: 600 }],
  currentTrips: [{
    id: 11,
    numero: 7,
    estado: 'EN_CURSO',
    estado_label: 'En curso',
    sucursal: 'Argentina',
    fecha_salida: '2026-10-01 08:00:00',
    fecha_salida_planificada: '2026-10-01 08:00:00',
    fecha_regreso_planificada: '2026-10-03 18:00:00',
    tractor: 'AA111AA · T01',
    choferes: ['Juan Pérez'],
    origen: 'Rosario',
    destino: 'Córdoba',
    paradas: 2,
    tramos: 2,
    url: '/mantenimiento/viajes/operativos/11',
  }],
})

const closedTrip = (overrides = {}) => ({
  id: 21,
  numero: 21,
  estado: 'FINALIZADO',
  estado_label: 'Finalizado',
  sucursal: 'Argentina',
  fecha_salida: '2026-10-10 08:00:00',
  fecha_salida_planificada: '2026-10-10 08:00:00',
  fecha_regreso_planificada: '2026-10-11 18:00:00',
  fecha_regreso: '2026-10-11 18:00:00',
  tractor: 'AA111AA · T01',
  choferes: ['Juan Pérez'],
  origen: 'Córdoba',
  destino: 'Mendoza',
  paradas: 2,
  tramos: 1,
  url: '/mantenimiento/viajes/operativos/21',
  liquidacion_pagada: true,
  ...overrides,
})

const withClosedTrips = (trips, total, extra = {}) => {
  const payload = data()
  payload.filters = { ...payload.filters, driverId: 11 }
  payload.links = { ...payload.links, driverTrips: '/mantenimiento/viajes/operativos?chofer=11&desde=2026-10-01&hasta=2026-10-31' }
  payload.closedTrips = trips
  payload.closedTripsTotal = total
  return { ...payload, ...extra }
}

describe('tablero de viajes operativos', () => {
  it('muestra los viajes actuales con indicadores y gráficos del período', () => {
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: data() } })

    expect(wrapper.text()).toContain('Tablero de viajes operativos')
    expect(wrapper.text()).toContain('En curso')
    expect(wrapper.text()).toContain('Planificados')
    expect(wrapper.text()).toContain('Km recorridos')
    expect(wrapper.text()).toContain('50,5 L/100 km')
    expect(wrapper.text()).toContain('1.400.000')
    expect(wrapper.text()).toContain('#7')
    expect(wrapper.text()).toContain('Rosario → Córdoba')
    expect(wrapper.text()).toContain('2 tramos · 2 paradas')
    expect(wrapper.text()).toContain('AA111AA · T01')
    expect(wrapper.text()).toContain('Juan Pérez')
    expect(wrapper.text()).toContain('Estado de los viajes')
    expect(wrapper.text()).toContain('Últimos 6 meses con actividad')
    expect(wrapper.text()).toContain('Viajes por sucursal')
    expect(wrapper.text()).toContain('Económico del período')
    expect(wrapper.get('[data-testid="dashboard-bottom-grid"]').classes()).toContain('xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]')
    expect(wrapper.get('form').attributes('method')).toBe('get')
    expect(wrapper.get('a[href="/mantenimiento/viajes/operativos/11"]').text()).toContain('Ver viaje')
    expect(wrapper.findAll('[data-current-trip]')).toHaveLength(1)
    expect(wrapper.findAll('[data-status-row]')).toHaveLength(4)
    expect(wrapper.findAll('[data-month-row]')).toHaveLength(1)
    expect(wrapper.findAll('[data-branch-row]')).toHaveLength(1)
    wrapper.unmount()
  })

  it('muestra el gasoil de cámara fría aparte del consumo del camión', () => {
    const payload = data()
    payload.summary = { ...payload.summary, liters_camara_fria: 100 }
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.text()).toContain('400 L')
    expect(wrapper.text()).toContain('100 L de cámara fría, fuera del consumo')
    expect(wrapper.text()).toContain('50,5 L/100 km')
    wrapper.unmount()
  })

  it('informa que el viaje no tiene recorrido cuando no hay tramos ni paradas', () => {
    const payload = data()
    payload.currentTrips = [{
      ...payload.currentTrips[0],
      origen: null,
      destino: null,
      paradas: 0,
      tramos: 0,
    }]
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.text()).toContain('Sin recorrido')
    expect(wrapper.text()).toContain('Sin tramos')
    expect(wrapper.text()).not.toContain('Sin origen → Sin destino')
    wrapper.unmount()
  })

  it('oculta el económico para usuarios sin permiso de gerencia', () => {
    const payload = data()
    payload.canSeeEconomics = false
    payload.summary = { ...payload.summary, billing_ars: null, fuel_cost_ars: null, expenses_ars: null }
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.text()).toContain('Combustible')
    expect(wrapper.text()).toContain('Litros cargados al camión en el período')
    expect(wrapper.text()).not.toContain('Económico del período')
    expect(wrapper.text()).not.toContain('1.400.000')
    expect(wrapper.text()).not.toContain('Resultado directo')
    expect(wrapper.get('[data-testid="dashboard-bottom-grid"]').classes()).toContain('xl:grid-cols-1')
    wrapper.unmount()
  })

  it('informa sin datos suficientes cuando no hay consumo calculable', () => {
    const payload = data()
    payload.summary = { ...payload.summary, liters_per_100: null }
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.text()).toContain('Sin datos suficientes')
    wrapper.unmount()
  })

  it('muestra el estado vacío y oculta el alta cuando no puede operar', () => {
    const payload = data()
    payload.canOperate = false
    payload.filters = { from: null, to: null, branchId: null, equipmentId: null, customerId: null, driverId: null }
    payload.summary = {
      ...payload.summary,
      en_curso: 0,
      planificados: 0,
      finalizados: 0,
      cancelados: 0,
      active_total: 0,
      total: 0,
    }
    payload.currentTrips = []
    payload.monthly = []
    payload.branches = []
    payload.statusBreakdown = payload.statusBreakdown.map((item) => ({ ...item, value: 0 }))
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.text()).toContain('Todavía no hay viajes operativos')
    expect(wrapper.find('table').exists()).toBe(false)
    expect(wrapper.find('a[href="/mantenimiento/viajes/operativos/nuevo"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('filtra por camión, cliente y chofer con búsqueda y conserva la selección', async () => {
    const payload = data()
    payload.filters = { ...payload.filters, equipmentId: 8, customerId: 3, driverId: null }
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload }, attachTo: document.body })

    expect(wrapper.find('input[type="hidden"][name="camion"]').element.value).toBe('8')
    expect(wrapper.find('input[type="hidden"][name="cliente"]').element.value).toBe('3')
    expect(wrapper.find('input[type="hidden"][name="chofer"]').element.value).toBe('')
    expect(wrapper.find('[data-filter="camion"] input:not([type="hidden"])').element.value).toBe('BB222BB · T02')

    const search = wrapper.find('[data-filter="camion"] input:not([type="hidden"])')
    await search.trigger('focus')
    await search.setValue('aa111')
    const visible = wrapper.findAll('[data-filter="camion"] [role="option"]').map((option) => option.text())
    expect(visible.some((text) => text.includes('AA111AA · T01'))).toBe(true)
    expect(visible.some((text) => text.includes('BB222BB · T02'))).toBe(false)
    expect(wrapper.find('form[data-dashboard-filters]').attributes('action')).toBe('/mantenimiento/viajes/operativos/dashboard')
    wrapper.unmount()
  })

  it('muestra los viajes cerrados del chofer filtrado con el pago de la liquidación', () => {
    window.history.replaceState({}, '', '/viajes/operativos/dashboard?chofer=11&desde=2026-10-01&hasta=2026-10-31')
    const payload = withClosedTrips([
      closedTrip(),
      closedTrip({ id: 20, numero: 20, url: '/mantenimiento/viajes/operativos/20', liquidacion_pagada: false, fecha_regreso: '2026-10-09 18:00:00' }),
    ], 13)
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    const panel = wrapper.get('[data-testid="closed-driver-trips"]')
    expect(panel.text()).toContain('Viajes cerrados de Juan Pérez')
    expect(wrapper.findAll('[data-closed-trip]')).toHaveLength(2)
    expect(panel.text()).toContain('Finalizado')
    expect(panel.text()).toContain('Liquidación pagada')
    expect(panel.text()).toContain('Pendiente de pago')
    expect(panel.text()).toContain('Regreso')
    expect(panel.text()).toContain('11/10/2026')
    expect(panel.text()).toContain('Mostrando los 10 más recientes de 13')

    const numberLink = panel.findAll('a').find((link) => link.text() === '#21')
    const url = new URL(numberLink.attributes('href'), 'http://localhost')
    expect(url.pathname).toBe('/mantenimiento/viajes/operativos/21')
    expect(url.searchParams.get('volver')).toBe('/viajes/operativos/dashboard?chofer=11&desde=2026-10-01&hasta=2026-10-31')

    const all = panel.findAll('a').find((link) => link.text() === 'Ver todos los viajes de este chofer')
    expect(all.attributes('href')).toBe('/mantenimiento/viajes/operativos?chofer=11&desde=2026-10-01&hasta=2026-10-31')
    expect(wrapper.findAll('[data-testid="settlement-paid-badge"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-testid="settlement-pending-badge"]')).toHaveLength(1)
    wrapper.unmount()
  })

  it('oculta el panel de cerrados cuando no hay un chofer filtrado', () => {
    const payload = data()
    payload.closedTrips = [closedTrip()]
    payload.closedTripsTotal = 1
    payload.links = { ...payload.links, driverTrips: null }
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.find('[data-testid="closed-driver-trips"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Viajes cerrados de')
    wrapper.unmount()
  })

  it('enlaza a todos los viajes del chofer también cuando son diez o menos', () => {
    const payload = withClosedTrips([closedTrip()], 1, { filters: { ...data().filters, driverId: 99 } })
    delete payload.links.driverTrips
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    // El chofer 99 no está en las opciones: el título no inventa un nombre.
    expect(wrapper.get('[data-testid="closed-driver-trips"]').text()).toContain('Viajes cerrados del chofer')
    expect(wrapper.text()).not.toContain('Mostrando los 10 más recientes')
    const all = wrapper.findAll('a').find((link) => link.text() === 'Ver todos los viajes de este chofer')
    expect(all.attributes('href')).toBe('/mantenimiento/viajes/operativos?chofer=99&desde=2026-10-01&hasta=2026-10-31')
    wrapper.unmount()
  })

  it('avisa cuando el chofer filtrado no tiene viajes cerrados en el período', () => {
    const payload = withClosedTrips([], 0)
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    const panel = wrapper.get('[data-testid="closed-driver-trips"]')
    expect(panel.text()).toContain('Este chofer todavía no tiene viajes cerrados')
    expect(panel.text()).toContain('en el período filtrado')
    expect(wrapper.findAll('[data-closed-trip]')).toHaveLength(0)
    wrapper.unmount()
  })

  it('avisa que ningún viaje coincide en vez de invitar a cargar el primero', () => {
    const payload = data()
    payload.filters = { ...payload.filters, equipmentId: 8 }
    payload.summary = { ...payload.summary, total: 0, active_total: 0, en_curso: 0, planificados: 0 }
    payload.currentTrips = []
    const wrapper = mount(TripOperationsDashboardPage, { props: { data: payload } })

    expect(wrapper.text()).toContain('Ningún viaje coincide con los filtros')
    expect(wrapper.text()).not.toContain('Todavía no hay viajes operativos')
    expect(wrapper.text()).not.toContain('Registrar el primer viaje')
    expect(wrapper.find('section[aria-label="Indicadores de viajes operativos"]').exists()).toBe(false)
  })
})
