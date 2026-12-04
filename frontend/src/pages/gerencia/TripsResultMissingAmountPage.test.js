import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripsResultMissingAmountPage from './TripsResultMissingAmountPage.vue'

const data = (overrides = {}) => ({
  filters: { from: '2026-12-01', to: '2026-12-31', branchId: null, equipmentId: null, reason: 'sin_monto', includeParts: true },
  counts: { missing_amount: 1, missing_conversion: 1, missing_parts: 0 },
  items: [
    {
      id: 1, number: 'OT-1', equipment: 'AA111AA', equipment_id: 20, finished_at: '2026-12-10',
      origin: 'PREVENTIVO', origin_label: 'Preventivo', reason: 'sin_monto', reason_label: 'Sin monto / revisar',
      amount_ars: null, currency: null, original_amount: null,
      url: '/mantenimiento/ordenes/1/imprimir', list_url: '/mantenimiento/ordenes?q=OT-1', include_parts: true,
    },
  ],
  total: 1,
  can: { openOrders: true },
  notes: {
    zero: 'El cierre de OT guarda 0 cuando no se informa el costo.',
    currency: 'La moneda extranjera sin conversión no se convierte con la cotización actual.',
    parts: 'Solo se restan repuestos con desglose verificable.',
  },
  links: { index: '/gerencial/viajes', portal: '/inicio' },
  ...overrides,
})

describe('TripsResultMissingAmountPage', () => {
  it('lista la OT sin monto y permite abrir su detalle', () => {
    const wrapper = mount(TripsResultMissingAmountPage, { props: { data: data() } })

    expect(wrapper.text()).toContain('OT sin monto / revisar')
    expect(wrapper.text()).toContain('#OT-1')
    expect(wrapper.text()).toContain('Sin monto')
    expect(wrapper.find('a[href="/mantenimiento/ordenes/1/imprimir"]').exists()).toBe(true)
  })

  it('no ofrece el enlace cuando falta el permiso de OT', () => {
    const wrapper = mount(TripsResultMissingAmountPage, {
      props: {
        data: data({
          can: { openOrders: false },
          items: [{ ...data().items[0], url: null }],
        }),
      },
    })

    expect(wrapper.text()).toContain('Sin permiso')
    expect(wrapper.text()).toContain('Pedí el permiso')
  })

  it('muestra el estado vacío sin filas', () => {
    const wrapper = mount(TripsResultMissingAmountPage, {
      props: { data: data({ items: [], total: 0 }) },
    })

    expect(wrapper.text()).toContain('No hay OT con esa observación')
  })
})
