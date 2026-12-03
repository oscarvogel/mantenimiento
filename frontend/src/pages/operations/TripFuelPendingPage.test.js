import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TripFuelPendingPage from './TripFuelPendingPage.vue'

const data = (overrides = {}) => ({
  loads: [
    {
      id: 90,
      viaje_numero: 7,
      viaje_estado: 'FINALIZADO',
      tractor: 'AA111AA',
      sucursal: 'Central',
      litros: 100,
      fecha: '2026-11-14 08:00:00',
      estacion: null,
      comprobante: null,
      url: '/viajes/operativos/7',
    },
  ],
  summary: { loads: 1, trips: 1, liters: 100 },
  currencies: [
    { code: 'ARS', label: 'Peso argentino', rate: 1 },
    { code: 'USD', label: 'Dólar', rate: 1 },
  ],
  links: { save: '/viajes/operativos/combustible-sin-precio', trips: '/viajes/operativos' },
  csrf: { name: 'csrf_test_name', hash: 'abc' },
  ...overrides,
})

const mountPage = (overrides = {}) => mount(TripFuelPendingPage, { props: { data: data(overrides) } })
const confirmation = (wrapper) => wrapper.find('input[name="confirma_cotizacion_uno[90]"]')

describe('TripFuelPendingPage', () => {
  it('no pide confirmación en pesos ni muestra cotización', () => {
    const wrapper = mountPage()

    expect(wrapper.find('input[name="cotizacion[90]"]').exists()).toBe(false)
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
    expect(confirmation(wrapper).element.value).toBe('0')
  })

  it('pide confirmar una cotización 1 en moneda extranjera y la envía', async () => {
    const wrapper = mountPage()

    await wrapper.find('select[name="moneda[90]"]').setValue('USD')
    expect(wrapper.find('input[name="cotizacion[90]"]').element.value).toBe('1')
    expect(confirmation(wrapper).element.value).toBe('0')

    const checkbox = wrapper.find('input[type="checkbox"]')
    expect(checkbox.exists()).toBe(true)
    await checkbox.setValue(true)
    expect(confirmation(wrapper).element.value).toBe('1')
  })

  it('no pide confirmación cuando la cotización es distinta de 1', async () => {
    const wrapper = mountPage()

    await wrapper.find('select[name="moneda[90]"]').setValue('USD')
    await wrapper.find('input[name="cotizacion[90]"]').setValue('290')

    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
    expect(confirmation(wrapper).element.value).toBe('0')
  })
})
