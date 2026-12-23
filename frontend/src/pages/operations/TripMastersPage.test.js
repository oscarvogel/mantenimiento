import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import TripMastersPage from './TripMastersPage.vue'

const clienteCompleto = {
  id: 10,
  nombre: 'Acme S.A.',
  identificacion_fiscal: '30712345678',
  identificacion_fiscal_tipo: 80,
  condicion_iva_receptor_id: 1,
  telefono: '3764-111111',
  email: 'acme@example.test',
  activo: 1,
  updateUrl: '/viajes/maestros/clientes/10',
  statusUrl: '/viajes/maestros/clientes/10/estado',
}

const clienteHistorico = {
  id: 11,
  nombre: 'Cliente Histórico',
  identificacion_fiscal: 'CUIT/ID 30-123',
  identificacion_fiscal_tipo: null,
  condicion_iva_receptor_id: null,
  telefono: null,
  email: null,
  activo: 1,
  updateUrl: '/viajes/maestros/clientes/11',
  statusUrl: '/viajes/maestros/clientes/11/estado',
}

const data = (overrides = {}) => ({
  catalogs: {
    clientes: { label: 'Clientes', items: [clienteCompleto, clienteHistorico] },
    domicilios: { label: 'Domicilios de clientes', items: [] },
    'tipos-carga': { label: 'Tipos de carga', items: [] },
    cotizaciones: { label: 'Cotizaciones', items: [] },
  },
  currencies: [],
  countries: [],
  employees: [],
  liquidationDefault: null,
  canEdit: true,
  // Como lo expone el controlador: código de ARCA => etiqueta (fuente única).
  tiposDocumento: { 80: 'CUIT', 96: 'DNI', 99: 'Otro' },
  condicionesIva: {
    1: 'Responsable Inscripto',
    4: 'Exento',
    5: 'Consumidor Final',
    6: 'Monotributo',
  },
  urls: {
    create: '/viajes/maestros',
    exchangeRates: '/viajes/maestros/cotizaciones',
    liquidationDefault: '/viajes/maestros/liquidaciones/default',
  },
  csrf: { name: 'csrf_test_name', hash: 'hash' },
  flash: {},
  ...overrides,
})

describe('Maestros de Viajes · datos fiscales del cliente', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('muestra tipo de documento, condición de IVA y el estado listo para facturar', () => {
    const wrapper = mount(TripMastersPage, { props: { data: data() }, attachTo: document.body })

    expect(wrapper.text()).toContain('Tipo de documento')
    expect(wrapper.text()).toContain('CUIT')
    expect(wrapper.text()).toContain('Condición de IVA')
    expect(wrapper.text()).toContain('Responsable Inscripto')
    expect(wrapper.get('[data-testid="cliente-fiscal-estado"]').text()).toContain('Listo para facturar')
  })

  it('un cliente histórico sin tipo ni condición figura incompleto para facturar', async () => {
    const wrapper = mount(TripMastersPage, { props: { data: data() }, attachTo: document.body })

    const botones = wrapper.findAll('button')
    const botonHistorico = botones.find((boton) => boton.text().includes('Cliente Histórico'))
    expect(botonHistorico).toBeDefined()
    await botonHistorico.trigger('click')

    expect(wrapper.get('[data-testid="cliente-fiscal-estado"]').text()).toContain('Incompleto para facturar')
    expect(wrapper.text()).toContain('Sin definir')
  })

  it('el formulario de edición ofrece los selects fiscales con «Sin definir»', async () => {
    const wrapper = mount(TripMastersPage, { props: { data: data() }, attachTo: document.body })

    await wrapper.findAll('button').find((boton) => boton.text() === 'Editar').trigger('click')

    const tipoSelect = document.querySelector('select[name="identificacion_fiscal_tipo"]')
    const condicionSelect = document.querySelector('select[name="condicion_iva_receptor_id"]')
    expect(tipoSelect).not.toBeNull()
    expect(condicionSelect).not.toBeNull()
    expect(tipoSelect.querySelector('option[value=""]').textContent).toBe('Sin definir')
    expect(condicionSelect.querySelector('option[value=""]').textContent).toBe('Sin definir')
    expect(tipoSelect.textContent).toContain('DNI')
    expect(condicionSelect.textContent).toContain('Monotributo')
    // El cliente seleccionado (el completo) entra con sus valores cargados.
    expect(tipoSelect.value).toBe('80')
    expect(condicionSelect.value).toBe('1')
  })

  it('envía siempre las cinco claves de exportación al editar un cliente', async () => {
    const wrapper = mount(TripMastersPage, { props: { data: data() }, attachTo: document.body })

    await wrapper.findAll('button').find((boton) => boton.text() === 'Editar').trigger('click')

    for (const key of [
      'pais_exportacion_codigo',
      'pais_exportacion_nombre',
      'domicilio_exportacion',
      'cuit_pais_cliente',
      'id_impositivo_extranjero',
    ]) {
      const inputs = document.querySelectorAll(`input[name="${key}"]`)
      expect(inputs).toHaveLength(1)
      expect(inputs[0].value).toBe('')
    }
  })

  it('muestra los campos y el bloque de exportación cuando el cliente es del exterior (condición 9)', async () => {
    const clienteExterior = {
      ...clienteCompleto,
      id: 20,
      nombre: 'Foreign Corp',
      condicion_iva_receptor_id: 9,
      pais_exportacion_codigo: '5',
      pais_exportacion_nombre: 'Paraguay',
      domicilio_exportacion: 'Av. Siempre Viva 123',
      cuit_pais_cliente: '80012345678',
      id_impositivo_extranjero: 'RUC-99',
      updateUrl: '/viajes/maestros/clientes/20',
      statusUrl: '/viajes/maestros/clientes/20/estado',
    }
    const datos = data()
    datos.catalogs = { ...datos.catalogs, clientes: { label: 'Clientes', items: [clienteExterior] }, domicilios: { label: 'Domicilios de clientes', items: [] } }
    datos.condicionesIva = { ...datos.condicionesIva, 9: 'Cliente del Exterior' }
    const wrapper = mount(TripMastersPage, { props: { data: datos }, attachTo: document.body })

    expect(wrapper.get('[data-testid="cliente-exportacion"]').text()).toContain('Paraguay')
    expect(wrapper.get('[data-testid="cliente-exportacion"]').text()).toContain('Av. Siempre Viva 123')

    await wrapper.findAll('button').find((boton) => boton.text() === 'Editar').trigger('click')

    const esperados = {
      pais_exportacion_codigo: ['5', 10],
      pais_exportacion_nombre: ['Paraguay', 100],
      domicilio_exportacion: ['Av. Siempre Viva 123', 300],
      cuit_pais_cliente: ['80012345678', 11],
      id_impositivo_extranjero: ['RUC-99', 50],
    }
    for (const [key, [value, maxlength]] of Object.entries(esperados)) {
      const inputs = document.querySelectorAll(`input[name="${key}"]`)
      expect(inputs).toHaveLength(1)
      expect(inputs[0].value).toBe(value)
      expect(inputs[0].getAttribute('maxlength')).toBe(String(maxlength))
    }
  })

  it('conserva los datos de exportación existentes al editar solo el nombre', async () => {
    const clienteConExportacion = {
      ...clienteCompleto,
      pais_exportacion_codigo: '5',
      pais_exportacion_nombre: 'Paraguay',
      domicilio_exportacion: 'Ruta 1',
      cuit_pais_cliente: '80012345678',
      id_impositivo_extranjero: 'RUC-1',
    }
    const datos = data()
    datos.catalogs = { ...datos.catalogs, clientes: { label: 'Clientes', items: [clienteConExportacion] }, domicilios: { label: 'Domicilios de clientes', items: [] } }
    const wrapper = mount(TripMastersPage, { props: { data: datos }, attachTo: document.body })

    await wrapper.findAll('button').find((boton) => boton.text() === 'Editar').trigger('click')

    const nombre = document.querySelector('input[name="nombre"]')
    nombre.value = 'Acme Renombrada'
    nombre.dispatchEvent(new Event('input'))

    expect(document.querySelectorAll('input[name="pais_exportacion_codigo"]')).toHaveLength(1)
    expect(document.querySelector('input[name="pais_exportacion_codigo"]').value).toBe('5')
    expect(document.querySelector('input[name="pais_exportacion_nombre"]').value).toBe('Paraguay')
    expect(document.querySelector('input[name="domicilio_exportacion"]').value).toBe('Ruta 1')
    expect(document.querySelector('input[name="cuit_pais_cliente"]').value).toBe('80012345678')
    expect(document.querySelector('input[name="id_impositivo_extranjero"]').value).toBe('RUC-1')
    expect(document.querySelector('input[name="nombre"]').value).toBe('Acme Renombrada')
  })

  it('muestra los campos de exportación al elegir la condición de IVA 9 en el alta', async () => {
    const datos = data()
    datos.condicionesIva = { ...datos.condicionesIva, 9: 'Cliente del Exterior' }
    const wrapper = mount(TripMastersPage, { props: { data: datos }, attachTo: document.body })

    expect(wrapper.find('[data-testid="cliente-exportacion"]').exists()).toBe(false)

    await wrapper.findAll('button').find((boton) => boton.text() === 'Nuevo cliente').trigger('click')
    expect(document.querySelector('input[name="pais_exportacion_codigo"]')).not.toBeNull()
    expect(document.querySelector('label input[name="pais_exportacion_codigo"]')).toBeNull()

    const condicionSelect = document.querySelector('select[name="condicion_iva_receptor_id"]')
    condicionSelect.value = '9'
    condicionSelect.dispatchEvent(new Event('change'))
    await wrapper.vm.$nextTick()

    expect(document.querySelector('label input[name="pais_exportacion_codigo"]')).not.toBeNull()
    expect(document.querySelector('input[name="pais_exportacion_nombre"]')).not.toBeNull()
  })
})
