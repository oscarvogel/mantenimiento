import { describe, expect, it } from 'vitest'
import { applyChatSseBlock } from './chatSse.js'

const initialState = (streamingText = '') => ({
  streamingText,
  content: streamingText,
  pendingTools: [],
  error: '',
  done: false,
})

describe('ChatWidget SSE final', () => {
  it('reemplaza el texto acumulado por chunks con el contenido saneado del evento final', () => {
    let state = initialState()
    let result = applyChatSseBlock('event: chunk\ndata: Ver link: [Ir a viajes](https://mal', state)
    expect(result.changed).toBe(true)
    state = result.state
    result = applyChatSseBlock('event: chunk\ndata: .example/viajes)', state)
    state = result.state
    expect(state.streamingText).toContain('https://mal.example/viajes')

    result = applyChatSseBlock('event: final\ndata: Ver link: Ir a viajes', state)
    state = result.state
    expect(state.content).toBe('Ver link: Ir a viajes')
    expect(state.streamingText).toBe('Ver link: Ir a viajes')

    result = applyChatSseBlock('event: done\ndata: ', state)
    expect(result.state.done).toBe(true)
    expect(result.state.content).toBe('Ver link: Ir a viajes')
  })

  it('interpreta los saltos de línea escapados del evento final', () => {
    const result = applyChatSseBlock(
      'event: final\ndata: Paso 1\\nPaso 2',
      initialState('Paso 1 roto'),
    )

    expect(result.state.content).toBe('Paso 1\nPaso 2')
    expect(result.state.streamingText).toBe('Paso 1\nPaso 2')
  })

  it('interpreta el evento suggestions con las acciones rapidas del turno', () => {
    const result = applyChatSseBlock(
      'event: suggestions\ndata: ["Ver planes de OJG526","Órdenes de trabajo de OJG526"]',
      initialState(),
    )

    expect(result.changed).toBe(true)
    expect(result.state.suggestions).toEqual(['Ver planes de OJG526', 'Órdenes de trabajo de OJG526'])
  })

  it('sin evento final mantiene el comportamiento previo al llegar done', () => {
    let state = initialState()
    state = applyChatSseBlock('event: chunk\ndata: Hola', state).state
    const result = applyChatSseBlock('event: done\ndata: ', state)

    expect(result.state.content).toBe('Hola')
    expect(result.state.done).toBe(true)
  })
})
