import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsUnitEconomicsChart from './TripsUnitEconomicsChart.vue'
import TripsRevenueToMargin from './TripsRevenueToMargin.vue'

const monthLabel = (key) => `Mes ${key.slice(5)}`

describe('TripsUnitEconomicsChart', () => {
  it('dibuja facturación y costo por km con la brecha del margen', () => {
    const wrapper = mount(TripsUnitEconomicsChart, {
      props: {
        monthLabel,
        rows: [
          { key: '2026-11', revenue_per_km: 2.0, cost_per_km: 1.0 },
          { key: '2026-12', revenue_per_km: 2.5, cost_per_km: 1.2 },
        ],
      },
    })

    expect(wrapper.find('svg').exists()).toBe(true)
    expect(wrapper.findAll('path')).toHaveLength(3)
    expect(wrapper.findAll('circle')).toHaveLength(4)
    expect(wrapper.text()).toContain('Mes 11')
    expect(wrapper.text()).toContain('Mes 12')
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('Facturación y costo por km')
    expect(wrapper.text()).toContain('Brecha = margen por km')
  })

  it('avisa cuando no hay meses con km y resultado', () => {
    const wrapper = mount(TripsUnitEconomicsChart, { props: { rows: [], monthLabel } })

    expect(wrapper.text()).toContain('No hay meses con kilómetros y resultado para graficar.')
  })
})

describe('TripsRevenueToMargin', () => {
  it('muestra qué parte de la facturación se va en cada costo y qué queda', () => {
    const wrapper = mount(TripsRevenueToMargin, {
      props: {
        revenue: 1000,
        fuel: 100,
        expenses: 50,
        commission: 80,
        otherEarnings: 20,
        margin: 750,
      },
    })

    expect(wrapper.text()).toContain('Combustible')
    expect(wrapper.text()).toContain('Comisión del chofer')
    expect(wrapper.text()).toContain('Margen')
    expect(wrapper.text()).toContain('75%')
    expect(wrapper.text()).toContain('de la facturación')
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('Margen')
    expect(wrapper.findAll('[role="img"] [title]')).toHaveLength(5)
  })

  it('marca la pérdida cuando el costo supera la facturación', () => {
    const wrapper = mount(TripsRevenueToMargin, {
      props: {
        revenue: 1000,
        fuel: 600,
        expenses: 300,
        commission: 200,
        otherEarnings: 100,
        margin: -200,
      },
    })

    expect(wrapper.text()).toContain('La facturación cubre 83,3% del costo.')
    expect(wrapper.text()).toContain('Pérdida')
    expect(wrapper.text()).toContain('del costo')
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('Pérdida')
  })

  it('avisa cuando no hay facturación y costos suficientes', () => {
    const wrapper = mount(TripsRevenueToMargin, {
      props: { revenue: null, fuel: null, expenses: null, commission: null, otherEarnings: null, margin: null },
    })

    expect(wrapper.text()).toContain('No hay facturación y costos suficientes para componer el margen.')
  })
})
