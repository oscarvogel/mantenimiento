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
      data += (data ? '\n' : '') + line.slice(5).replace(/^ /, '')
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
    state.streamingText += unescapeChatSseData(data)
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
  } else if (event === 'tables') {
    state.tables = JSON.parse(data)
  } else if (event === 'suggestions') {
    try {
      const suggestions = JSON.parse(data)
      state.suggestions = Array.isArray(suggestions)
        ? suggestions.filter((item) => typeof item === 'string' && item.trim())
        : []
    } catch (e) {
      console.warn('SSE suggestions no parseable', e)
    }
  } else if (event === 'screen_events') {
    state.events = JSON.parse(data)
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

export async function readChatStream(response, onText) {
  const reader = response.body.getReader()
  const decoder = new TextDecoder()
  let buffer = ''
  let state = { streamingText: '', pendingTools: [], events: [] }
  try {
    while (!state.done) {
      const { done, value } = await reader.read()
      buffer += decoder.decode(value, { stream: !done })
      const blocks = buffer.split(/\r?\n\r?\n/)
      buffer = blocks.pop()
      for (const block of blocks) {
        const previous = state.streamingText
        state = applyChatSseBlock(block, state).state
        if (state.error) throw new Error(state.error)
        if (previous !== state.streamingText) onText(state.streamingText)
      }
      if (done && !state.done) throw new Error('Se interrumpió la respuesta')
    }
    return { tables: state.tables, suggestions: state.suggestions ?? [], messages: [{ role: 'assistant', content: state.content }], pendingToolCalls: state.pendingTools, screen_events: state.events }
  } finally {
    reader.releaseLock()
  }
}
