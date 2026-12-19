import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ChatbotPage from '../../src/pages/operations/ChatbotPage.vue'
import { readChatStream } from '../../src/pages/operations/components/chatSse.js'

const button = (page, text) => page.findAll('button').find(b => b.text() === text)
const json = data => ({ ok: true, json: async () => data })
const base = '/mantenimiento/chatbot'
const mountPage = (data = {}) => mount(ChatbotPage, {
  props: { data: { home: '/inicio', base, types: ['equipo'], canViewUsage: true, ...data } },
  global: { stubs: { ChatVoiceButton: true, ChatRobot: true } },
})

describe('Centro de Operaciones', () => {
  beforeEach(() => {
    localStorage.clear()
    let drafts = []
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
      if (url.includes('/espacio')) return json({ conversations: [{ id: 5, title: 'Turno' }], drafts })
      if (url.endsWith('/conversaciones')) return json({ conversation: { id: 5 } })
      if (url.endsWith('/conversaciones/nombre')) return json({ title: options.body.get('title') })
      if (url.endsWith('/briefing')) return json({ briefing: { suggestions: ['Ver pendientes'] } })
      if (url.endsWith('/consumo')) return json({ provider: 'minimax', model: 'Modelo', own_key: true, items: [
        { created_at: '2026-12-18 08:00:00', status: 'ok', tokens: 358, cost: null },
      ] })
      if (url.endsWith('/resolver')) return json({ status: 'ambiguous', candidates: [{ id: 4, label: 'Camión · #4' }] })
      if (url.endsWith('/borradores')) {
        drafts = [{ id: 9, revision: 1, conversacion_id: 5, contenido: options.body.get('content'), estado: options.body.get('state') }]
        return json({ screen_events: [{ type: 'refresh', target: 'drafts' }] })
      }
      if (url.includes('/historial')) return json({ messages: [] })
      throw new Error(url)
    }))
  })
  afterEach(() => vi.unstubAllGlobals())

  it('renombra la conversación activa y deja las sugerencias fuera del historial', async () => {
    const page = mountPage()
    await flushPromises()
    expect(page.get('[data-testid="chat-quick-actions"]').element.closest('[role="log"]')).toBeNull()
    await page.get('[aria-label="Cambiar nombre de la conversación"]').trigger('click')
    const field = page.get('[aria-label="Nombre de la conversación"]')
    await field.setValue('  Mantenimiento sur  ')
    await field.element.form.dispatchEvent(new Event('submit', { cancelable: true }))
    await flushPromises()
    expect(page.get('h2').text()).toBe('Mantenimiento sur')
    expect(page.get('aside').text()).toContain('Mantenimiento sur')
    page.unmount()
  })

  it('muestra el esqueleto durante una consulta lenta', async () => {
    const page = mountPage()
    await flushPromises()
    let finish
    fetch.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    const field = page.get('#chat-message-input')
    await field.setValue('Estado')
    await field.trigger('keydown.enter')
    await flushPromises()
    expect(page.get('[data-testid="chat-loading"]').text()).toContain('Preparando respuesta')
    finish({ ok: false, status: 429 })
    await flushPromises()
    expect(page.find('[data-testid="chat-loading"]').exists()).toBe(false)
    expect(field.element.value).toBe('Estado')
    page.unmount()
  })

  it('guarda y recupera un pendiente sin llamar al proveedor', async () => {
    const page = mountPage()
    await flushPromises()
    expect(page.findAll('#chat-message-input')).toHaveLength(1)
    expect(page.get('a').attributes('href')).toBe('/inicio')
    await page.get('#chat-message-input').setValue('Consultar prioridades')
    await button(page, 'Dejar pendiente').trigger('click')
    await flushPromises()
    expect(page.get('#chat-message-input').element.value).toBe('')
    await button(page, 'Retomar').trigger('click')
    await flushPromises()
    expect(page.get('#chat-message-input').element.value).toBe('Consultar prioridades')
    expect(fetch.mock.calls.some(([url]) => url.includes('/mensajes'))).toBe(false)
    page.unmount()
  })

  it('espera la elección explícita y distingue costo desconocido de tokens', async () => {
    const page = mountPage()
    await flushPromises()
    await page.get('[aria-label="Referencia"]').setValue('Camión')
    await page.get('aside form').trigger('submit')
    await flushPromises()
    expect(page.get('#chat-message-input').element.value).toBe('')
    await button(page, 'Camión · #4').trigger('click')
    expect(page.get('#chat-message-input').element.value).toContain('Camión · #4')
    await button(page, 'Consumo y proveedor').trigger('click')
    await flushPromises()
    expect(page.text()).toContain('Sin calcular')
    expect(page.text()).toContain('358')
    expect(page.find('input[type=password]').exists()).toBe(false)
    page.unmount()
  })

  it('oculta Consumo y proveedor cuando el usuario no es administrador', async () => {
    const page = mountPage({ canViewUsage: false })
    await flushPromises()
    expect(page.findAll('button').some(b => b.text() === 'Consumo y proveedor')).toBe(false)
    expect(fetch.mock.calls.some(([url]) => String(url).includes('/consumo'))).toBe(false)
    page.unmount()
  })

  it('muestra las tablas controladas por el servidor y no repite el widget', async () => {
    const page = mountPage()
    await flushPromises()
    const payload = { title: 'Última lectura', columns: ['Km'], rows: [{ cells: ['12500'], url: 'https://untrusted.example/registro' }] }
    fetch.mockImplementationOnce(async () => ({
      ok: true,
      body: new ReadableStream({ start(controller) {
        controller.enqueue(new TextEncoder().encode('event: tables\ndata: ' + JSON.stringify([payload]) + '\n\nevent: final\ndata: Listo\n\nevent: done\ndata: \n\n'))
        controller.close()
      } }),
    }))
    await page.get('#chat-message-input').setValue('Consultar kilometraje')
    await page.get('#chat-message-input').element.form.dispatchEvent(new Event('submit', { cancelable: true }))
    await flushPromises()
    expect(page.get('table').text()).toContain('12500')
    expect(page.find('td a').exists()).toBe(false)
    expect(page.findAll('[role="log"]')).toHaveLength(1)
    page.unmount()
  })

  it('recompone bloques SSE fragmentados y conserva la respuesta final', async () => {
    const chunks = ['event: chunk\ndata: Buen\n\nevent: chu', 'nk\ndata:  día\n\nevent: final\ndata: Buen día.\n\nevent: done\ndata: \n\n']
    const stream = new ReadableStream({ start(controller) {
      for (const part of chunks) controller.enqueue(new TextEncoder().encode(part))
      controller.close()
    } })
    const onText = vi.fn()
    const result = await readChatStream({ body: stream }, onText)
    expect(onText).toHaveBeenCalledWith('Buen día')
    expect(result.messages[0].content).toBe('Buen día.')
  })
})
