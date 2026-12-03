import { shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsResultPage from '../../src/pages/gerencia/TripsResultPage.vue'

const baseData = (overrides = {}) => ({
  filters: {
    from: '2026-12-01',
    to: '2026-12-03',
    branchId: null,
    equipmentId: null,
    driverId: null,
    customerId: null,
    sort: 'fecha_desc',
  },
  options: { branches: [], equipment: [], drivers: [], customers: [] },
  summary: {},
  quality: { rows: [], without_result: 0, with_warnings: 0 },
  monthly: [],
  trips: [],
  pagination: { page: 1, pages: 1, total: 0 },
  links: { index: '/gerencial/viajes', portal: '/inicio', history: '/viajes/operativos' },
  ...overrides,
})

describe('TripsResultPage filtros de período', () => {
  it('abre el período cuando no hay viajes cerrados', () => {
    const wrapper = shallowMount(TripsResultPage, { props: { data: baseData() } })

    expect(wrapper.find('details').attributes('open')).toBeDefined()
  })

  it('deja el período colapsado cuando hay viajes', () => {
    const wrapper = shallowMount(TripsResultPage, {
      props: { data: baseData({ pagination: { page: 1, pages: 1, total: 1 } }) },
    })

    expect(wrapper.find('details').attributes('open')).toBeUndefined()
  })

  it('el estado vacío muestra el período consultado y permite cambiarlo', () => {
    const wrapper = shallowMount(TripsResultPage, { props: { data: baseData() } })

    expect(wrapper.text()).toContain('Período consultado')
    expect(wrapper.find('[data-testid="change-period"]').text()).toContain('Cambiar período')
  })
})
