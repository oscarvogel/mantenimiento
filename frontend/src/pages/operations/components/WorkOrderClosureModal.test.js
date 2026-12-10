import { afterEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import WorkOrderClosureModal from './WorkOrderClosureModal.vue'

const wrappers = []

afterEach(() => {
  for (const wrapper of wrappers.splice(0)) wrapper.unmount()
})

const mountModal = (overrides = {}) => {
  const formState = {
    kilometers: '',
    hours: '',
    currentKm: null,
    currentHours: null,
    tasks: {
      41: { resultado: 'REALIZADA', detalle: '' },
    },
    costo_mano_obra: '',
    costo_repuestos: '',
    otros_costos: '',
    ...overrides.formState,
  }

  const wrapper = mount(WorkOrderClosureModal, {
    props: {
      order: {
        id: 12,
        number: 'OT-2026-000012',
        closeUrl: '/mantenimiento/ordenes/12/cerrar',
        controlsKm: false,
        controlsHours: false,
        tasks: [{ id: 41, description: 'Cambiar filtro', status: 'PENDIENTE' }],
        ...overrides.order,
      },
      csrf: { name: 'csrf_test_name', hash: 'HASH123' },
      formState,
      costConcepts: overrides.costConcepts ?? [],
      useCostConcepts: overrides.useCostConcepts ?? false,
    },
    attachTo: document.body,
  })
  wrappers.push(wrapper)
  return wrapper
}

const setInputValue = async (element, value) => {
  element.value = value
  element.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

describe('WorkOrderClosureModal', () => {
  it('muestra los tres costos opcionales y actualiza el total en tiempo real', async () => {
    mountModal()

    const labor = document.querySelector('input[name="costo_mano_obra"]')
    const parts = document.querySelector('input[name="costo_repuestos"]')
    const others = document.querySelector('input[name="otros_costos"]')

    expect(labor).not.toBeNull()
    expect(parts).not.toBeNull()
    expect(others).not.toBeNull()
    expect(labor.min).toBe('0')
    expect(labor.step).toBe('0.01')

    await setInputValue(labor, '100.50')
    await setInputValue(parts, '200')
    await setInputValue(others, '10.25')

    const total = document.querySelector('[data-testid="work-order-cost-total"]')
    expect(total).not.toBeNull()
    expect(total.textContent).toContain('$ 310,75')
  })

  it('no envía un campo costo_total editable al servidor', () => {
    mountModal()

    expect(document.querySelector('input[name="costo_total"]')).toBeNull()
    expect(document.querySelector('[data-testid="work-order-cost-total"]')).not.toBeNull()
  })

  it('con el catálogo habilitado muestra los conceptos precargados y no los tres importes', () => {
    mountModal({
      useCostConcepts: true,
      costConcepts: [{ id: 7, name: 'Filtro de aceite', category: 'REPUESTO', unitPrice: '1500.5000', editable: true }],
      formState: { costos: [{ concepto_id: '7', cantidad: '2', importe_unitario: '1500.5000' }] },
    })

    expect(document.querySelector('input[name="costo_mano_obra"]')).toBeNull()
    expect(document.querySelector('input[name="costos[0][concepto_id]"]').value).toBe('7')
    expect(document.querySelector('input[name="costos[0][cantidad]"]').value).toBe('2')
    expect(document.querySelector('[data-testid="work-order-cost-total"]').textContent).toContain('$ 3.001,00')
  })

  it('exige el motivo cuando se cierra sin conceptos ni importes', () => {
    mountModal({ useCostConcepts: true, costConcepts: [], formState: { costos: [] } })

    const reason = document.querySelector('input[name="costo_sin_monto_motivo"]')
    expect(reason).not.toBeNull()
    expect(reason.required).toBe(true)
    expect(reason.minLength).toBe(5)
  })

  it('no pide motivo cuando hay al menos un concepto cargado', () => {
    mountModal({
      useCostConcepts: true,
      costConcepts: [{ id: 7, name: 'Filtro', category: 'REPUESTO', unitPrice: '100.0000', editable: true }],
      formState: { costos: [{ concepto_id: '7', cantidad: '1', importe_unitario: '100.0000' }] },
    })

    expect(document.querySelector('input[name="costo_sin_monto_motivo"]')).toBeNull()
  })

  it('bloquea el importe de un concepto que no admite ajuste', () => {
    mountModal({
      useCostConcepts: true,
      costConcepts: [{ id: 9, name: 'Service fijo', category: 'MANO_OBRA', unitPrice: '10000.0000', editable: false }],
      formState: { costos: [{ concepto_id: '9', cantidad: '1', importe_unitario: '10000.0000' }] },
    })

    expect(document.querySelector('input[name="costos[0][importe_unitario]"]').disabled).toBe(true)
  })
})
