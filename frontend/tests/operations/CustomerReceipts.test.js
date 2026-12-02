import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import CustomerReceiptsPage from '../../src/pages/operations/CustomerReceiptsPage.vue'
import CustomerReceiptFormPage from '../../src/pages/operations/CustomerReceiptFormPage.vue'
import CustomerReceiptDetailPage from '../../src/pages/operations/CustomerReceiptDetailPage.vue'
import CustomerAccountDetailPage from '../../src/pages/operations/CustomerAccountDetailPage.vue'
import { operationPageComponents } from '../../src/pages/operations/index.js'

if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
  HTMLDialogElement.prototype.showModal = vi.fn(function () { this.open = true })
  HTMLDialogElement.prototype.close = vi.fn(function () { this.open = false })
}

const links = {
  receipts: '/mantenimiento/clientes/recibos',
  receiptsBase: '/mantenimiento/clientes/recibos/',
  newReceiptBase: '/mantenimiento/clientes/recibos/nuevo/',
  accounts: '/mantenimiento/clientes/cuenta-corriente',
  accountsBase: '/mantenimiento/clientes/cuenta-corriente/',
  tripsBase: '/mantenimiento/viajes/operativos',
}
const csrf = { name: 'csrf_test_name', hash: 'abc' }

const total = (moneda, values = {}) => ({ moneda, cobrado: 0, acreditado: 0, pendiente: 0, imputado: 0, disponible: 0, anulado: 0, ...values })

const receipt = (overrides = {}) => ({
  id: 9, numero_visible: 'R-000009', estado: 'CONFIRMADO', estado_label: 'Confirmado',
  fecha_emision: '2026-11-20', fecha_recepcion: '2026-11-20', usuario: 'Ana',
  total_ars: 2750000,
  totales: [
    total('ARS', { cobrado: 2000000, acreditado: 2000000, imputado: 500000, disponible: 1500000 }),
    total('USD', { cobrado: 500, acreditado: 500, disponible: 500 }),
  ],
  anulado_por: null, anulado_at: null, motivo_anulacion: null, observaciones: null,
  ...overrides,
})

const listData = (overrides = {}) => ({
  csrf, links, filters: {}, statuses: [{ value: 'CONFIRMADO', label: 'Confirmado' }],
  media: [{ value: 'CHEQUE', label: 'Cheque físico' }],
  rows: [{
    id: 9, numero_visible: 'R-000009', cliente: 'Grupo Pluma', identificacion_fiscal: '30-1',
    sucursal: 'Argentina', fecha_emision: '2026-11-20', fecha_recepcion: '2026-11-20',
    estado: 'CONFIRMADO', estado_label: 'Confirmado', total_ars: 2750000,
    totales: receipt().totales,
    medios: [{ value: 'EFECTIVO', label: 'Efectivo' }, { value: 'E_CHEQ', label: 'eCheq' }],
    tiene_pendientes: false,
  }],
  totals: receipt().totales,
  pagination: { page: 1, totalPages: 2, total: 11, perPage: 10, nextUrl: '/clientes/recibos?page=2' },
  canRegister: true, canConfirm: true, canCancel: true, canImpute: true, canPrint: true,
  ...overrides,
})

const pendingDoc = (overrides = {}) => ({
  id: 31, fecha: '2026-11-10', modalidad_label: 'Memo autorizado', documento_numero: 'M-77', viaje_numero: 16,
  moneda: 'ARS', saldo_pendiente: 300000, importe_original: 1000000, estado_cobranza: 'PARCIAL', estado_cobranza_label: 'Cobro parcial',
  ...overrides,
})

const formData = (overrides = {}) => ({
  csrf, links,
  customer: { id: 4, nombre: 'Grupo Pluma', identificacion_fiscal: '30-11111111-1' },
  branches: [{ id: 2, nombre: 'Argentina' }], defaultBranchId: 2, defaultSeries: 'R', today: '2026-11-25',
  pendingDocuments: [
    pendingDoc(),
    pendingDoc({ id: 32, modalidad_label: 'Factura emitida', documento_numero: '0003-1', moneda: 'USD', saldo_pendiente: 2800, importe_original: 2800, estado_cobranza: 'PENDIENTE', estado_cobranza_label: 'Pendiente de cobro' }),
  ],
  advances: [],
  currencies: ['ARS', 'USD', 'BRL'], currentRates: { USD: 1500, BRL: 280 },
  canConfirm: true, canImpute: true, returnTo: '/clientes/cuenta-corriente/4',
  ...overrides,
})

const instrument = (overrides = {}) => ({
  id: 51, medio: 'EFECTIVO', medio_label: 'Efectivo', moneda: 'ARS', importe: 2000000, cotizacion: 1, cotizacion_fecha: '2026-11-20', cotizacion_fuente: 'PESOS', importe_ars: 2000000,
  pago_id: 701, estado: 'VIGENTE', estado_label: 'Acreditado', accion_pendiente: null, imputado: 500000, disponible: 1500000,
  banco: null, referencia: null, cheque: null, observaciones: null, fecha_transferencia: null,
  ...overrides,
})

const detailData = (overrides = {}) => ({
  csrf, links,
  receipt: receipt(),
  company: { razon_social: 'Transporte Sur SA', nombre_fantasia: 'Transporte Sur', cuit: '30-71234567-8' },
  customer: { id: 4, nombre: 'Grupo Pluma', identificacion_fiscal: '30-11111111-1' },
  branch: { id: 2, nombre: 'Argentina' },
  instruments: [
    instrument(),
    instrument({
      id: 52, medio: 'E_CHEQ', medio_label: 'eCheq', moneda: 'USD', importe: 500, cotizacion: 1500, importe_ars: 750000, pago_id: 702,
      estado: 'VIGENTE', estado_label: 'Acreditado', accion_pendiente: null, imputado: 0, disponible: 500,
      cheque: { numero: '000123', banco: 'Galicia', librador: 'Grupo Pluma', fecha_pago: '2026-12-01', estado_label: 'En cartera' },
    }),
  ],
  imputations: [{ id: 61, cargo_id: 31, documento: 'Memo autorizado M-77', documento_fecha: '2026-11-10', estado: 'VIGENTE', estado_label: 'Vigente', moneda: 'ARS', importe_original: 500000, diferencia_cambio: 0 }],
  attachments: [{ id: 71, nombre: 'transferencia.pdf', mime_type: 'application/pdf', tamanio: 2048, descripcion: 'Comprobante' }],
  pendingDocuments: [pendingDoc(), pendingDoc({ id: 33, moneda: 'BRL', saldo_pendiente: 900 })],
  history: [{ accion: 'cliente_recibo.confirmado', accion_label: 'Recibo confirmado y numerado', fecha: '2026-11-20 10:00:00', usuario: 'Ana', motivo: null }],
  canConfirm: true, canCancel: true, canImpute: true, canPrint: true, canRegister: true,
  returnTo: '/clientes/recibos/9',
  ...overrides,
})

describe('recibos de cobranza (#536)', () => {
  it('registra las tres pantallas nuevas en el catálogo', () => {
    expect(operationPageComponents['customer-receipts']).toBe(CustomerReceiptsPage)
    expect(operationPageComponents['customer-receipt-form']).toBe(CustomerReceiptFormPage)
    expect(operationPageComponents['customer-receipt-detail']).toBe(CustomerReceiptDetailPage)
  })

  it('lista recibos con importes por moneda y paginación', () => {
    const wrapper = mount(CustomerReceiptsPage, { props: { data: listData() }, attachTo: document.body })

    expect(wrapper.get('[data-testid="receipts-filters"]').exists()).toBe(true)
    const table = wrapper.get('[data-testid="receipts-table"]').text()
    expect(table).toContain('R-000009')
    expect(table).toContain('Efectivo + eCheq')
    expect(table).not.toContain('Con medios pendientes')
    expect(table).toContain('ARS 2.000.000,00 · USD 500,00')
    expect(wrapper.get('[data-testid="receipts-totals"]').text()).toContain('USD 500,00')
    expect(wrapper.find('[aria-label="Paginación"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('permite anular desde el listado con motivo obligatorio', async () => {
    const wrapper = mount(CustomerReceiptsPage, { props: { data: listData() }, attachTo: document.body })
    await wrapper.findAll('button').find((button) => button.text() === 'Anular').trigger('click')
    await nextTick()

    const form = wrapper.get('[data-testid="receipt-annul-form"]')
    expect(form.attributes('action')).toBe('/mantenimiento/clientes/recibos/9/anular')
    expect(form.get('textarea[name="motivo"]').attributes('required')).toBeDefined()
    expect(form.text()).toContain('moneda original')
    wrapper.unmount()
  })

  it('arma un recibo multimoneda y todo medio reduce la deuda al confirmar', async () => {
    const wrapper = mount(CustomerReceiptFormPage, { props: { data: formData() }, attachTo: document.body })

    await wrapper.get('[data-testid="receipt-line-0"] input[name="medios[0][importe]"]').setValue('500000')
    expect(wrapper.get('[data-testid="receipt-total"]').text()).toBe('ARS 500.000,00')
    expect(wrapper.get('[data-testid="receipt-summary-ARS"]').text()).toContain('Reduce la deuda al confirmar: ARS 500.000,00')

    await wrapper.get('[data-testid="add-receipt-line"]').trigger('click')
    const second = wrapper.get('[data-testid="receipt-line-1"]')
    await second.get('[data-testid="receipt-line-kind"]').setValue('E_CHEQ')
    await second.get('select[name="medios[1][moneda]"]').setValue('USD')
    expect(second.get('input[name="medios[1][cotizacion]"]').element.value).toBe('1500')
    await second.get('input[name="medios[1][importe]"]').setValue('500')

    expect(wrapper.get('[data-testid="receipt-total"]').text()).toBe('ARS 1.250.000,00')
    expect(wrapper.get('[data-testid="receipt-summary-USD"]').text()).toContain('Reduce la deuda al confirmar: USD 500,00')
    expect(wrapper.get('[data-testid="receipt-line-preview-1"]').text()).toContain('reduce la deuda al confirmar')
    expect(wrapper.get('[data-testid="receipt-forecast"]').text()).toContain('se registra un débito')
    wrapper.unmount()
  })

  it('la transferencia no pide verificación: si está en el recibo ya entró', async () => {
    const wrapper = mount(CustomerReceiptFormPage, { props: { data: formData() }, attachTo: document.body })
    await wrapper.get('[data-testid="receipt-line-kind"]').setValue('TRANSFERENCIA')
    await wrapper.get('input[name="medios[0][importe]"]').setValue('1000')

    expect(wrapper.find('select[name="medios[0][estado_verificacion]"]').exists()).toBe(false)
    expect(wrapper.get('input[name="medios[0][estado_verificacion]"]').element.value).toBe('VERIFICADA')
    expect(wrapper.get('[data-testid="receipt-line-preview-0"]').text()).toContain('reduce la deuda al confirmar')
    wrapper.unmount()
  })

  it('imputa cada documento en su moneda y no compensa monedas', async () => {
    const wrapper = mount(CustomerReceiptFormPage, { props: { data: formData() }, attachTo: document.body })
    await wrapper.get('input[name="medios[0][importe]"]').setValue('100')

    // El documento en USD no se puede imputar sin un medio en USD.
    expect(wrapper.text()).toContain('Agregá un medio en USD para imputar este documento.')
    expect(wrapper.get('input[name="imputaciones[1][importe]"]').attributes('disabled')).toBeDefined()

    await wrapper.get('input[name="imputaciones[0][importe]"]').setValue('500')
    expect(wrapper.get('[data-testid="receipt-imputation-warning"]').text()).toContain('supera lo que el recibo cobra en esa moneda')
    expect(wrapper.get('[data-testid="receipt-save-confirm"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('muestra el detalle por moneda e imputación de lo disponible', async () => {
    const wrapper = mount(CustomerReceiptDetailPage, { props: { data: detailData() }, attachTo: document.body })

    expect(wrapper.get('[data-testid="receipt-detail-total"]').text()).toBe('ARS 2.750.000,00')
    expect(wrapper.get('[data-testid="receipt-total-USD"]').text()).toContain('disponible USD 500,00')
    expect(wrapper.get('[data-testid="receipt-instrument-51"]').text()).toContain('Acreditado')
    const echeq = wrapper.get('[data-testid="receipt-instrument-52"]')
    expect(echeq.text()).toContain('USD 500,00 × 1.500')
    expect(echeq.text()).toContain('Acreditado')
    expect(wrapper.find('[data-testid="accredit-52"]').exists()).toBe(false, 'Ningún medio queda pendiente.')

    const impute = wrapper.get('[data-testid="receipt-impute-form"]')
    expect(impute.attributes('action')).toBe('/mantenimiento/clientes/recibos/9/imputar')
    expect(impute.text()).toContain('Memo autorizado · M-77')
    expect(impute.text()).not.toContain('BRL', 'Sin disponible en BRL no se ofrece el documento en BRL.')
    expect(wrapper.get('[data-testid="receipt-imputations-table"]').text()).toContain('ARS 500.000,00')
    expect(wrapper.get('[data-testid="receipt-history"]').text()).toContain('Recibo confirmado y numerado')

    await wrapper.get('[data-testid="receipt-annul-open"]').trigger('click')
    await nextTick()
    expect(wrapper.get('[data-testid="receipt-annul-detail-form"]').attributes('action')).toBe('/mantenimiento/clientes/recibos/9/anular')
    expect(wrapper.get('[data-testid="receipt-annul-detail-form"]').text()).toContain('contraasiento')
    wrapper.unmount()
  })

  it('muestra el recibo anulado sin ofrecer anulación otra vez', () => {
    const wrapper = mount(CustomerReceiptDetailPage, {
      props: { data: detailData({ receipt: receipt({ estado: 'ANULADO', estado_label: 'Anulado', motivo_anulacion: 'Devolución', anulado_por: 'Ana', anulado_at: '2026-11-25' }), canCancel: true }) },
    })
    expect(wrapper.get('[data-testid="receipt-cancelled"]').text()).toContain('Devolución')
    expect(wrapper.find('[data-testid="receipt-annul-open"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('la cuenta corriente ofrece un recibo nuevo y lista los recibos del cliente', () => {
    const wrapper = mount(CustomerAccountDetailPage, {
      props: {
        data: {
          csrf,
          links,
          customer: { id: 4, nombre: 'Grupo Pluma', identificacion_fiscal: '30-9' },
          totals: { debe_ars: 5000000, haber_ars: 500000, saldo_ars: 4500000 },
          movements: [{ id: 1, fecha: '2026-11-20', tipo: 'COBRO', tipo_label: 'Cobro de recibo', descripcion: 'Cobro', recibo_id: 9, recibo_numero_visible: 'R-000009', moneda: 'ARS', debe_ars: 0, haber_ars: 500000, saldo_ars: -500000 }],
          canViewReceipts: true,
          canRegisterReceipt: true,
          currencies: ['ARS'],
          currentRates: {},
          receipts: [{ id: 9, numero_visible: 'R-000009', fecha_emision: '2026-11-20', fecha_recepcion: '2026-11-20', estado: 'CONFIRMADO', estado_label: 'Confirmado', total_ars: 2750000, totales: receipt().totales }],
        },
      },
      attachTo: document.body,
    })

    expect(wrapper.get('[data-testid="new-receipt"]').attributes('href')).toBe('/mantenimiento/clientes/recibos/nuevo/4')
    const panel = wrapper.get('[data-testid="receipts-panel"]').text()
    expect(panel).toContain('R-000009')
    expect(panel).toContain('ARS 2.000.000,00 · USD 500,00')
    expect(panel).not.toContain('Medios pendientes')
    expect(wrapper.find('a[href="/mantenimiento/clientes/recibos/9"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
