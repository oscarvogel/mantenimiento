import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsMonthlyChart from './TripsMonthlyChart.vue'
import TripsCostComposition from './TripsCostComposition.vue'
import TripsMarginRanking from './TripsMarginRanking.vue'

const monthLabel = (key) => `Mes ${key.slice(5)}`

describe('TripsMonthlyChart', () => {
  it('dibuja facturación, costo y margen por mes', () => {
    const wrapper = mount(TripsMonthlyChart, {
      props: {
        monthLabel,
        rows: [
          { key: '2026-11', revenue: 1000, operating_cost: 400, margin: 600 },
          { key: '2026-12', revenue: 2000, operating_cost: 900, margin: 1100 },
        ],
      },
    })

    expect(wrapper.find('svg').exists()).toBe(true)
    expect(wrapper.findAll('rect')).toHaveLength(4)
    expect(wrapper.findAll('circle')).toHaveLength(2)
    expect(wrapper.text()).toContain('Mes 11')
    expect(wrapper.text()).toContain('Mes 12')
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('facturación')
  })

  it('muestra un margen negativo sin esconderlo', () => {
    const wrapper = mount(TripsMonthlyChart, {
      props: {
        monthLabel,
        rows: [{ key: '2026-12', revenue: 1000, operating_cost: 1200, margin: -200 }],
      },
    })

    expect(wrapper.findAll('circle')).toHaveLength(1)
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('margen')
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('200')
  })

  it('avisa cuando no hay meses con resultado', () => {
    const wrapper = mount(TripsMonthlyChart, { props: { rows: [], monthLabel } })

    expect(wrapper.text()).toContain('No hay meses con resultado para graficar.')
  })
})

describe('TripsCostComposition', () => {
  it('reparte el costo y escribe el importe y el porcentaje de cada rubro', () => {
    const wrapper = mount(TripsCostComposition, {
      props: {
        items: [
          { key: 'fuel', label: 'Combustible', value: 100, color: 'rgb(1 2 3)' },
          { key: 'expenses', label: 'Gastos', value: 50, color: 'rgb(4 5 6)' },
        ],
      },
    })

    expect(wrapper.text()).toContain('Combustible')
    expect(wrapper.text()).toContain('66,7%')
    expect(wrapper.text()).toContain('Gastos')
    expect(wrapper.text()).toContain('33,3%')
    expect(wrapper.find('[role="img"]').attributes('aria-label')).toContain('Costo operativo total')
  })

  it('no dibuja un cero cuando no hay costos', () => {
    const wrapper = mount(TripsCostComposition, {
      props: { items: [{ key: 'fuel', label: 'Combustible', value: 0, color: 'rgb(1 2 3)' }] },
    })

    expect(wrapper.text()).toContain('No hay costos con importe para graficar.')
    expect(wrapper.find('[role="img"]').exists()).toBe(false)
  })
})

describe('TripsMarginRanking', () => {
  const formatter = (value) => `$${value}`

  it('ordena de mejor a peor y dibuja la pérdida a la izquierda del cero', () => {
    const wrapper = mount(TripsMarginRanking, {
      props: {
        title: 'Margen por equipo',
        formatter,
        items: [
          { key: 1, label: 'AA111AA', value: 750 },
          { key: 2, label: 'BB222BB', value: -200 },
          { key: 3, label: 'CC333CC', value: null },
        ],
      },
    })

    const filas = wrapper.findAll('li')
    expect(filas.map((fila) => fila.text().split('$')[0])).toEqual(['AA111AA', 'BB222BB'])
    expect(filas[0].text()).toContain('$750')
    expect(filas[1].text()).toContain('$-200')
    expect(filas[1].find('.bg-danger').attributes('style')).toContain('left: 36.')
    expect(wrapper.text()).toContain('A la derecha, margen positivo')
  })

  it('avisa cuando no hay margen calculable', () => {
    const wrapper = mount(TripsMarginRanking, {
      props: { title: 'Margen por chofer', items: [{ key: 1, label: 'Sin datos', value: null }], emptyText: 'No hay choferes con margen calculable.' },
    })

    expect(wrapper.text()).toContain('No hay choferes con margen calculable.')
  })
})
