import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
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
  },
  ...overrides,
})

describe('página de emisión de comprobantes', () => {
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
})
