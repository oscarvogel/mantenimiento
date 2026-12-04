import { afterEach, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ManagerialDashboard from '../src/components/ManagerialDashboard.vue'
import { normalizeDashboardPayload } from '../src/adapters/dashboardPayload.js'

const wrappers = []

afterEach(() => wrappers.splice(0).forEach((wrapper) => wrapper.unmount()))

describe('ManagerialDashboard', () => {
  it('encabezado sin saludo repetido y la cifra urgente primero, en la tarjeta oscura', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({ view: 'managerial', user: { name: 'Admin Demo' }, company: { name: 'TSA' }, metrics: { maintenanceOverdue: 3 }, links: {} }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    expect(wrapper.get('h1').text()).toBe('Estado del mantenimiento')
    expect(wrapper.text()).not.toContain('Buen día')
    const cards = wrapper.get('[aria-label="Indicadores gerenciales"]').findAll('article')
    expect(cards[0].text()).toContain('Preventivos vencidos')
    expect(cards[0].classes()).toContain('bg-surface-inverse')
    expect(cards.slice(1).every((card) => !card.classes().includes('bg-surface-inverse'))).toBe(true)
  })

  it('shows missing data instead of a fabricated preventive compliance percentage', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: { preventiveCompliance: null },
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    const complianceCard = wrapper.findAll('article').find((card) => card.text().includes('Cumplimiento'))

    expect(complianceCard).toBeDefined()
    expect(complianceCard.text()).toContain('Sin datos')
    expect(complianceCard.text()).not.toContain('100%')
    expect(wrapper.get('[aria-label="Indicadores gerenciales"]').findAll('article')).toHaveLength(5)
    expect(wrapper.text()).toContain('Lecturas pendientes')
  })

  it('shows a compact financial empty state when there are no costs', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: {},
          financial: {},
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    expect(wrapper.get('[data-testid="financial-empty"]').text()).toContain('Todavía no hay costos registrados')
    expect(wrapper.text()).not.toContain('Evolución últimos 6 meses')
  })

  it('shows only actionable executive alerts and a clear state otherwise', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: { equipmentWithoutReading: 1 },
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    const executivePanel = wrapper.get('[aria-labelledby="executive-title"]')
    expect(executivePanel.text()).toContain('Equipos sin lectura')
    expect(executivePanel.text()).not.toContain('Lecturas antiguas')

    const clearWrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: {},
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(clearWrapper)
    expect(clearWrapper.get('[aria-labelledby="executive-title"]').text()).toContain('No hay alertas ejecutivas pendientes')
  })

  it('calcula la cobertura solo con equipos que controlan lecturas', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: {
            equipmentActive: 10,
            equipmentWithReadingControl: 4,
            equipmentWithoutReading: 1,
            equipmentWithStaleReading: 1,
            staleReadingDays: 7,
          },
          readingAttention: [{
            equipmentId: 100,
            equipment: 'SEMI-100',
            branchName: 'Central',
            status: 'SIN_LECTURA',
            statusLabel: 'Sin lectura',
            detail: 'Falta lectura de horas',
          }],
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    const section = wrapper.get('[aria-labelledby="readings-title"]')
    expect(section.text()).toContain('50%')
    expect(section.text()).toContain('Falta lectura de horas')

    const withoutControl = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: { equipmentActive: 10, equipmentWithReadingControl: 0 },
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(withoutControl)
    expect(withoutControl.get('[aria-labelledby="readings-title"]').text()).toContain('Sin datos')
  })

  it('shows monthly financial KPIs and top equipment costs', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: {},
          financial: {
            periodLabel: 'Sep 2026',
            currentMonthArs: 4850000,
            previousMonthArs: 4300000,
            variationPercentage: 12.8,
            preventiveArs: 2100000,
            correctiveArs: 2750000,
            averagePerEquipmentArs: 194000,
            equipmentWithCost: 25,
            history: [
              { month: '2026-08', label: 'Ago', totalArs: 4300000 },
              { month: '2026-09', label: 'Sep', totalArs: 4850000 },
            ],
            topEquipment: [
              { equipmentId: 4, equipmentCode: 'CAM-04', totalArs: 980000 },
            ],
          },
          links: { financialDetail: '/reportes', equipment: '/mantenimiento/equipos' },
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    expect(wrapper.text()).toContain('Resumen financiero del mes')
    expect(wrapper.text()).toContain('$ 4.850.000')
    expect(wrapper.text()).toContain('+12,8% vs. mes anterior')
    expect(wrapper.text()).toContain('CAM-04')
    expect(wrapper.text()).toContain('$ 980.000')
  })

  it('shows reading-quality bars as percentages of the active fleet', () => {
    const wrapper = mount(ManagerialDashboard, {
      props: {
        dashboard: normalizeDashboardPayload({
          view: 'managerial',
          user: { name: 'Admin Demo' },
          company: { name: 'TSA Demo Dashboard' },
          metrics: {
            equipmentActive: 25,
            equipmentWithStaleReading: 9,
            equipmentWithoutReading: 8,
          },
          links: {},
        }),
        firstName: 'Admin',
      },
    })
    wrappers.push(wrapper)

    const updated = wrapper.get('[data-testid="reading-quality-updated"]')
    const stale = wrapper.get('[data-testid="reading-quality-stale"]')
    const missing = wrapper.get('[data-testid="reading-quality-missing"]')

    expect(updated.attributes('style')).toContain('height: 36px')
    expect(stale.attributes('style')).toContain('height: 40px')
    expect(missing.attributes('style')).toContain('height: 36px')
    expect(updated.element.parentElement.parentElement.textContent).toContain('32%')
    expect(stale.element.parentElement.parentElement.textContent).toContain('36%')
    expect(missing.element.parentElement.parentElement.textContent).toContain('32%')
    expect(wrapper.text()).toContain('Cobertura actual: 32%')
  })
})
