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
})
