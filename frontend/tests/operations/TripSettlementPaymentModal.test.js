import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import TripSettlementPaymentModal from '../../src/pages/operations/components/TripSettlementPaymentModal.vue'

const data = {
  links: {
    markSettlementPaid: '/viajes/operativos/55/liquidacion/pagar',
    voidSettlementPayment: '/viajes/operativos/55/liquidacion/revertir',
  },
  options: {
    paymentMethods: [{ id: 3, label: 'Transferencia' }],
  },
}
const csrf = { name: 'csrf_test_name', hash: 'abc123' }
const settlement = { driver: 'Pérez, Juan', total_ars: 674000 }

afterEach(() => {
  document.body.innerHTML = ''
})

describe('TripSettlementPaymentModal', () => {
  it('marca el pago con el total calculado y sin editar el importe', () => {
    mount(TripSettlementPaymentModal, {
      attachTo: document.body,
      props: { mode: 'pay', data, csrf, settlement, payment: null },
    })

    expect(document.body.textContent).toContain('Pérez, Juan')
    expect(document.body.textContent).toContain('674.000,00')
    expect(document.body.querySelector('form').getAttribute('action')).toBe(data.links.markSettlementPaid)
    expect(document.body.querySelector('input[name="csrf_test_name"]').value).toBe('abc123')
    expect(document.body.querySelector('input[name="fecha_pago"]')).not.toBeNull()
    expect(document.body.querySelector('select[name="medio_pago_id"]')).not.toBeNull()
    expect(document.body.querySelector('input[name="importe"]')).toBeNull()
  })

  it('revierte el pago pidiendo un motivo obligatorio', () => {
    mount(TripSettlementPaymentModal, {
      attachTo: document.body,
      props: {
        mode: 'void',
        data,
        csrf,
        settlement,
        payment: { total_ars: 674000, fecha_pago: '2026-12-03 10:00:00', pagado_por_nombre: 'Administración' },
      },
    })

    expect(document.body.textContent).toContain('Pago registrado')
    expect(document.body.querySelector('form').getAttribute('action')).toBe(data.links.voidSettlementPayment)
    expect(document.body.querySelector('textarea[name="motivo_anulacion"]')).not.toBeNull()
    expect(document.body.querySelector('textarea[name="motivo_anulacion"]').hasAttribute('required')).toBe(true)
  })

  it('propaga la vuelta al panel de cierre cuando se indica', () => {
    mount(TripSettlementPaymentModal, {
      attachTo: document.body,
      props: { mode: 'pay', data, csrf, settlement, payment: null, returnTo: '/viajes/operativos?estado=FINALIZADO&cierre=55' },
    })

    expect(document.body.querySelector('input[name="volver"]').value).toBe('/viajes/operativos?estado=FINALIZADO&cierre=55')
  })

  it('sin returnTo no agrega el campo volver', () => {
    mount(TripSettlementPaymentModal, {
      attachTo: document.body,
      props: { mode: 'pay', data, csrf, settlement, payment: null },
    })

    expect(document.body.querySelector('input[name="volver"]')).toBeNull()
  })

  it('no muestra el importe editable ni la facturación', () => {
    mount(TripSettlementPaymentModal, {
      attachTo: document.body,
      props: { mode: 'pay', data, csrf, settlement, payment: null },
    })

    const text = document.body.textContent.toLowerCase()
    expect(text).not.toContain('facturación')
    expect(text).not.toContain('margen')
  })
})
