import { flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import TireRegistryPage from './TireRegistryPage.vue'

const tire = (id, number, extra = {}) => ({
  id,
  number,
  status: 'NUEVA',
  statusLabel: 'Nueva',
  size: '',
  year: null,
  brandName: null,
  modelName: null,
  coverTypeName: null,
  branchId: 1,
  branchName: 'Oberá',
  url: `/neumaticos/${id}`,
  ...extra,
})

const data = (overrides = {}) => ({
  csrf: { name: 'csrf_test', hash: 'abc' },
  canOperate: true,
  total: 2,
  limit: 300,
  filters: { q: '', estado: '', sucursal: null, marca: null },
  urls: { index: '/neumaticos', create: '/neumaticos', masters: '/neumaticos/maestros', quickCreate: '/neumaticos/maestros/rapido' },
  oldInput: {},
  items: [
    tire(1, 'TSA 1', { brandName: 'Michelin', modelName: 'X Multi D', size: '295/80 R22.5' }),
    tire(2, 'TSA 2', { status: 'EN_REPARACION', statusLabel: 'En reparación', branchName: 'Posadas' }),
  ],
  options: {
    branches: [{ id: 1, name: 'Oberá' }, { id: 2, name: 'Posadas' }],
    brands: [{ id: 3, name: 'Michelin' }, { id: 4, name: 'Bridgestone' }],
    models: [{ id: 5, name: 'X Multi D', brandId: 3 }, { id: 6, name: 'R168', brandId: 4 }],
    coverTypes: [{ id: 2, name: 'Lisa' }],
    statuses: [{ value: 'NUEVA', label: 'Nueva' }, { value: 'EN_REPARACION', label: 'En reparación' }],
    initialStatuses: [{ value: 'NUEVA', label: 'Nueva' }, { value: 'MEDIO_USO', label: '1/2 uso' }],
  },
  ...overrides,
})

const mountPage = (overrides = {}) => mount(TireRegistryPage, { props: { data: data(overrides) }, attachTo: document.body })
const dialog = () => document.querySelector('[role="dialog"]')
const combo = (name) => document.querySelector(`[role="dialog"] input[type="hidden"][name="${name}"]`)
  ?.closest('div.relative')?.querySelector('input[role="combobox"]')
const hidden = (name) => document.querySelector(`[role="dialog"] input[type="hidden"][name="${name}"]`)?.value

// Los combos se teleportan a `body`, fuera del contenedor del componente: se
// manejan con eventos nativos como lo haría el navegador.
const type = async (element, value) => {
  element.value = value
  element.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}
const press = async (element, key) => {
  element.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
  await nextTick()
}
const focus = async (element) => {
  element.focus()
  await nextTick()
}

const createResponse = (item) => vi.fn().mockResolvedValue({
  ok: true,
  status: 200,
  json: async () => ({ item, csrf: { name: 'csrf_test', hash: 'abc' } }),
})

afterEach(() => {
  vi.unstubAllGlobals()
  document.body.innerHTML = ''
  window.history.replaceState(null, '', '#')
})

describe('TireRegistryPage', () => {
  it('lista cada neumático con su ficha, descripción, sucursal y estado', () => {
    const wrapper = mountPage()

    const links = wrapper.findAll('ul a')
    expect(links.map((link) => link.attributes('href'))).toEqual(['/neumaticos/1', '/neumaticos/2'])
    expect(links[0].text()).toContain('Michelin · X Multi D · 295/80 R22.5')
    expect(links[1].text()).toContain('Sin marca ni medida cargadas')
    expect(links[1].text()).toContain('Posadas')
    expect(links[1].text()).toContain('En reparación')
    expect(wrapper.text()).toContain('2 neumáticos')
  })

  it('filtra por GET con los filtros que vienen del servidor', () => {
    const wrapper = mountPage({ filters: { q: 'tsa', estado: 'EN_REPARACION', sucursal: 2, marca: null } })

    const form = wrapper.find('form[method="get"]')
    expect(form.attributes('action')).toBe('/neumaticos')
    expect(form.find('input[name="q"]').element.value).toBe('tsa')
    expect(form.find('select[name="estado"]').element.value).toBe('EN_REPARACION')
    expect(form.find('select[name="sucursal"]').element.value).toBe('2')
    expect(wrapper.find('a[href="/neumaticos"]').text()).toBe('Limpiar')
  })

  it('distingue padrón vacío de búsqueda sin resultados', () => {
    expect(mountPage({ items: [], total: 0 }).text()).toContain('Todavía no hay neumáticos en el padrón.')
    expect(mountPage({ items: [], total: 0, filters: { q: 'xx', estado: '', sucursal: null, marca: null } }).text())
      .toContain('Ningún neumático coincide con los filtros.')
  })

  it('avisa cuando el padrón supera el límite que se muestra', () => {
    expect(mountPage({ total: 450 }).text()).toContain('Se muestran los primeros 2.')
  })

  it('el alta ofrece los cuatro campos como combos con autocompletado', async () => {
    const wrapper = mountPage()

    await wrapper.findAll('button').find((button) => button.text().includes('Nuevo neumático')).trigger('click')
    expect(dialog()).not.toBeNull()
    expect(['marca_id', 'modelo_id', 'tipo_cubierta_id', 'medida'].every((name) => combo(name) !== null)).toBe(true)
    expect(combo('modelo_id').disabled).toBe(true)

    await focus(combo('marca_id'))
    await type(combo('marca_id'), 'Bridg')
    await press(combo('marca_id'), 'Enter')
    expect(hidden('marca_id')).toBe('4')
    expect(hidden('modelo_id')).toBe('')
    expect(combo('modelo_id').disabled).toBe(false)

    await focus(combo('modelo_id'))
    expect([...document.querySelectorAll('[role="option"]')].map((option) => option.textContent.trim())).toEqual(['R168'])
    await press(combo('modelo_id'), 'Enter')
    expect(hidden('modelo_id')).toBe('6')

    expect(dialog().querySelector('form').getAttribute('action')).toBe('/neumaticos')
    expect(dialog().querySelector('input[name="csrf_test"]').value).toBe('abc')
  })

  it('crea la marca desde el combo y la deja seleccionada sin recargar', async () => {
    const fetchMock = createResponse({ id: 9, name: 'Nueva' })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountPage()

    await wrapper.findAll('button').find((button) => button.text().includes('Nuevo neumático')).trigger('click')
    await type(combo('marca_id'), 'Nueva')
    await press(combo('marca_id'), 'Enter')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const body = new URLSearchParams(fetchMock.mock.calls[0][1].body)
    expect(body.get('catalogo')).toBe('marcas')
    expect(body.get('nombre')).toBe('Nueva')
    expect(body.get('csrf_test')).toBe('abc')
    expect(fetchMock.mock.calls[0][0]).toBe('/neumaticos/maestros/rapido')
    expect(hidden('marca_id')).toBe('9')
    expect(combo('marca_id').value).toBe('Nueva')
  })

  it('no ofrece crear un nombre que ya existe y elige la opción real', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountPage()

    await wrapper.findAll('button').find((button) => button.text().includes('Nuevo neumático')).trigger('click')
    await focus(combo('marca_id'))
    await type(combo('marca_id'), ' michelin ')
    expect(document.body.textContent).not.toContain('Crear “')

    await press(combo('marca_id'), 'Enter')
    await flushPromises()
    expect(fetchMock).not.toHaveBeenCalled()
    expect(hidden('marca_id')).toBe('3')
  })

  it('un nombre tomado muestra el error del servidor en el combo y no duplica', async () => {
    const fetchMock = vi.fn().mockResolvedValue({
      ok: false,
      status: 422,
      json: async () => ({ error: 'Ya existe la marca "Pirelli" en la empresa.' }),
    })
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountPage()

    await wrapper.findAll('button').find((button) => button.text().includes('Nuevo neumático')).trigger('click')
    await type(combo('marca_id'), 'Pirelli')
    await press(combo('marca_id'), 'Enter')
    await flushPromises()

    expect(document.body.textContent).toContain('Ya existe la marca "Pirelli" en la empresa.')
    expect(hidden('marca_id')).toBe('')
    expect(document.querySelectorAll('[role="dialog"] [role="alert"]').length).toBeGreaterThan(0)
  })

  it('quien solo consulta no ve el alta y no puede crear maestros', () => {
    const wrapper = mountPage({ canOperate: false, oldInput: { numero: 'x' } })

    expect(wrapper.text()).not.toContain('Nuevo neumático')
    expect(dialog()).toBeNull()
  })

  it('reabre el alta con lo cargado cuando el servidor la rechazó', () => {
    mountPage({ oldInput: { numero: 'TSA 9', sucursal_id: '2', marca_id: '3', modelo_id: '5', tipo_cubierta_id: '2', medida: '275/80' } })

    expect(dialog()).not.toBeNull()
    expect(dialog().querySelector('#tire-create-number').value).toBe('TSA 9')
    expect(dialog().querySelector('#tire-create-branch').value).toBe('2')
    expect(hidden('marca_id')).toBe('3')
    expect(hidden('modelo_id')).toBe('5')
    expect(hidden('tipo_cubierta_id')).toBe('2')
    expect(hidden('medida')).toBe('275/80')
  })

  it('la medida sugiere las de la empresa y acepta una nueva sin crear un maestro', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mountPage({ options: { ...data().options, sizes: ['295/80 R22.5', '275/80'] } })

    await wrapper.findAll('button').find((button) => button.text().includes('Nuevo neumático')).trigger('click')
    await focus(combo('medida'))
    expect([...document.querySelectorAll('[role="option"]')].map((option) => option.textContent.trim())).toEqual(['295/80 R22.5', '275/80'])

    await type(combo('medida'), '315/80 R22.5')
    await press(combo('medida'), 'Enter')
    await flushPromises()

    expect(fetchMock).not.toHaveBeenCalled()
    expect(hidden('medida')).toBe('315/80 R22.5')
    expect(combo('medida').value).toBe('315/80 R22.5')
  })

  it('con una sola sucursal la deja elegida', async () => {
    const wrapper = mountPage({ options: { ...data().options, branches: [{ id: 1, name: 'Oberá' }] } })

    await wrapper.findAll('button').find((button) => button.text().includes('Nuevo neumático')).trigger('click')

    expect(dialog().querySelector('#tire-create-branch').value).toBe('1')
  })

  it('sin marcas activas lo explica y lleva a Maestros', () => {
    const wrapper = mountPage({ options: { ...data().options, brands: [] } })

    expect(wrapper.text()).toContain('Todavía no hay marcas activas.')
    expect(wrapper.find('select[name="marca"]').exists()).toBe(false)
  })

  it('dice dónde está colocado cada neumático', () => {
    const wrapper = mountPage({
      items: [tire(1, 'TSA 1', { mountedOn: 'AB123CD · M40 · Eje 2 · izquierdo · exterior' }), tire(2, 'TSA 2', { mountedOn: null })],
    })

    const rows = wrapper.findAll('ul a')
    expect(rows[0].text()).toContain('Colocado en AB123CD · M40 · Eje 2 · izquierdo · exterior')
    expect(rows[1].text()).not.toContain('Colocado en')
  })
})
