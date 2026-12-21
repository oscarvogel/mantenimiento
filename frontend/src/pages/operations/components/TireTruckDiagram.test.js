import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TireTruckDiagram from './TireTruckDiagram.vue'

const position = (eje, lado, lugar, overrides = {}) => ({
  eje,
  lado,
  lugar,
  label: `Eje ${eje} · ${lado === 'I' ? 'izquierdo' : 'derecho'} · ${lugar === 'S' ? 'simple' : lugar === 'E' ? 'exterior' : 'interior'}`,
  withinLayout: true,
  outsideLayout: false,
  occupied: false,
  tire: null,
  ...overrides,
})

const unit = (overrides = {}) => ({
  id: 10,
  label: 'AB123CD · M10',
  isTrailer: false,
  canRegisterReading: true,
  layout: { 1: 'SIMPLE', 2: 'DOBLE' },
  positions: [
    position(1, 'I', 'S', {
      occupied: true,
      tire: { id: 50, number: 'TSA 100', status: 'NUEVA', statusLabel: 'Nueva', url: '/neumaticos/50' },
    }),
    position(1, 'D', 'S'),
    position(2, 'I', 'E'),
    position(2, 'I', 'I'),
    position(2, 'D', 'I'),
    position(2, 'D', 'E', {
      occupied: true,
      tire: { id: 51, number: 'TSA 101', status: 'MEDIO_USO', statusLabel: '1/2 uso', url: '/neumaticos/51' },
    }),
    position(4, 'I', 'E', {
      withinLayout: false,
      outsideLayout: true,
      occupied: true,
      tire: { id: 52, number: 'TSA 102', status: 'REPARADO', statusLabel: 'Reparado', url: '/neumaticos/52' },
    }),
  ],
  ...overrides,
})

const mountDiagram = (overrides = {}, props = {}) => mount(TireTruckDiagram, {
  props: { unit: unit(overrides), canAssign: true, ...props },
})

const wheel = (wrapper, key) => wrapper.find(`[data-position="${key}"]`)
const side = (wrapper, axle, lado) => wrapper.find(`[data-axle="${axle}"][data-side="${lado}"]`)

describe('TireTruckDiagram', () => {
  it('muestra frente arriba, lados, cabina, ejes y leyenda en el camión', () => {
    const wrapper = mountDiagram()

    expect(wrapper.text()).toContain('Frente')
    expect(wrapper.text()).toContain('Izquierdo')
    expect(wrapper.text()).toContain('Derecho')
    expect(wrapper.text()).toContain('Cabina')
    expect(wrapper.text()).toContain('Eje 1')
    expect(wrapper.text()).toContain('Eje 2')
    expect(wrapper.text()).toContain('Vista desde arriba · el frente está arriba · izquierdo y derecho son los del vehículo')
    expect(wrapper.text()).not.toContain('Enganche')
  })

  it('en el semi no dibuja cabina y marca el frente como enganche', () => {
    const wrapper = mountDiagram({ isTrailer: true, layout: { 1: 'DOBLE' }, positions: [position(1, 'I', 'E'), position(1, 'I', 'I'), position(1, 'D', 'E'), position(1, 'D', 'I')] })

    expect(wrapper.text()).toContain('Frente')
    expect(wrapper.text()).toContain('Enganche')
    expect(wrapper.text()).not.toContain('Cabina')
  })

  it('eje simple tiene una rueda por lado y eje doble dos por lado en orden exterior→interior a la izquierda e interior→exterior a la derecha', () => {
    const wrapper = mountDiagram()

    expect(side(wrapper, 1, 'I').findAll('[data-position]').map((item) => item.attributes('data-position')))
      .toEqual(['1-I-S'])
    expect(side(wrapper, 1, 'D').findAll('[data-position]').map((item) => item.attributes('data-position')))
      .toEqual(['1-D-S'])

    expect(side(wrapper, 2, 'I').findAll('[data-position]').map((item) => item.attributes('data-position')))
      .toEqual(['2-I-E', '2-I-I'])
    expect(side(wrapper, 2, 'D').findAll('[data-position]').map((item) => item.attributes('data-position')))
      .toEqual(['2-D-I', '2-D-E'])

    expect(wheel(wrapper, '2-I-E').text()).toContain('Ext.')
    expect(wheel(wrapper, '2-I-I').text()).toContain('Int.')
    expect(wheel(wrapper, '2-D-I').text()).toContain('Int.')
    expect(wheel(wrapper, '2-D-E').text()).toContain('Ext.')
    expect(wheel(wrapper, '1-D-S').text()).toContain('Simple')
  })

  it('rueda libre es un botón accesible que emite assign con la posición elegida', async () => {
    const wrapper = mountDiagram()
    const free = wheel(wrapper, '1-D-S')

    expect(free.element.tagName).toBe('BUTTON')
    expect(free.attributes('type')).toBe('button')
    expect(free.attributes('aria-label')).toBe('Asignar neumático en Eje 1, derecho, simple')
    expect(free.text()).toContain('Libre')
    expect(free.text()).toContain('Asignar')
    expect(free.classes()).toContain('min-h-11')

    await free.trigger('click')

    expect(wrapper.emitted('assign')).toHaveLength(1)
    expect(wrapper.emitted('assign')[0][0]).toMatchObject({ eje: 1, lado: 'D', lugar: 'S' })
  })

  it('rueda ocupada muestra número y enlaza a la ficha, sin ser botón de asignar', () => {
    const wrapper = mountDiagram()
    const occupied = wheel(wrapper, '1-I-S')

    expect(occupied.element.tagName).toBe('A')
    expect(occupied.attributes('href')).toBe('/neumaticos/50')
    expect(occupied.attributes('aria-label')).toBe('Eje 1, izquierdo, simple: neumático TSA 100, ver ficha')
    expect(occupied.text()).toContain('TSA 100')
    expect(occupied.text()).toContain('Nueva')
    expect(occupied.text()).toContain('Ver ficha')
    expect(occupied.find('button').exists()).toBe(false)
    expect(occupied.classes()).toContain('min-h-11')
  })

  it('rueda ocupada con número largo no desborda y sin URL se muestra como contenedor sin enlace', () => {
    const wrapper = mountDiagram({
      positions: [
        position(1, 'I', 'S', {
          occupied: true,
          tire: { id: 50, number: 'TSA-1234567890-EXTREMADAMENTE-LARGO', status: 'NUEVA', statusLabel: 'Nueva', url: '/neumaticos/50' },
        }),
        position(1, 'D', 'S', {
          occupied: true,
          tire: { id: 51, number: 'TSA 200', status: 'NUEVA', statusLabel: 'Nueva', url: null },
        }),
      ],
    })

    const withUrl = wheel(wrapper, '1-I-S')
    expect(withUrl.find('.break-words').text()).toContain('TSA-1234567890-EXTREMADAMENTE-LARGO')
    expect(withUrl.text()).toContain('Ver ficha')

    const withoutUrl = wheel(wrapper, '1-D-S')
    expect(withoutUrl.element.tagName).toBe('DIV')
    expect(withoutUrl.attributes('href')).toBeUndefined()
    expect(withoutUrl.text()).toContain('TSA 200')
    expect(withoutUrl.text()).not.toContain('Ver ficha')
    expect(withoutUrl.find('a').exists()).toBe(false)
    expect(withoutUrl.find('button').exists()).toBe(false)
  })

  it('sin canAssign las ruedas libres no son botones y no aparece Asignar', () => {
    const wrapper = mountDiagram({}, { canAssign: false })
    const free = wheel(wrapper, '1-D-S')

    expect(free.element.tagName).toBe('DIV')
    expect(free.text()).toContain('Libre')
    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('Asignar')
    expect(wheel(wrapper, '1-I-S').element.tagName).toBe('A')
  })

  it('posición fuera de configuración va en el bloque de aviso y no como rueda asignable', () => {
    const wrapper = mountDiagram()

    expect(wheel(wrapper, '4-I-E').exists()).toBe(false)
    const block = wrapper.find('section[aria-label="Fuera de la configuración de ejes"]')
    expect(block.exists()).toBe(true)
    expect(block.text()).toContain('Fuera de la configuración de ejes')
    expect(block.text()).toContain('Eje 4 · izquierdo · exterior')
    expect(block.text()).toContain('TSA 102')
    expect(block.find('a[href="/neumaticos/52"]').text()).toContain('Ver ficha')
    expect(block.find('button').exists()).toBe(false)
  })

  it('si no hay posiciones fuera de configuración no muestra el bloque de aviso', () => {
    const wrapper = mountDiagram({
      positions: [
        position(1, 'I', 'S'),
        position(1, 'D', 'S'),
        position(2, 'I', 'E'),
        position(2, 'I', 'I'),
        position(2, 'D', 'I'),
        position(2, 'D', 'E'),
      ],
    })

    expect(wrapper.find('section[aria-label="Fuera de la configuración de ejes"]').exists()).toBe(false)
  })

  it('usa grid fluido sin anchos fijos para caber en móvil', () => {
    const wrapper = mountDiagram()

    expect(wrapper.find('.grid').classes().join(' ')).toContain('minmax(0,1fr)')
  })

  it('centra el esquema con ancho máximo y aclara las abreviaturas de la leyenda', () => {
    const wrapper = mountDiagram()
    const root = wrapper.find('[role="group"]')

    expect(root.classes()).toEqual(expect.arrayContaining(['mx-auto', 'w-full', 'max-w-md']))
    expect(wrapper.text()).toContain('· Ext. = exterior · Int. = interior')
  })
})
