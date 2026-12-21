import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import TireAssemblyPage from './TireAssemblyPage.vue'

const data = (overrides = {}) => ({
  csrf: { name: 'csrf_test', hash: 'abc' },
  canOperate: true,
  selectedTractorId: 10,
  oldInput: {},
  urls: {
    index: '/neumaticos/armado',
    assign: '/neumaticos/armado/asignar',
    configure: '/neumaticos/armado/configuracion',
    registry: '/neumaticos',
    masters: '/neumaticos/maestros',
  },
  camiones: [
    { id: 10, branchId: 1, label: 'AB123CD · M10', plate: 'AB123CD', code: 'M10', kmActual: 125000, controlsKm: true },
    { id: 20, branchId: 1, label: 'ZZ999ZZ · M20', plate: 'ZZ999ZZ', code: 'M20', kmActual: null, controlsKm: true },
  ],
  unidades: [
    {
      id: 10,
      label: 'AB123CD · M10',
      branchId: 1,
      branchName: 'Oberá',
      kmActual: 125000,
      controlsKm: true,
      canRegisterReading: true,
      readingFromTractor: false,
      readingKm: 125000,
      isTrailer: false,
      configured: false,
      layout: { 1: 'SIMPLE', 2: 'DOBLE', 3: 'DOBLE' },
      positions: [
        {
          eje: 1, lado: 'I', lugar: 'S', label: 'Eje 1 · izquierdo · simple', withinLayout: true, outsideLayout: false, occupied: true,
          tire: { id: 50, number: 'TSA 100', status: 'NUEVA', statusLabel: 'Nueva', url: '/neumaticos/50' },
        },
        {
          eje: 1, lado: 'D', lugar: 'S', label: 'Eje 1 · derecho · simple', withinLayout: true, outsideLayout: false, occupied: false, tire: null,
        },
        {
          eje: 4, lado: 'I', lugar: 'E', label: 'Eje 4 · izquierdo · exterior', withinLayout: false, outsideLayout: true, occupied: true,
          tire: { id: 51, number: 'TSA 101', status: 'MEDIO_USO', statusLabel: '1/2 uso', url: '/neumaticos/51' },
        },
      ],
    },
    {
      id: 11,
      label: 'CC789DD · SEM-1',
      branchId: 1,
      branchName: 'Oberá',
      kmActual: null,
      controlsKm: true,
      canRegisterReading: true,
      readingFromTractor: false,
      readingKm: null,
      isTrailer: true,
      configured: true,
      layout: { 1: 'DOBLE', 2: 'DOBLE', 3: 'DOBLE' },
      positions: [
        {
          eje: 1, lado: 'I', lugar: 'E', label: 'Eje 1 · izquierdo · exterior', withinLayout: true, outsideLayout: false, occupied: false, tire: null,
        },
        {
          eje: 1, lado: 'D', lugar: 'E', label: 'Eje 1 · derecho · exterior', withinLayout: true, outsideLayout: false, occupied: true,
          tire: { id: 52, number: 'TSA 102', status: 'REPARADO', statusLabel: 'Reparado', url: '/neumaticos/52' },
        },
      ],
    },
  ],
  disponibles: [
    { id: 60, number: 'TSA 200', status: 'NUEVA', statusLabel: 'Nueva', branchId: 1, branchName: 'Oberá' },
    { id: 61, number: 'TSA 201', status: 'REPARADO', statusLabel: 'Reparado', branchId: 2, branchName: 'Posadas' },
  ],
  ...overrides,
})

const mountPage = (overrides = {}) => mount(TireAssemblyPage, { props: { data: data(overrides) }, attachTo: document.body })
const positionCell = (wrapper, key) => wrapper.find(`[data-position="${key}"]`)
const outsideBlock = (wrapper, unitId) => unitCard(wrapper, unitId).find('section[aria-label="Fuera de la configuración de ejes"]')
const unitCard = (wrapper, id) => wrapper.find(`section[aria-labelledby="tire-unit-${id}"]`)
const dialog = () => document.querySelector('[role="dialog"]')
const hidden = (name) => dialog().querySelector(`input[type="hidden"][name="${name}"]`)?.value
const type = async (element, value) => {
  element.value = value
  element.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}
const press = async (element, key) => {
  element.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
  await nextTick()
}

afterEach(() => {
  document.body.innerHTML = ''
})

describe('TireAssemblyPage', () => {
  it('sin camiones avisa que no hay camiones activos', () => {
    const wrapper = mountPage({ camiones: [], selectedTractorId: null, unidades: [], disponibles: [] })

    expect(wrapper.text()).toContain('No hay camiones activos en tus sucursales para armar.')
    expect(wrapper.find('form[aria-label="Elegir camión"]').exists()).toBe(false)
  })

  it('sin camión elegido muestra el selector GET con los camiones activos', () => {
    const wrapper = mountPage({ selectedTractorId: null, unidades: [], disponibles: [] })

    const form = wrapper.find('form[aria-label="Elegir camión"]')
    expect(form.attributes('method')).toBe('get')
    expect(form.attributes('action')).toBe('/neumaticos/armado')
    const select = form.find('select[name="camion"]')
    expect(select.findAll('option').map((option) => option.text())).toEqual(['Elegí un camión', 'AB123CD · M10', 'ZZ999ZZ · M20'])
    expect(form.find('button[type="submit"]').text()).toBe('Ver armado')
    expect(wrapper.text()).toContain('Elegí un camión y presioná «Ver armado»')
  })

  it('muestra el camión y sus semis con posiciones ocupadas, libres y fuera de configuración', () => {
    const wrapper = mountPage()

    const truck = unitCard(wrapper, 10)
    const semi = unitCard(wrapper, 11)
    expect(truck.text()).toContain('Camión')
    expect(truck.text()).toContain('AB123CD · M10')
    expect(truck.text()).toContain('Oberá')
    expect(truck.text()).toContain('125.000 km')
    expect(truck.text()).toContain('Configuración sugerida (sin guardar)')
    expect(semi.text()).toContain('Semi')
    expect(semi.text()).toContain('CC789DD · SEM-1')
    expect(semi.text()).toContain('Configuración guardada')
    expect(semi.text()).toContain('sin datos')

    expect(positionCell(truck, '1-I-S').text()).toContain('TSA 100')
    expect(positionCell(truck, '1-I-S').text()).toContain('Nueva')
    expect(positionCell(truck, '1-I-S').element.tagName).toBe('A')
    expect(positionCell(truck, '1-I-S').find('a').exists()).toBe(false)
    expect(positionCell(truck, '1-I-S').attributes('href')).toBe('/neumaticos/50')
    expect(positionCell(truck, '1-I-S').text()).toContain('Ver ficha')
    expect(positionCell(truck, '1-I-S').find('button').exists()).toBe(false)
    expect(positionCell(truck, '1-D-S').text()).toContain('Libre')
    expect(positionCell(truck, '1-D-S').element.tagName).toBe('BUTTON')
    expect(positionCell(truck, '1-D-S').text()).toContain('Asignar')
    expect(positionCell(truck, '4-I-E').exists()).toBe(false)
    const outside = outsideBlock(wrapper, 10)
    expect(outside.text()).toContain('Fuera de la configuración de ejes')
    expect(outside.text()).toContain('Eje 4 · izquierdo · exterior')
    expect(outside.find('button').exists()).toBe(false)
    expect(outside.find('a[href="/neumaticos/51"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Frente')
    expect(wrapper.text()).toContain('Izquierdo')
    expect(wrapper.text()).toContain('Derecho')
    expect(wrapper.text()).toContain('Eje 3')
    expect(wrapper.text()).toContain('Vista desde arriba · el frente está arriba · izquierdo y derecho son los del vehículo')
    expect(wrapper.text()).not.toContain('Extraer')
  })

  it('dibuja el esquema del semi con sus propios ejes y el frente en el enganche', () => {
    const wrapper = mountPage()
    const semi = unitCard(wrapper, 11)

    expect(semi.text()).toContain('Frente')
    expect(semi.text()).toContain('Enganche')
    expect(semi.text()).not.toContain('Cabina')
    expect(semi.text()).toContain('Eje 1')
    expect(semi.text()).toContain('Eje 3')
    expect(semi.text()).not.toContain('Eje 4')
    expect(positionCell(semi, '1-I-E').element.tagName).toBe('BUTTON')
    expect(positionCell(semi, '1-D-E').element.tagName).toBe('A')
    expect(positionCell(semi, '1-D-E').attributes('href')).toBe('/neumaticos/52')
  })

  it('avisa cuando el camión no tiene semirremolque enganchado y no muestra el aviso si hay un semi', () => {
    const payloadWithSemi = data()
    const withSemi = mount(TireAssemblyPage, { props: { data: payloadWithSemi }, attachTo: document.body })
    expect(withSemi.text()).not.toContain('Sin semirremolque enganchado')

    const payloadWithoutSemi = data({ unidades: [data().unidades[0]] })
    const withoutSemi = mount(TireAssemblyPage, { props: { data: payloadWithoutSemi }, attachTo: document.body })
    expect(withoutSemi.text()).toContain('Sin semirremolque enganchado')
  })

  it('sin permiso de operar muestra la grilla y la configuración en solo lectura', () => {
    const wrapper = mountPage({ canOperate: false })

    expect(wrapper.text()).not.toContain('Configurar ejes')
    expect(wrapper.text()).not.toContain('Asignar')
    expect(wrapper.text()).toContain('Eje 1: Simple')
    expect(wrapper.text()).toContain('Eje 2: Doble')
    expect(positionCell(wrapper, '1-I-S').text()).toContain('TSA 100')
    expect(positionCell(wrapper, '1-D-S').text()).toContain('Libre')
    expect(positionCell(wrapper, '1-D-S').element.tagName).not.toBe('BUTTON')
    expect(wrapper.findAll('button').some((button) => button.text().includes('Asignar'))).toBe(false)
  })

  it('despliega el editor de ejes por unidad y arma el POST con CSRF', async () => {
    const wrapper = mountPage()
    const truck = unitCard(wrapper, 10)

    await truck.findAll('button').find((button) => button.text().includes('Configurar ejes')).trigger('click')

    const form = truck.find('form')
    expect(form.attributes('method')).toBe('post')
    expect(form.attributes('action')).toBe('/neumaticos/armado/configuracion')
    expect(form.find('input[name="csrf_test"]').element.value).toBe('abc')
    expect(form.find('input[name="camion_id"]').element.value).toBe('10')
    expect(form.find('input[name="equipo_id"]').element.value).toBe('10')
    expect(form.find('select[name="cantidad_ejes"]').element.value).toBe('3')
    expect(form.findAll('select[name^="tipo_eje_"]').map((select) => select.attributes('name')))
      .toEqual(['tipo_eje_1', 'tipo_eje_2', 'tipo_eje_3'])
    expect(form.find('select[name="tipo_eje_1"]').element.value).toBe('SIMPLE')
    expect(form.find('select[name="tipo_eje_2"]').element.value).toBe('DOBLE')

    const count = form.find('select[name="cantidad_ejes"]')
    count.element.value = '4'
    count.element.dispatchEvent(new Event('change', { bubbles: true }))
    await nextTick()

    expect(form.findAll('select[name^="tipo_eje_"]')).toHaveLength(4)
    expect(form.find('select[name="tipo_eje_4"]').element.value).toBe('DOBLE')
  })

  it('abre el modal de asignación con los datos de la posición y el formulario nativo', async () => {
    const wrapper = mountPage()
    const free = positionCell(wrapper, '1-D-S')

    await free.trigger('click')

    expect(dialog()).not.toBeNull()
    expect(dialog().textContent).toContain('Asignar en AB123CD · M10 · Eje 1 · derecho · simple')
    const form = dialog().querySelector('form')
    expect(form.getAttribute('method')).toBe('post')
    expect(form.getAttribute('action')).toBe('/neumaticos/armado/asignar')
    expect(hidden('camion_id')).toBe('10')
    expect(hidden('equipo_id')).toBe('10')
    expect(hidden('eje')).toBe('1')
    expect(hidden('lado')).toBe('D')
    expect(hidden('lugar')).toBe('S')
    expect(form.querySelector('input[name="csrf_test"]').value).toBe('abc')
    expect(dialog().querySelector('#tire-assign-km').value).toBe('125000')
    expect(dialog().querySelector('input[name="fecha"]')).toBeNull()
    expect(dialog().textContent).toContain('registra una lectura de km')
    expect(dialog().textContent).toContain('salida')
    expect(dialog().textContent).toContain('sucursal')

    const combo = dialog().querySelector('input[role="combobox"]')
    combo.focus()
    await nextTick()
    await type(combo, 'TSA 200')
    expect([...document.querySelectorAll('[role="option"]')].map((option) => option.textContent.trim()))
      .toEqual(['TSA 200 · Nueva · Oberá'])
    await press(combo, 'Enter')
    expect(hidden('neumatico_id')).toBe('60')
  })

  it('el km editado en la unidad llega precargado al modal', async () => {
    const wrapper = mountPage()
    const kmInput = wrapper.find('#tire-unit-km-10')
    expect(kmInput.element.value).toBe('125000')
    kmInput.element.value = '130500'
    kmInput.element.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()

    await positionCell(wrapper, '1-D-S').trigger('click')

    expect(dialog().querySelector('#tire-assign-km').value).toBe('130500')
  })

  it('sin neumáticos disponibles lo explica en la pantalla y en el modal sin selector mudo', async () => {
    const wrapper = mountPage({ disponibles: [] })

    expect(wrapper.text()).toContain('No hay neumáticos disponibles para asignar en tus sucursales.')
    await positionCell(wrapper, '1-D-S').trigger('click')

    expect(dialog().textContent).toContain('No hay neumáticos disponibles para asignar en tus sucursales.')
    expect(dialog().querySelector('input[role="combobox"]')).toBeNull()
    expect([...dialog().querySelectorAll('button')].map((button) => button.textContent.trim())).toEqual(['Volver'])
  })

  it('una unidad cuyo tipo no controla km avisa y no ofrece asignar', () => {
    const payload = data()
    payload.unidades[0].controlsKm = false
    payload.unidades[0].canRegisterReading = false
    payload.unidades[0].readingFromTractor = false
    payload.unidades[0].readingKm = null
    const wrapper = mount(TireAssemblyPage, { props: { data: payload }, attachTo: document.body })

    const truck = unitCard(wrapper, 10)
    expect(truck.text()).toContain('Esta unidad no controla km y no hay un camión donde registrar la lectura: no se puede asignar.')
    expect(truck.find('#tire-unit-km-10').attributes('disabled')).toBeDefined()
    expect(truck.findAll('button').some((button) => button.text().includes('Asignar'))).toBe(false)
    expect(positionCell(truck, '1-D-S').text()).toContain('Libre')
    expect(positionCell(truck, '1-D-S').element.tagName).not.toBe('BUTTON')
    expect(positionCell(unitCard(wrapper, 11), '1-I-E').element.tagName).toBe('BUTTON')
    expect(positionCell(unitCard(wrapper, 11), '1-I-E').text()).toContain('Asignar')
  })

  it('un semi con readingFromTractor y readingKm nulo deja vacío el km aunque tenga kmActual', () => {
    const payload = data()
    payload.unidades[1].kmActual = 50000
    payload.unidades[1].readingFromTractor = true
    payload.unidades[1].readingKm = null
    const wrapper = mount(TireAssemblyPage, { props: { data: payload }, attachTo: document.body })

    expect(unitCard(wrapper, 11).find('#tire-unit-km-11').element.value).toBe('')
  })

  it('un semi sin control de km usa el km del camión, precargado, y el modal explica la lectura en el camión', async () => {
    const payload = data()
    payload.unidades[1].controlsKm = false
    payload.unidades[1].canRegisterReading = true
    payload.unidades[1].readingFromTractor = true
    payload.unidades[1].readingKm = 125000
    const wrapper = mount(TireAssemblyPage, { props: { data: payload }, attachTo: document.body })

    const semi = unitCard(wrapper, 11)
    expect(semi.text()).toContain('Km del camión')
    expect(semi.text()).toContain('El semi no tiene odómetro propio: la lectura se registra en el camión al asignar.')
    expect(semi.text()).not.toContain('no hay un camión donde registrar la lectura')
    const kmInput = semi.find('#tire-unit-km-11')
    expect(kmInput.element.value).toBe('125000')
    expect(kmInput.attributes('disabled')).toBeUndefined()

    const free = positionCell(semi, '1-I-E')
    expect(free.element.tagName).toBe('BUTTON')
    expect(free.text()).toContain('Asignar')
    await free.trigger('click')

    expect(dialog()).not.toBeNull()
    expect(dialog().textContent).toContain('la lectura de km se registra en el camión')
    expect(dialog().querySelector('#tire-assign-km').value).toBe('125000')
    expect(hidden('equipo_id')).toBe('11')
  })

  it('reabre el modal con los valores rechazados por el servidor', () => {
    mountPage({
      oldInput: { camion_id: '10', equipo_id: '10', neumatico_id: '60', km: '130500', eje: '1', lado: 'D', lugar: 'S' },
    })

    expect(dialog()).not.toBeNull()
    expect(dialog().textContent).toContain('Asignar en AB123CD · M10 · Eje 1 · derecho · simple')
    expect(hidden('neumatico_id')).toBe('60')
    expect(dialog().querySelector('#tire-assign-km').value).toBe('130500')
  })

  it('reabre el editor de ejes con lo cargado cuando el servidor rechazó la configuración', () => {
    const wrapper = mountPage({
      oldInput: { camion_id: '10', equipo_id: '11', cantidad_ejes: '4', tipo_eje_1: 'DOBLE', tipo_eje_2: 'SIMPLE', tipo_eje_3: 'DOBLE', tipo_eje_4: 'SIMPLE' },
    })

    const form = unitCard(wrapper, 11).find('form')
    expect(form.exists()).toBe(true)
    expect(form.find('select[name="cantidad_ejes"]').element.value).toBe('4')
    expect(form.find('select[name="tipo_eje_2"]').element.value).toBe('SIMPLE')
    expect(form.find('select[name="tipo_eje_4"]').element.value).toBe('SIMPLE')
  })
})
