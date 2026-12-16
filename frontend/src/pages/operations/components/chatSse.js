/**
 * Lectura de bloques SSE del chatbot y reducción de estado del mensaje en curso.
 *
 * `event: final` reemplaza todo el texto acumulado por chunks (incluido lo que
 * el backend saneó, por ejemplo URLs no permitidas) antes de `done`.
 */
export function parseChatSseBlock(block) {
  let event = 'message'
  let data = ''
  for (const line of block.split('\n')) {
    if (line.startsWith('event:')) {
      event = line.slice(6).trim()
    } else if (line.startsWith('data:')) {
      data += (data ? '\n' : '') + line.slice(5).trim()
    }
  }
  return { event, data }
}

export function unescapeChatSseData(data) {
  return data.replace(/\\r/g, '\r').replace(/\\n/g, '\n')
}

export function applyChatSseBlock(block, current) {
  const { event, data } = parseChatSseBlock(block)
  if (!data && event !== 'done') return { changed: false, state: current }

  const state = { ...current }

  if (event === 'chunk') {
    state.streamingText += data
    state.content = state.streamingText
  } else if (event === 'final') {
    const finalText = unescapeChatSseData(data)
    state.streamingText = finalText
    state.content = finalText
  } else if (event === 'pending_tools') {
    try {
      const tools = JSON.parse(data)
      state.pendingTools = Array.isArray(tools) ? tools : [tools]
    } catch (e) {
      console.warn('SSE pending_tools no parseable', e)
    }
  } else if (event === 'error') {
    state.error = data
  } else if (event === 'done') {
    state.content = state.streamingText || '(respuesta vacía)'
    state.done = true
  } else {
    return { changed: false, state: current }
  }

  return { changed: true, state }
}
