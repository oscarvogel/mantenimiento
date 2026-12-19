import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ChatMessage from '../../src/pages/operations/components/ChatMessage.vue'

describe('ChatMessage', () => {
  it('renderiza enlaces Markdown sin duplicar el origen', () => {
    const href = 'https://vogelconsultoria.com.ar/mantenimiento/mantenimiento/equipos/37'
    const wrapper = mount(ChatMessage, {
      props: {
        message: { role: 'assistant', content: `Ver [detalle](${href})` },
      },
    })

    const link = wrapper.get('a')
    expect(link.attributes('href')).toBe(href)
    expect(link.text()).toBe('detalle')
    expect(link.classes()).toContain('underline')
    expect(wrapper.text()).toContain('Ver detalle')
    expect(wrapper.html()).not.toContain(`http://localhost${href}`)
  })

  it('convierte una URL relativa en un enlace seguro', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: { role: 'assistant', content: 'Ver /mantenimiento/planes?estado=VENCIDO' },
      },
    })

    expect(wrapper.get('a').attributes('href')).toBe(`${window.location.origin}/mantenimiento/planes?estado=VENCIDO`)
  })

  it('corrige enlaces antiguos de planes cuando la app vive en subdirectorio', () => {
    window.history.pushState({}, '', '/mantenimiento/dashboard')
    const wrapper = mount(ChatMessage, {
      props: {
        message: { role: 'assistant', content: `[planes](${window.location.origin}/mantenimiento/planes?estado=VENCIDO)` },
      },
    })

    expect(wrapper.get('a').attributes('href')).toBe(`${window.location.origin}/mantenimiento/mantenimiento/planes?estado=VENCIDO`)
  })

  it('renderiza como boton el enlace que ocupa su propia linea', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: 'Texto previo.\n\n[Ir a empleados y choferes](https://vogelconsultoria.com.ar/mantenimiento/mantenimiento/empleados)',
        },
      },
    })

    const link = wrapper.get('a')
    expect(link.classes()).toContain('bg-primary')
    expect(link.classes()).not.toContain('underline')
  })

  it('renderiza como botones los enlaces de una linea de acciones separados por un punto medio', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: '[Ver ficha del equipo](https://vogelconsultoria.com.ar/mantenimiento/mantenimiento/equipos/37) · [Ver planes](https://vogelconsultoria.com.ar/mantenimiento/mantenimiento/planes?equipo=37)',
        },
      },
    })

    const links = wrapper.findAll('a')
    expect(links).toHaveLength(2)
    for (const link of links) {
      expect(link.classes()).toContain('bg-primary')
      expect(link.classes()).not.toContain('underline')
    }
  })
})
