import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ChatMessage from './ChatMessage.vue'

describe('ChatMessage', () => {
  it('renderiza un link markdown absoluto sin prefijar otra base URL', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: 'Ver detalle: [Equipo](http://192.168.0.195:8090/mantenimiento/equipos/98)',
        },
      },
    })

    const link = wrapper.get('a')
    expect(link.attributes('href')).toBe('http://192.168.0.195:8090/mantenimiento/equipos/98')
    expect(link.text()).toBe('Equipo')
    expect(link.attributes('rel')).toBe('noopener noreferrer')
    expect(wrapper.html()).not.toContain('vogelconsultoria.comhttp://')
  })

  it('convierte una ruta relativa histórica usando el origin una sola vez', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: 'Ver detalle: /mantenimiento/equipos/98',
        },
      },
    })

    expect(wrapper.get('a').attributes('href')).toContain('/mantenimiento/equipos/98')
    expect(wrapper.findAll('a')).toHaveLength(1)
  })

  it('conserva negrita sin usar HTML arbitrario', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: 'El equipo **CA-EX-01** tiene 205.500 km.',
        },
      },
    })

    expect(wrapper.get('strong').text()).toBe('CA-EX-01')
    expect(wrapper.text()).toContain('205.500 km')
  })

  it('no convierte protocolos inseguros en links', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: '[Abrir](javascript:alert(1))',
        },
      },
    })

    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.text()).toContain('javascript:alert(1)')
  })

  it('rechaza una URL con dos esquemas concatenados', () => {
    const broken = 'https://demo.stg.vogelconsultoria.comhttp://192.168.0.195:8090/mantenimiento/equipos/98'
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: `Ver detalle: ${broken}`,
        },
      },
    })

    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.text()).toContain(broken)
  })

  it('renderiza como botón el enlace que ocupa su propia línea', () => {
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

  it('conserva el estilo de enlace en línea dentro del texto', () => {
    const wrapper = mount(ChatMessage, {
      props: {
        message: {
          role: 'assistant',
          content: 'Ver [detalle](https://vogelconsultoria.com.ar/mantenimiento/equipos/98) aca.',
        },
      },
    })

    expect(wrapper.get('a').classes()).toContain('underline')
    expect(wrapper.get('a').classes()).not.toContain('bg-primary')
  })
})
