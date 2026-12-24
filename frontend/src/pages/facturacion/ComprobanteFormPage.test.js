import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ComprobanteFormPage from './ComprobanteFormPage.vue'
import AutocompleteSelect from '../operations/components/AutocompleteSelect.vue'

const data = (overrides = {}) => ({
  today: '2026-12-11',
  referenciaExterna: 'fact-formulario-1',
  defaultTipo: 11,
  defaultPuntoVenta: 1,
  tipos: [
    { value: 1, label: 'Factura A' },
    { value: 6, label: 'Factura B' },
    { value: 11, label: 'Factura C' },
    { value: 19, label: 'Factura E' },
  ],
  conceptos: [
    { value: 1, label: 'Productos' },
    { value: 2, label: 'Servicios' },
    { value: 3, label: 'Productos y servicios' },
  ],
  monedas: [
    { value: 'PES', label: 'Pesos' },
    { value: 'DOL', label: 'Dólares' },
  ],
  alicuotas: [
    { id: 1, codigo_arca: 3, nombre: 'IVA 0%', porcentaje: '0.000' },
    { id: 2, codigo_arca: 5, nombre: 'IVA 21%', porcentaje: '21.000' },
  ],
  old: {
    referencia_externa: 'fact-formulario-1',
    renglones: [
      { descripcion: 'Servicio de transporte', cantidad: '2', precio_unitario: '100', alicuota_iva_id: '2' },
    ],
  },
  csrf: { name: 'csrf_test_name', hash: 'hash' },
  links: {
    list: '/mantenimiento/facturacion',
    store: '/mantenimiento/facturacion',
    clientsSearch: '/mantenimiento/facturacion/clientes',
    clientesMaestros: '/mantenimiento/viajes/maestros',
    exportParameters: '/mantenimiento/facturacion/exportacion/parametros',
  },
  ...overrides,
})

const exportParamsPayload = {
  countries: [{ codigo: '5', descripcion: 'Paraguay' }],
  units: [{ codigo: '7', descripcion: 'Unidades' }],
  incoterms: [{ codigo: 'FOB', descripcion: 'Free On Board (Incoterms 2020)' }],
  languages: [{ codigo: '1', descripcion: 'Español' }],
  dol_quotation: '1191.7390',
}

const mockExportFetch = (impl) => {
  const mock = vi.fn(impl ?? (async () => ({
    ok: true,
    status: 200,
    json: async () => exportParamsPayload,
  })))
  vi.stubGlobal('fetch', mock)

  return mock
}

const clienteExteriorOption = (overrides = {}) => ({
  value: 20,
  label: 'Foreign Corp',
  hint: 'Otro 5000000',
  documento: '5000000',
  puedeFacturar: true,
  puedeFacturarExportacion: true,
  paisExportacionCodigo: '5',
  paisExportacionNombre: 'Paraguay',
  domicilioExportacion: 'Av. Siempre Viva 123',
  direccion: '',
  cuitPaisCliente: '80012345678',
  idImpositivoExtranjero: 'RUC-99',
  identificacionFiscal: '5000000',
  ...overrides,
})

const prefillViaje = (overrides = {}) => ({
  viaje_id: 1,
  viaje_numero: 9,
  tramos: [11],
  cliente_id: 10,
  cliente_nombre: 'Acme S.A.',
  cliente_documento: '30-71234567-8',
  tipo_comprobante: 11,
  punto_venta: 1,
  concepto: 2,
  fecha: '2026-12-12',
  moneda: 'PES',
  cotizacion: '1.0000',
  renglones: [
    { descripcion: 'Flete viaje #9 tramo 1', cantidad: '1.0000', precio_unitario: '1000.0000', alicuota_iva_id: 1 },
  ],
  netos_por_moneda: { PES: '1000.00' },
  ...overrides,
})

describe('página de emisión de comprobantes', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('muestra los netos calculados en vivo y los actualiza al editar un renglón', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })

    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('ARS 200,00')
    expect(wrapper.get('[data-testid="iva-total"]').text()).toBe('ARS 42,00')
    expect(wrapper.get('[data-testid="total-comprobante"]').text()).toBe('ARS 242,00')

    await wrapper.get('input[name="renglones[0][precio_unitario]"]').setValue('150')

    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('ARS 300,00')
    expect(wrapper.get('[data-testid="iva-total"]').text()).toBe('ARS 63,00')
    expect(wrapper.get('[data-testid="total-comprobante"]').text()).toBe('ARS 363,00')
  })

  it('no permite enviar si el cliente no tiene datos fiscales', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({ old: {
      referencia_externa: 'fact-formulario-1',
      renglones: [{ descripcion: 'Servicio', cantidad: '1', precio_unitario: '100', alicuota_iva_id: '1' }],
    } }) } })
    const autocomplete = wrapper.findComponent(AutocompleteSelect)

    autocomplete.vm.$emit('update:modelValue', 11)
    autocomplete.vm.$emit('select', {
      value: 11,
      label: 'Cliente Incompleto',
      hint: 'Sin documento fiscal',
      puedeFacturar: false,
    })
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="cliente-bloqueado"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
  })

  it('no permite enviar un importe negativo', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })
    const autocomplete = wrapper.findComponent(AutocompleteSelect)

    autocomplete.vm.$emit('update:modelValue', 10)
    autocomplete.vm.$emit('select', {
      value: 10,
      label: 'Acme S.A.',
      hint: 'CUIT 30-71234567-8',
      documento: '30-71234567-8',
      puedeFacturar: true,
    })
    await wrapper.vm.$nextTick()
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('input[name="renglones[0][cantidad]"]').setValue('-1')

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
  })

  it('mantiene la referencia externa en el formulario para el reintento', () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })
    const reference = wrapper.get('input[name="referencia_externa"]')

    expect(reference.attributes('value')).toBe('fact-formulario-1')
  })

  it('prellena cliente, renglones e ids ocultos cuando la emisión viene de un viaje', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [11, 12],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        cliente_documento: '30-71234567-8',
        tipo_comprobante: 11,
        punto_venta: 1,
        concepto: 2,
        fecha: '2026-12-12',
        moneda: 'PES',
        cotizacion: '1.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 1: Oberá → Posadas', cantidad: '1.0000', precio_unitario: '1000.0000', alicuota_iva_id: 1 },
          { descripcion: 'Flete viaje #9 tramo 2: Posadas → Encarnación', cantidad: '1.0000', precio_unitario: '500.0000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    expect(wrapper.get('[data-testid="factura-viaje-prefill"]').exists()).toBe(true)
    expect(wrapper.get('input[name="viaje"]').attributes('value')).toBe('1')
    expect(wrapper.findAll('input[name="tramos[]"]').map((input) => input.attributes('value'))).toEqual(['11', '12'])
    expect(wrapper.get('input[name="renglones[0][descripcion]"]').element.value).toBe('Flete viaje #9 tramo 1: Oberá → Posadas')
    expect(wrapper.get('input[name="renglones[1][precio_unitario]"]').element.value).toBe('500.0000')
    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('ARS 1.500,00')
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('input[name="renglones[1][precio_unitario]"]').setValue('800')

    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('ARS 1.800,00')
  })

  it('sin diferencia entre el neto y el flete del tramo no muestra la casilla de confirmación', () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: prefillViaje(),
    }) } })

    expect(wrapper.find('[data-testid="diferencia-flete-aviso"]').exists()).toBe(false)
    expect(wrapper.find('input[name="confirma_diferencia"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
  })

  it('con diferencia muestra el aviso, bloquea el envío y al confirmar se habilita y envía el campo', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: prefillViaje({ netos_por_moneda: { PES: '800.00' } }),
    }) } })

    const aviso = wrapper.get('[data-testid="diferencia-flete-aviso"]')
    expect(aviso.text()).toContain('ARS 1.000,00')
    expect(aviso.text()).toContain('ARS 800,00')
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

    const casilla = wrapper.get('[data-testid="confirmar-diferencia-flete"]')
    expect(casilla.attributes('name')).toBe('confirma_diferencia')
    expect(casilla.attributes('value')).toBe('1')
    expect(casilla.element.checked).toBe(false)
    expect(casilla.element.closest('label')).not.toBeNull()

    await casilla.setValue(true)

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
    expect(wrapper.get('input[name="confirma_diferencia"]').element.checked).toBe(true)
    expect(wrapper.get('input[name="confirma_diferencia"]').attributes('value')).toBe('1')
  })

  it('al cambiar el importe después de confirmar pide confirmar de nuevo y si coincide la casilla desaparece', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: prefillViaje({ netos_por_moneda: { PES: '800.00' } }),
    }) } })

    await wrapper.get('[data-testid="confirmar-diferencia-flete"]').setValue(true)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('input[name="renglones[0][precio_unitario]"]').setValue('900')

    expect(wrapper.get('[data-testid="diferencia-flete-aviso"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="confirmar-diferencia-flete"]').element.checked).toBe(false)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="confirmar-diferencia-flete"]').setValue(true)
    await wrapper.get('input[name="renglones[0][precio_unitario]"]').setValue('800')

    expect(wrapper.find('[data-testid="diferencia-flete-aviso"]').exists()).toBe(false)
    expect(wrapper.find('input[name="confirma_diferencia"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
  })

  it('tras un error del servidor conserva la confirmación solo si los importes no cambiaron', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: {
        referencia_externa: 'fact-formulario-1',
        viaje: '1',
        tramos: ['11'],
        confirma_diferencia: '1',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 1', cantidad: '1', precio_unitario: '900', alicuota_iva_id: '1' },
        ],
      },
      prefill: prefillViaje({ netos_por_moneda: { PES: '800.00' } }),
    }) } })

    expect(wrapper.get('[data-testid="diferencia-flete-aviso"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="confirmar-diferencia-flete"]').element.checked).toBe(true)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('input[name="renglones[0][precio_unitario]"]').setValue('950')

    expect(wrapper.get('[data-testid="confirmar-diferencia-flete"]').element.checked).toBe(false)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
  })

  it('si no hay netos para la moneda elegida no muestra la casilla y deja decidir al servidor', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: prefillViaje({ netos_por_moneda: { PES: '800.00' } }),
    }) } })

    await wrapper.get('select[name="moneda"]').setValue('DOL')

    expect(wrapper.find('[data-testid="diferencia-flete-aviso"]').exists()).toBe(false)
    expect(wrapper.find('input[name="confirma_diferencia"]').exists()).toBe(false)
  })

  it('prellena en dólares con la cotización del tramo y totales en USD', () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [14, 15],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        cliente_documento: '30-71234567-8',
        tipo_comprobante: 11,
        punto_venta: 1,
        concepto: 2,
        fecha: '2026-12-12',
        moneda: 'DOL',
        cotizacion: '1000.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 4', cantidad: '1.0000', precio_unitario: '5000.0000', alicuota_iva_id: 1 },
          { descripcion: 'Flete viaje #9 tramo 5', cantidad: '1.0000', precio_unitario: '2500.5000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    expect(wrapper.get('[data-testid="factura-viaje-prefill"]').text()).toContain('dólares')
    expect(wrapper.get('select[name="moneda"]').element.value).toBe('DOL')
    expect(wrapper.get('input[name="cotizacion"]').element.value).toBe('1000.0000')
    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('USD 7.500,50')
    expect(wrapper.get('[data-testid="total-comprobante"]').text()).toBe('USD 7.500,50')
  })

  it('convierte de dólares a pesos al cambiar la moneda y restaura al volver a dólares', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [14, 15],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        cliente_documento: '30-71234567-8',
        tipo_comprobante: 11,
        punto_venta: 1,
        concepto: 2,
        fecha: '2026-12-12',
        moneda: 'DOL',
        cotizacion: '1000.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 4', cantidad: '1.0000', precio_unitario: '5000.0000', alicuota_iva_id: 1 },
          { descripcion: 'Flete viaje #9 tramo 5', cantidad: '1.0000', precio_unitario: '2500.5000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    await wrapper.get('select[name="moneda"]').setValue('PES')

    expect(wrapper.get('input[name="renglones[0][precio_unitario]"]').element.value).toBe('5000000.0000')
    expect(wrapper.get('input[name="renglones[1][precio_unitario]"]').element.value).toBe('2500500.0000')
    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('ARS 7.500.500,00')
    expect(wrapper.get('[data-testid="total-comprobante"]').text()).toBe('ARS 7.500.500,00')

    await wrapper.get('select[name="moneda"]').setValue('DOL')

    expect(wrapper.get('input[name="renglones[0][precio_unitario]"]').element.value).toBe('5000.0000')
    expect(wrapper.get('input[name="renglones[1][precio_unitario]"]').element.value).toBe('2500.5000')
    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('USD 7.500,50')
  })

  it('usa la cotización del prefill si la del formulario no es válida al pasar a pesos', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [14],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        cliente_documento: '30-71234567-8',
        tipo_comprobante: 11,
        punto_venta: 1,
        concepto: 2,
        fecha: '2026-12-12',
        moneda: 'DOL',
        cotizacion: '1000.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 4', cantidad: '1.0000', precio_unitario: '5000.0000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    await wrapper.get('input[name="cotizacion"]').setValue('0')
    await wrapper.get('select[name="moneda"]').setValue('PES')

    expect(wrapper.get('input[name="renglones[0][precio_unitario]"]').element.value).toBe('5000000.0000')
  })

  it('regresión: un prellenado en pesos no convierte precios al cambiar de moneda', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [11, 12],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        cliente_documento: '30-71234567-8',
        tipo_comprobante: 11,
        punto_venta: 1,
        concepto: 2,
        fecha: '2026-12-12',
        moneda: 'PES',
        cotizacion: '1.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 1', cantidad: '1.0000', precio_unitario: '1000.0000', alicuota_iva_id: 1 },
          { descripcion: 'Flete viaje #9 tramo 2', cantidad: '1.0000', precio_unitario: '500.0000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    expect(wrapper.get('[data-testid="factura-viaje-prefill"]').text()).toContain('pesos')

    await wrapper.get('select[name="moneda"]').setValue('DOL')

    expect(wrapper.get('input[name="renglones[0][precio_unitario]"]').element.value).toBe('1000.0000')
    expect(wrapper.get('input[name="renglones[1][precio_unitario]"]').element.value).toBe('500.0000')
    expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('USD 1.500,00')
  })

  it('regresión: el camino old tras un error no convierte precios al cambiar de moneda', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: {
        referencia_externa: 'fact-formulario-1',
        viaje: '1',
        tramos: ['14'],
        moneda: 'DOL',
        cotizacion: '1000.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 4', cantidad: '1', precio_unitario: '5000', alicuota_iva_id: '1' },
        ],
      },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [14],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        cliente_documento: '30-71234567-8',
        tipo_comprobante: 11,
        punto_venta: 1,
        concepto: 2,
        fecha: '2026-12-12',
        moneda: 'DOL',
        cotizacion: '1000.0000',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 4', cantidad: '1.0000', precio_unitario: '5000.0000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    await wrapper.get('select[name="moneda"]').setValue('PES')

    expect(wrapper.get('input[name="renglones[0][precio_unitario]"]').element.value).toBe('5000')
  })

  it('conserva los ids de viaje y tramos cuando vuelve con un error de validación', () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: {
        referencia_externa: 'fact-formulario-1',
        viaje: '1',
        tramos: ['11', '12'],
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 1', cantidad: '1', precio_unitario: '1000', alicuota_iva_id: '1' },
        ],
      },
    }) } })

    expect(wrapper.get('input[name="viaje"]').attributes('value')).toBe('1')
    expect(wrapper.findAll('input[name="tramos[]"]')).toHaveLength(2)
    expect(wrapper.find('[data-testid="factura-viaje-prefill"]').exists()).toBe(false)
  })

  it('oculta las fechas de servicio con concepto productos', () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })

    expect(wrapper.find('[data-testid="comprobante-servicio-desde"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="comprobante-servicio-hasta"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="comprobante-vencimiento-pago"]').exists()).toBe(false)
  })

  it('muestra las tres fechas con concepto servicios y propone el período del mes', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })

    await wrapper.get('select[name="concepto"]').setValue('2')

    expect(wrapper.get('[data-testid="comprobante-servicio-desde"]').element.value).toBe('2026-12-01')
    expect(wrapper.get('[data-testid="comprobante-servicio-hasta"]').element.value).toBe('2026-12-11')
    expect(wrapper.get('[data-testid="comprobante-vencimiento-pago"]').element.value).toBe('2026-12-11')
  })

  it('no pisa las fechas que el operador ya editó al cambiar la fecha del comprobante', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })

    await wrapper.get('select[name="concepto"]').setValue('2')
    await wrapper.get('[data-testid="comprobante-servicio-hasta"]').setValue('2026-12-03')
    await wrapper.get('[data-testid="comprobante-fecha"]').setValue('2026-12-07')

    expect(wrapper.get('[data-testid="comprobante-servicio-desde"]').element.value).toBe('2026-12-01')
    expect(wrapper.get('[data-testid="comprobante-servicio-hasta"]').element.value).toBe('2026-12-03')
    expect(wrapper.get('[data-testid="comprobante-vencimiento-pago"]').element.value).toBe('2026-12-07')
  })

  it('respeta las fechas precargadas al facturar un viaje', () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: data({
      old: { referencia_externa: 'fact-formulario-1' },
      prefill: {
        viaje_id: 1,
        viaje_numero: 9,
        tramos: [11],
        cliente_id: 10,
        cliente_nombre: 'Acme S.A.',
        tipo_comprobante: 11,
        concepto: 2,
        fecha: '2026-12-12',
        fecha_servicio_desde: '2026-12-09',
        fecha_servicio_hasta: '2026-12-10',
        fecha_vencimiento_pago: '2026-12-12',
        moneda: 'PES',
        renglones: [
          { descripcion: 'Flete viaje #9 tramo 1', cantidad: '1.0000', precio_unitario: '1000.0000', alicuota_iva_id: 1 },
        ],
      },
    }) } })

    expect(wrapper.get('[data-testid="comprobante-servicio-desde"]').element.value).toBe('2026-12-09')
    expect(wrapper.get('[data-testid="comprobante-servicio-hasta"]').element.value).toBe('2026-12-10')
    expect(wrapper.get('[data-testid="comprobante-vencimiento-pago"]').element.value).toBe('2026-12-12')
  })

  const conCliente = (oldOverrides = {}) => data({
    old: {
      referencia_externa: 'fact-formulario-1',
      cliente_id: '10',
      cliente_nombre: 'Acme S.A.',
      cliente_documento: '30-71234567-8',
      renglones: [{ descripcion: 'Servicio de transporte', cantidad: '1', precio_unitario: '100', alicuota_iva_id: '1' }],
      ...oldOverrides,
    },
  })

  it('al elegir dólares el tipo de cambio queda vacío y bloquea hasta ingresar una tasa real', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: conCliente() } })

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('select[name="moneda"]').setValue('DOL')

    expect(wrapper.get('[data-testid="comprobante-cotizacion"]').element.value).toBe('')
    expect(wrapper.find('[data-testid="cotizacion-invalida"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="comprobante-cotizacion"]').setValue('1.0000')

    expect(wrapper.find('[data-testid="cotizacion-invalida"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="comprobante-cotizacion"]').setValue('1180,50')

    expect(wrapper.find('[data-testid="cotizacion-invalida"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
  })

  it('el reenvío tras un error conserva la cotización vacía en moneda extranjera y bloquea', () => {
    const wrapper = mount(ComprobanteFormPage, {
      props: { data: conCliente({ moneda: 'DOL', cotizacion: '' }) },
    })

    expect(wrapper.get('select[name="moneda"]').element.value).toBe('DOL')
    expect(wrapper.get('[data-testid="comprobante-cotizacion"]').element.value).toBe('')
    expect(wrapper.find('[data-testid="cotizacion-invalida"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
  })

  it('el editor enriquecido viaja en los hidden de descripción y observaciones', async () => {
    const wrapper = mount(ComprobanteFormPage, {
      props: {
        data: conCliente({
          observaciones: '<u>Conforme</u>',
          renglones: [{ descripcion: '<strong>Servicio</strong>', cantidad: '1', precio_unitario: '100', alicuota_iva_id: '1' }],
        }),
      },
    })

    expect(wrapper.get('input[name="renglones[0][descripcion]"]').element.value).toBe('<strong>Servicio</strong>')
    expect(wrapper.get('input[name="observaciones"]').element.value).toBe('<u>Conforme</u>')

    const editor = wrapper.get('[data-testid="renglon-0-descripcion-editor"]')
    editor.element.innerHTML = '<b>Servicio</b><script>alert(1)</script> nuevo'
    await editor.trigger('input')
    await wrapper.vm.$nextTick()

    expect(wrapper.get('input[name="renglones[0][descripcion]"]').element.value).toBe('<strong>Servicio</strong> nuevo')

    const observaciones = wrapper.get('[data-testid="comprobante-observaciones-editor"]')
    observaciones.element.innerHTML = '<i>Nota</i>'
    await observaciones.trigger('input')
    await wrapper.vm.$nextTick()

    expect(wrapper.get('input[name="observaciones"]').element.value).toBe('<em>Nota</em>')
  })

  it('un renglón sin descripción o de más de 5000 caracteres no permite enviar', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: conCliente() } })
    const editor = wrapper.get('[data-testid="renglon-0-descripcion-editor"]')

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

    editor.element.innerHTML = '<br><strong> </strong>'
    await editor.trigger('input')
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

    editor.element.innerHTML = 'a'.repeat(5001)
    await editor.trigger('input')
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="renglon-0-descripcion-contador"]').text()).toContain('5001 / 5000')
  })

  it('la barra de herramientas existe y no rompe sin execCommand (jsdom)', async () => {
    const wrapper = mount(ComprobanteFormPage, { props: { data: conCliente() } })

    for (const comando of ['negrita', 'cursiva', 'subrayado']) {
      const button = wrapper.get(`[data-testid="renglon-0-descripcion-${comando}"]`)
      expect(button.attributes('aria-label')).toBeDefined()
      await button.trigger('click')
    }

    await wrapper.get('[data-testid="renglon-0-descripcion-tamano"]').setValue('18')

    expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
  })

  describe('Factura E (tipo 19)', () => {
    it('al elegir Factura E fuerza DOL, pide los parámetros una vez y precarga la cotización', async () => {
      const fetchMock = mockExportFetch()
      const wrapper = mount(ComprobanteFormPage, { props: { data: data({ alicuotas: [] }) } })

      expect(wrapper.find('[data-testid="exportacion-panel"]').exists()).toBe(false)

      await wrapper.get('[data-testid="comprobante-tipo"]').setValue('19')
      await flushPromises()

      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(fetchMock.mock.calls[0][0]).toBe('/mantenimiento/facturacion/exportacion/parametros')
      expect(fetchMock.mock.calls[0][1]).toMatchObject({
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      })
      expect(wrapper.get('select[name="moneda"]').element.value).toBe('DOL')
      expect(wrapper.get('select[name="moneda"]').findAll('option')).toHaveLength(1)
      expect(wrapper.get('[data-testid="comprobante-cotizacion"]').element.value).toBe('1191.7390')
      expect(wrapper.find('[data-testid="exportacion-panel"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="exportacion-tipo-expo"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="exportacion-forma-pago"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="exportacion-incoterms"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="exportacion-idioma"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="exportacion-permiso"]').exists()).toBe(false)
      expect(wrapper.find('select[name="renglones[0][alicuota_iva_id]"]').exists()).toBe(false)
      expect(wrapper.find('[name="renglones[0][alicuota_iva_id]"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="sin-alicuotas"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('USD 200,00')
      expect(wrapper.get('[data-testid="iva-total"]').text()).toBe('USD 0,00')
      expect(wrapper.get('[data-testid="total-comprobante"]').text()).toBe('USD 200,00')

      await wrapper.get('[data-testid="comprobante-tipo"]').setValue('11')
      await wrapper.get('[data-testid="comprobante-tipo"]').setValue('19')
      await flushPromises()

      expect(fetchMock).toHaveBeenCalledTimes(1)
    })

    it('precarga exportación, renglones y cotización del portal tras un error de validación', async () => {
      mockExportFetch()
      const wrapper = mount(ComprobanteFormPage, {
        props: {
          data: data({
            alicuotas: [],
            old: {
              referencia_externa: 'fact-formulario-1',
              cliente_id: '20',
              cliente_nombre: 'Foreign Corp',
              cliente_documento: '5000000',
              tipo_comprobante: '19',
              moneda: 'DOL',
              cotizacion: '',
              exportacion: {
                tipo_expo: '1',
                forma_pago: 'Transferencia',
                incoterms: 'FOB',
                incoterms_ds: 'Free On Board',
                idioma_cbte: '2',
                fecha_pago: '',
                permiso_existente: 'N',
              },
              renglones: [{
                descripcion: 'Mercadería',
                cantidad: '2',
                precio_unitario: '100',
                alicuota_iva_id: '',
                umed: '7',
                codigo_exportacion: 'EXPO-01',
                bonificacion: '10.00',
              }],
            },
          }),
        },
      })
      await flushPromises()

      expect(wrapper.get('select[name="moneda"]').element.value).toBe('DOL')
      expect(wrapper.get('[data-testid="comprobante-cotizacion"]').element.value).toBe('1191.7390')
      expect(wrapper.get('[data-testid="exportacion-tipo-expo"]').element.value).toBe('1')
      expect(wrapper.get('[data-testid="exportacion-forma-pago"]').element.value).toBe('Transferencia')
      expect(wrapper.get('[data-testid="exportacion-incoterms"]').element.value).toBe('FOB')
      expect(wrapper.get('[data-testid="exportacion-incoterms-ds"]').element.value).toBe('Free On Board')
      expect(wrapper.get('[data-testid="exportacion-idioma"]').element.value).toBe('2')
      expect(wrapper.get('[data-testid="exportacion-permiso"]').element.value).toBe('N')
      expect(wrapper.find('[data-testid="exportacion-fecha-pago"]').exists()).toBe(false)
      expect(wrapper.get('select[name="renglones[0][umed]"]').element.value).toBe('7')
      expect(wrapper.get('input[name="renglones[0][codigo_exportacion]"]').element.value).toBe('EXPO-01')
      expect(wrapper.get('input[name="renglones[0][bonificacion]"]').element.value).toBe('10.00')
      expect(wrapper.get('[data-testid="neto-total"]').text()).toBe('USD 190,00')
      expect(wrapper.get('[data-testid="iva-total"]').text()).toBe('USD 0,00')
      expect(wrapper.get('[data-testid="total-comprobante"]').text()).toBe('USD 190,00')
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

      await wrapper.get('input[name="renglones[0][bonificacion]"]').setValue('-5')
      expect(wrapper.find('[data-testid="renglon-0-bonificacion-error"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
      await wrapper.get('input[name="renglones[0][bonificacion]"]').setValue('10.00')

      await wrapper.get('select[name="renglones[0][umed]"]').setValue('')
      expect(wrapper.find('[data-testid="renglon-0-umed-error"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
      await wrapper.get('select[name="renglones[0][umed]"]').setValue('7')
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
    })

    it('no pisa una cotización existente con la del portal', async () => {
      mockExportFetch()
      const wrapper = mount(ComprobanteFormPage, {
        props: {
          data: data({
            alicuotas: [],
            old: {
              referencia_externa: 'fact-formulario-1',
              cliente_id: '20',
              cliente_nombre: 'Foreign Corp',
              tipo_comprobante: '19',
              moneda: 'DOL',
              cotizacion: '1180.0000',
              exportacion: { tipo_expo: '1', forma_pago: 'Transferencia', incoterms: 'FOB', incoterms_ds: 'Free On Board', idioma_cbte: '1', permiso_existente: 'N' },
              renglones: [{ descripcion: 'Mercadería', cantidad: '1', precio_unitario: '100', umed: '7' }],
            },
          }),
        },
      })
      await flushPromises()

      expect(wrapper.get('[data-testid="comprobante-cotizacion"]').element.value).toBe('1180.0000')
    })

    it('si fallan los parámetros muestra el error, permite reintentar y no pisa la cotización editada', async () => {
      const fetchMock = vi.fn()
        .mockResolvedValueOnce({ ok: false, status: 422, json: async () => ({ message: 'Portal de exportación no disponible' }) })
        .mockResolvedValueOnce({ ok: true, status: 200, json: async () => exportParamsPayload })
      vi.stubGlobal('fetch', fetchMock)
      const wrapper = mount(ComprobanteFormPage, { props: { data: data({ alicuotas: [] }) } })

      await wrapper.get('[data-testid="comprobante-tipo"]').setValue('19')
      await flushPromises()

      expect(wrapper.get('[data-testid="exportacion-error"]').text()).toContain('Portal de exportación no disponible')
      expect(wrapper.find('[data-testid="exportacion-reintentar"]').exists()).toBe(true)
      expect(wrapper.get('input[name="renglones[0][umed]"]').attributes('type')).toBe('number')

      const cotizacion = wrapper.get('[data-testid="comprobante-cotizacion"]')
      expect(cotizacion.element.value).toBe('')
      await cotizacion.setValue('1200')
      expect(wrapper.find('[data-testid="cotizacion-invalida"]').exists()).toBe(false)

      await wrapper.get('[data-testid="exportacion-reintentar"]').trigger('click')
      await flushPromises()

      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(wrapper.find('[data-testid="exportacion-error"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="comprobante-cotizacion"]').element.value).toBe('1200')
      expect(wrapper.find('select[name="renglones[0][umed]"]').exists()).toBe(true)
    })

    it('habilita el cliente de exportación, muestra el receptor y completa el incoterm', async () => {
      mockExportFetch()
      const wrapper = mount(ComprobanteFormPage, {
        props: {
          data: data({
            alicuotas: [],
            old: {
              referencia_externa: 'fact-formulario-1',
              tipo_comprobante: '19',
              moneda: 'DOL',
              cotizacion: '',
              renglones: [{ descripcion: 'Servicio', cantidad: '1', precio_unitario: '100', umed: '7' }],
            },
          }),
        },
      })
      await flushPromises()
      const autocomplete = wrapper.findComponent(AutocompleteSelect)

      autocomplete.vm.$emit('update:modelValue', 20)
      autocomplete.vm.$emit('select', clienteExteriorOption({ puedeFacturarExportacion: false }))
      await wrapper.vm.$nextTick()

      expect(wrapper.find('[data-testid="cliente-exportacion-bloqueado"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="cliente-exportacion-maestros-link"]').attributes('href')).toBe('/mantenimiento/viajes/maestros#clientes')
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
      expect(wrapper.get('[data-testid="exportacion-receptor-pais"]').text()).toContain('Paraguay')
      expect(wrapper.get('[data-testid="exportacion-receptor-domicilio"]').text()).toBe('Av. Siempre Viva 123')
      expect(wrapper.get('[data-testid="exportacion-receptor-identificador"]').text()).toContain('CUIT país 80012345678')

      autocomplete.vm.$emit('select', clienteExteriorOption())
      await wrapper.vm.$nextTick()
      expect(wrapper.find('[data-testid="cliente-exportacion-bloqueado"]').exists()).toBe(false)

      await wrapper.get('[data-testid="exportacion-tipo-expo"]').setValue('1')
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()
      expect(wrapper.find('[data-testid="exportacion-incoterms-error"]').exists()).toBe(true)

      await wrapper.get('[data-testid="exportacion-forma-pago"]').setValue('Transferencia')
      await wrapper.get('[data-testid="exportacion-incoterms"]').setValue('FOB')

      expect(wrapper.get('[data-testid="exportacion-incoterms-ds"]').element.value)
        .toBe('Free On Board (Incoterms 2020)'.slice(0, 20))
      expect(wrapper.get('[data-testid="exportacion-permiso"]').element.value).toBe('N')
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

      await wrapper.get('[data-testid="exportacion-tipo-expo"]').setValue('2')
      expect(wrapper.find('[data-testid="exportacion-permiso"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="exportacion-fecha-pago"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

      await wrapper.get('[data-testid="exportacion-fecha-pago"]').setValue('2026-12-10')
      expect(wrapper.find('[data-testid="exportacion-fecha-pago-error"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeDefined()

      await wrapper.get('[data-testid="exportacion-fecha-pago"]').setValue('2026-12-12')
      expect(wrapper.find('[data-testid="exportacion-fecha-pago-error"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()

      await wrapper.get('[data-testid="exportacion-tipo-expo"]').setValue('1')
      expect(wrapper.find('[data-testid="exportacion-fecha-pago"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="exportacion-permiso"]').element.value).toBe('N')
      expect(wrapper.get('[data-testid="autorizar-comprobante"]').attributes('disabled')).toBeUndefined()
    })

    it('al salir de Factura E los campos de exportación salen del DOM y vuelve la alícuota', async () => {
      mockExportFetch()
      const wrapper = mount(ComprobanteFormPage, { props: { data: data() } })

      await wrapper.get('[data-testid="comprobante-tipo"]').setValue('19')
      await flushPromises()

      const exportInputs = () => wrapper.findAll('input, select')
        .filter((element) => (element.attributes('name') ?? '').startsWith('exportacion['))

      expect(wrapper.find('[data-testid="exportacion-panel"]').exists()).toBe(true)
      expect(exportInputs().length).toBeGreaterThan(0)
      expect(wrapper.find('select[name="renglones[0][alicuota_iva_id]"]').exists()).toBe(false)
      expect(wrapper.find('input[name="renglones[0][umed]"]').exists()).toBe(false)

      await wrapper.get('[data-testid="comprobante-tipo"]').setValue('11')

      expect(wrapper.find('[data-testid="exportacion-panel"]').exists()).toBe(false)
      expect(exportInputs()).toHaveLength(0)
      expect(wrapper.find('select[name="renglones[0][alicuota_iva_id]"]').exists()).toBe(true)
      expect(wrapper.find('input[name="renglones[0][umed]"]').exists()).toBe(false)
    })
  })
})
