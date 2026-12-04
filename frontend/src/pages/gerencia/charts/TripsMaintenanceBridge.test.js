import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsMaintenanceBridge from './TripsMaintenanceBridge.vue'

const detail = (overrides = {}) => ({
  cost: 250,
  preventive_cost: 150,
  corrective_cost: 100,
  parts_identified: 80,
  orders_without_amount: 0,
  orders_without_conversion: 0,
  is_partial: false,
  ...overrides,
})

const mountBridge = (overrides = {}) => mount(TripsMaintenanceBridge, {
  props: {
    margin: 1000,
    maintenanceCost: 250,
    marginAfter: 750,
    detail: detail(),
    blocked: false,
    includeParts: true,
    ...overrides,
  },
})

describe('TripsMaintenanceBridge', () => {
  it('muestra la resta del mantenimiento y el desglose', () => {
    const wrapper = mountBridge()

    expect(wrapper.text()).toContain('Del margen de viajes al margen después de mantenimiento')
    expect(wrapper.text()).toMatch(/\$\s*1\.000/)
    expect(wrapper.text()).toMatch(/\$\s*250/)
    expect(wrapper.text()).toMatch(/\$\s*750/)
    expect(wrapper.text()).toContain('Mantenimiento preventivo')
    expect(wrapper.text()).toMatch(/\$\s*150/)
    expect(wrapper.text()).toContain('Mantenimiento correctivo')
    expect(wrapper.text()).toMatch(/\$\s*100/)
    expect(wrapper.text()).toContain('Repuestos identificados')
    expect(wrapper.text()).toMatch(/\$\s*80/)
  })

  it('no atribuye el mantenimiento en una vista filtrada por cliente o chofer', () => {
    const wrapper = mountBridge({ marginAfter: null, blocked: true })

    expect(wrapper.text()).toContain('No atribuible')
    expect(wrapper.text()).toContain('no se descuenta del margen filtrado')
  })

  it('no inventa margen después cuando no hay mantenimiento valorizado', () => {
    const wrapper = mountBridge({
      maintenanceCost: null,
      marginAfter: null,
      detail: detail({ cost: null, preventive_cost: null, corrective_cost: null, parts_identified: 0 }),
    })

    expect(wrapper.text()).toContain('Sin monto valorizado')
    expect(wrapper.text()).toContain('Sin datos')
    expect(wrapper.text()).toContain('no se asume')
  })

  it('distingue cuando los repuestos están excluidos', () => {
    const wrapper = mountBridge({ includeParts: false })

    expect(wrapper.text()).toContain('Sin repuestos')
  })
})
