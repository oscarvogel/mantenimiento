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
})
