import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

describe('ChatWidget', () => {
  beforeEach(() => {
    window.localStorage.clear()
    document.body.dataset.baseUrl = '/'
    vi.clearAllMocks()
    vi.resetModules()
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ conversation: { id: 123 } }),
    }))
  })

  const mountWidget = async (baseUrl) => {
    document.body.dataset.baseUrl = baseUrl
    const { default: ChatWidget } = await import('../../src/pages/operations/components/ChatWidget.vue')
    return mount(ChatWidget, {
      global: {
        stubs: {
          ChatMessage: true,
          ChatVoiceButton: true,
        },
      },
    })
  }

  it('usa base_url en entorno local', async () => {
    const wrapper = await mountWidget('/')

    expect(wrapper.get('button[title="Abrir asistente IA"] img').attributes('src')).toContain('/assets/brand/chatbot/robot-fab.svg')

    await wrapper.get('button[title="Abrir asistente IA"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="chat-robot"]').exists()).toBe(true)
    expect(fetch).toHaveBeenCalledWith(
      '/mantenimiento/chatbot/conversaciones',
      expect.objectContaining({ method: 'POST' }),
    )
  })

  it('usa base_url del despliegue productivo en subdirectorio', async () => {
    const wrapper = await mountWidget('/mantenimiento/')

    await wrapper.get('button[title="Abrir asistente IA"]').trigger('click')
    await flushPromises()

    expect(fetch).toHaveBeenCalledWith(
      '/mantenimiento/mantenimiento/chatbot/conversaciones',
      expect.objectContaining({ method: 'POST' }),
    )
  })
  it('muestra una sola fila de acciones rapidas del briefing', async () => {
    vi.stubGlobal('fetch', vi.fn()
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({ conversation: { id: 123 } }),
      })
      .mockResolvedValue({
        ok: true,
        json: async () => ({
          briefing: {
            headline: 'Hay temas críticos que requieren atención',
            hasAttention: true,
            unread: 3,
            counts: { critical: 1, warning: 1, info: 1 },
            items: [],
            moreCount: 0,
            suggestions: ['Mostrame lo crítico', 'Ver vencimientos pendientes'],
          },
        }),
      }))

    const wrapper = await mountWidget('/')
    await wrapper.get('button[title="Abrir asistente IA"]').trigger('click')
    await flushPromises()

    expect(wrapper.findAll('[data-testid="chat-quick-actions"]')).toHaveLength(1)
    expect(wrapper.text().match(/Mostrame lo crítico/g) ?? []).toHaveLength(1)
    expect(wrapper.text().match(/Ver vencimientos pendientes/g) ?? []).toHaveLength(1)
  })

  it('las sugerencias del turno reemplazan a las del briefing hasta el turno siguiente', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url) => {
      if (String(url).includes('/mensajes')) {
        return {
          ok: true,
          json: async () => ({
            messages: [{ role: 'assistant', content: 'El equipo OJG526 está activo.' }],
            suggestions: ['Ver planes de OJG526', 'Órdenes de trabajo de OJG526'],
          }),
        }
      }
      if (String(url).includes('/briefing')) {
        return {
          ok: true,
          json: async () => ({
            briefing: {
              headline: 'Hay temas críticos que requieren atención',
              hasAttention: true,
              unread: 3,
              counts: { critical: 1, warning: 1, info: 1 },
              items: [],
              moreCount: 0,
              suggestions: ['Mostrame lo crítico', 'Ver vencimientos pendientes'],
            },
          }),
        }
      }
      return { ok: true, json: async () => ({ conversation: { id: 123 } }) }
    }))

    const wrapper = await mountWidget('/')
    await wrapper.get('button[title="Abrir asistente IA"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Mostrame lo crítico')

    await wrapper.get('#chat-message-input').setValue('¿Cómo está OJG526?')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const chips = wrapper.get('[data-testid="chat-quick-actions"]')
    expect(chips.text()).toContain('Ver planes de OJG526')
    expect(chips.text()).toContain('Órdenes de trabajo de OJG526')
    expect(chips.text()).not.toContain('Mostrame lo crítico')
  })

  it.each([['Confirmar', 'confirm'], ['Cancelar', 'cancel'], ['Corregir', 'correct']])(
    '%s transmite solo el identificador y la decisión', async (label, action) => {
      const id = 'a'.repeat(64)
      const wrapper = await mountWidget('/')
      await wrapper.get('button[title="Abrir asistente IA"]').trigger('click')
      await flushPromises()
      fetch.mockImplementation(async url => ({
        ok: true,
        json: async () => url.endsWith('/mensajes') ? {
          pendingToolCalls: [
            { name: 'legacy', arguments: { secret: true } },
            { confirmation_id: id, status: 'PENDIENTE', preview: { summary: 'Revisión de prueba' }, arguments: { extra: true } },
          ],
        } : { confirmation_id: id, status: action === 'confirm' ? 'EJECUTADA' : 'CANCELADA' },
      }))
      await wrapper.get('#chat-message-input').setValue('Prueba')
      await wrapper.get('form').trigger('submit')
      await flushPromises()
      expect(wrapper.text()).not.toContain('legacy')
      const button = wrapper.findAll('button').find(item => item.text() === label)
      await button.trigger('click')
      await flushPromises()
      const calls = fetch.mock.calls.filter(([url]) => url.endsWith('/confirmar'))
      expect(calls).toHaveLength(1)
      expect([...calls[0][1].body]).toEqual([['confirmation_id', id], ['action', action]])
      expect(wrapper.text()).not.toContain('Revisión de prueba')
      wrapper.unmount()
    },
  )
})
