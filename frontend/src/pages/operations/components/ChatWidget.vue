<template>
  <ChatLauncher
    v-if="!isOpen"
    :target="launcherTarget"
    :unread="Number(briefing?.unread ?? 0)"
    :state="robotState"
    @open="toggle"
  />

  <div
    v-if="isOpen"
:class="[
      embedded ? 'flex min-h-0 flex-1 flex-col bg-surface-raised' : 'fixed z-50 flex flex-col border border-border bg-surface-raised shadow-2xl transition-all',
      embedded ? '' : isMaximized
        ? 'inset-2 h-[calc(100dvh-1rem)] rounded-2xl sm:inset-6 sm:h-[calc(100dvh-3rem)]'
        : 'inset-x-4 bottom-4 h-[min(500px,calc(100dvh-2rem))] rounded-2xl sm:inset-x-auto sm:right-6 sm:w-96'
    ]"
    :role="embedded ? 'region' : 'dialog'"
    :aria-modal="embedded ? undefined : true"
    aria-label="Asistente IA"
  >
    <div v-if="!embedded" class="flex items-center justify-between rounded-t-2xl border-b border-primary/30 bg-primary px-4 py-3 text-primary-foreground">
      <div class="flex items-center gap-2">
        <ChatRobot variant="fab" :state="robotState" />
        <span id="chat-widget-title" class="font-medium text-sm">Asistente IA</span>
        <span v-if="!isConnected" class="rounded bg-danger px-1.5 py-0.5 text-xs text-danger-foreground">offline</span>
      </div>
      <div class="flex items-center gap-1">
        <a v-if="workspaceUrl && conversationId" :href="workspaceUrl + '?conversation=' + conversationId + '&screen=' + safeScreen"
          class="text-xs underline" aria-label="Abrir en pantalla completa">Abrir Centro</a>
        <button
          type="button"
          @click="isMaximized = !isMaximized"
          class="ui-interactive min-h-10 min-w-10 rounded-lg text-white/80 hover:text-white"
          :aria-label="isMaximized ? 'Restaurar asistente' : 'Maximizar asistente'"
          :title="isMaximized ? 'Restaurar' : 'Maximizar'"
        >
          <svg v-if="!isMaximized" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 3H5a2 2 0 0 0-2 2v3m13-5h3a2 2 0 0 1 2 2v3M8 21H5a2 2 0 0 1-2-2v-3m13 5h3a2 2 0 0 0 2-2v-3" />
          </svg>
          <svg v-else class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 9H4V4m11 5h5V4M9 15H4v5m11-5h5v5" />
          </svg>
        </button>
        <button type="button" @click="toggle" class="ui-interactive min-h-10 min-w-10 rounded-lg text-white/80 hover:text-white" aria-label="Cerrar asistente" title="Cerrar asistente">
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
    </div>

    <div ref="messagesContainer" class="min-h-0 flex-1 overflow-y-auto bg-surface-subtle p-4 space-y-5 sm:p-5" role="log" aria-live="polite" aria-relevant="additions text">
      <div
        v-if="!embedded && messages.length <= 1 && pendingToolCalls.length === 0"
        class="flex flex-col items-center gap-1 py-2 text-center"
        aria-hidden="true"
      >
        <ChatRobot variant="full" :state="robotState" />
        <span class="text-xs font-semibold text-ink-muted">Asistente de mantenimiento</span>
      </div>
      <div
        v-if="historyTruncated"
        class="text-center text-xs text-ink-subtle"
      >
        Mostrando los últimos {{ CHAT_VISIBLE_HISTORY_LIMIT }} mensajes
      </div>
      <slot v-if="embedded && !loading && messages.length === 0" name="welcome" />
      <ChatMessage
        v-for="msg in messages.filter(m => !m.streaming || m.content)"
        :key="msg.tempId"
        :message="msg"
        :streaming="msg.streaming"
      />
      <ChatToolConfirm
        v-for="tc in pendingToolCalls"
        :key="tc.confirmation_id"
        :disabled="loading"
        :tool-call="tc"
        @confirm="decide(tc, 'confirm')"
        @cancel="decide(tc, 'cancel')"
        @correct="decide(tc, 'correct')"
      />
      <div
        v-if="briefing && !briefingDismissed"
        class="rounded-2xl bg-surface-subtle p-3 text-sm"
        data-testid="chat-proactive-briefing"
      >
        <div class="flex items-start justify-between gap-2">
          <div>
            <p class="font-semibold text-ink">{{ briefing.headline }}</p>
            <p class="mt-1 text-xs text-ink-muted">
              <template v-if="briefing.hasAttention">
                {{ briefing.counts.critical }} críticas · {{ briefing.counts.warning }} advertencias · {{ briefing.counts.info }} informativas
              </template>
              <template v-else>
                No detecté alertas operativas vigentes.
              </template>
            </p>
          </div>
          <button type="button" class="ui-interactive rounded px-1 text-xs text-ink-subtle" @click="briefingDismissed = true" aria-label="Ocultar resumen">×</button>
        </div>
        <ul v-if="briefing.items?.length" class="mt-3 space-y-2">
          <li v-for="item in briefing.items" :key="item.id" class="rounded-lg bg-surface-raised p-2">
            <p class="text-xs font-semibold text-ink">{{ item.title }}</p>
            <p class="mt-0.5 text-xs text-ink-muted">{{ item.summary }}</p>
          </li>
        </ul>
        <p v-if="briefing.moreCount > 0" class="mt-2 text-xs text-ink-subtle">
          Hay {{ briefing.moreCount }} avisos más.
        </p>
      </div>

      <div v-if="loading && !streamingText" class="answer-skeleton" role="status" data-testid="chat-loading">
        <span class="text-xs font-medium text-ink-muted">{{ messages.some(m => m.streaming) ? 'Preparando respuesta…' : 'Cargando…' }}</span>
        <div aria-hidden="true" class="mt-3 space-y-2 motion-safe:animate-pulse">
          <div v-for="w in ['96%', '84%', '61%']" :key="w" :style="{ width: w }" class="h-2.5 rounded-full bg-border" />
        </div>
      </div>
    </div>

    <div v-if="lastError" class="bg-red-50 border-t border-red-200 px-3 py-2 text-xs text-red-700" role="alert">
      {{ lastError }}
      <button type="button" class="ui-interactive ml-2 min-h-8 rounded px-1 underline" @click="lastError = ''">Descartar</button>
    </div>

    <div class="shrink-0 border-t border-border bg-surface-raised p-3 sm:p-4">
      <div
        v-if="visibleSuggestions.length"
        class="flex gap-2 overflow-x-auto pb-3"
        data-testid="chat-quick-actions"
      >
        <button
          v-for="suggestion in visibleSuggestions"
          :key="`quick-${suggestion}`"
          type="button"
           :disabled="loading" class="ui-interactive shrink-0 rounded-full border border-border px-3 py-2 text-xs disabled:opacity-60 text-ink hover:bg-surface-raised"
          @click="sendSuggestion(suggestion)"
        >
          {{ suggestion }}
        </button>
      </div>
      <slot name="tools" :text="input" :busy="loading" :conversation="conversationId" />
      <form @submit.prevent="sendMessage" class="flex items-center gap-2">
        <ChatVoiceButton @transcript="onVoiceTranscript" />
        <label for="chat-message-input" class="sr-only">Mensaje para el asistente</label>
        <textarea
          ref="composer"
          rows="1"
          @keydown.enter.exact="submitOnEnter"
          id="chat-message-input"
          v-model="input"
          placeholder="Escribí tu mensaje..."
          class="chat-compose min-w-0 flex-1 rounded-3xl border border-border bg-surface-subtle px-4 py-3 text-sm text-ink focus:outline-none focus:ring-2 focus:ring-border-focus"
          :disabled="loading"
        />
        <button
          type="submit"
          :disabled="!input.trim() || loading"
          
          aria-label="Enviar mensaje"
          title="Enviar"
         class="flex size-11 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground disabled:opacity-50">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8" />
          </svg>
        </button>
      </form>
    </div>
  </div>
</template>

<script setup>
import { readChatStream } from './chatSse.js'
function submitOnEnter(event) {
  if (event.isComposing || event.shiftKey) return
  event.preventDefault()
  sendMessage()
}
import { computed, ref, nextTick, onMounted, onBeforeUnmount } from 'vue'
import ChatMessage from './ChatMessage.vue'
import ChatToolConfirm from './ChatToolConfirm.vue'
import ChatVoiceButton from './ChatVoiceButton.vue'
import ChatRobot from './ChatRobot.vue'
import ChatLauncher from './ChatLauncher.vue'

const REQUEST_TIMEOUT_MS = 60000
const CHAT_STORAGE_KEY = 'mantenimiento.chatbot.conv'
const CHAT_VISIBLE_HISTORY_LIMIT = 10
const appBaseUrl = (document.body?.dataset?.baseUrl ?? '/').replace(/\/?$/, '/')
const CHATBOT_BASE_PATH = `${appBaseUrl}mantenimiento/chatbot`

const props = defineProps({
  embedded: Boolean,
  initialId: Number,
  workspaceUrl: String,
  screen: String,
  autoOpen: { type: Boolean, default: false },
  launcherTarget: { type: Object, default: null },
})

const emit = defineEmits(['active', 'refresh', 'sent'])
const composer = ref(null)
const safeScreen = ['equipment', 'work-orders', 'trips-operations', 'plans', 'quick-readings', 'dashboard', 'chatbot'].includes(props.screen) ? props.screen : ''
const isOpen = ref(props.autoOpen || props.embedded)
const messages = ref([])
const pendingToolCalls = ref([])
const input = ref('')
const loading = ref(false)
const robotState = ref('idle')
const streamingText = ref('')
const conversationId = ref(null)
const lastError = ref('')
const isConnected = ref(true)
const messagesContainer = ref(null)
const historyTruncated = ref(false)
const briefing = ref(null)
const briefingDismissed = ref(false)
// Sugerencias adaptadas al último turno (con equipo resuelto u otros datos del
// turno); si el turno no aportó ninguna, se vuelven a mostrar las del briefing.
const followUpSuggestions = ref([])
const visibleSuggestions = computed(() => followUpSuggestions.value.length
  ? followUpSuggestions.value
  : (briefing.value?.suggestions ?? []))
const isMaximized = ref(false)
let tempIdCounter = 0
let activeController = null
let hasRestoredSession = false
let robotStateResetTimer = null

const resetRobotState = () => {
  if (robotStateResetTimer) {
    clearTimeout(robotStateResetTimer)
    robotStateResetTimer = null
  }
}

const showRobotSuccessBriefly = () => {
  resetRobotState()
  robotState.value = 'success'
  robotStateResetTimer = setTimeout(() => {
    robotState.value = isConnected.value ? 'idle' : 'offline'
    robotStateResetTimer = null
  }, 1800)
}

const scrollToBottom = () => {
  nextTick(() => {
    if (messagesContainer.value) {
      messagesContainer.value.scrollTop = messagesContainer.value.scrollHeight
    }
  })
}

const fetchBriefing = async () => {
  try {
    const res = await fetch(`${CHATBOT_BASE_PATH}/briefing`, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
    })
    if (!res.ok) return
    const data = await res.json()
    briefing.value = data.briefing ?? null
    if (data.csrf?.hash) {
      const meta = document.querySelector('meta[name="csrf-token"]')
      if (meta) meta.setAttribute('content', data.csrf.hash)
    }
  } catch (_) {
    // El briefing es complementario: no debe dejar offline al chat.
  }
}

const ensureConversation = () => {
  if (!isOpen.value) return
  if (conversationId.value !== null) {
    fetchBriefing()
    scrollToBottom()
    return
  }

  if (!hasRestoredSession) {
    hasRestoredSession = true
    restoreConversation().then((restored) => {
      if (!restored && conversationId.value === null) {
        startConversation()
      }
    })
  }
}

const toggle = () => {
  isOpen.value = !isOpen.value
  if (isOpen.value) ensureConversation()
}

const getCsrfToken = () => {
  const meta = document.querySelector('meta[name="csrf-token"]')
  if (meta) return meta.getAttribute('content')
  const csrfField = document.querySelector('input[name^="csrf"]')
  return csrfField ? csrfField.value : ''
}

const startConversation = async () => {
  followUpSuggestions.value = []
  resetRobotState()
  robotState.value = 'loading'
  try {
    const res = await fetch(`${CHATBOT_BASE_PATH}/conversaciones`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-CSRF-TOKEN': getCsrfToken(), 'Accept': 'application/json' },
    })
    if (!res.ok) {
      const errorBody = await res.text().catch(() => '')
      throw new Error(`HTTP ${res.status}: ${errorBody.substring(0, 200)}`)
    }
    const data = await res.json()
    conversationId.value = data.conversation.id
    emit('active', conversationId.value)
    emit('refresh')
    try {
      window.localStorage.setItem(CHAT_STORAGE_KEY, String(conversationId.value))
    } catch (_) { /* ignorar errores de storage */ }
    if (!props.embedded) messages.value.push({
      tempId: ++tempIdCounter,
      role: 'assistant',
      content: 'Hola, soy tu asistente de mantenimiento. ¿En qué puedo ayudarte?',
    })
    robotState.value = 'idle'
    fetchBriefing()
    scrollToBottom()
  } catch (e) {
    console.error('[chatbot] startConversation error:', e.name, e.message)
    robotState.value = 'offline'
    isConnected.value = false
    lastError.value = `No pude iniciar la conversación. (${e.message}). Reintentá.`
  }
}

const restoreConversation = async (id = props.initialId) => {
  let stored = id
  try {
    stored ||= window.localStorage.getItem(CHAT_STORAGE_KEY)
  } catch (_) { /* ignorar */ }
  if (!stored) return false
  const convId = parseInt(stored, 10)
  if (!convId || isNaN(convId)) return false

  try {
    const res = await fetch(`${CHATBOT_BASE_PATH}/historial?conversationId=${convId}`, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
    })
    if (!res.ok) {
      try { window.localStorage.removeItem(CHAT_STORAGE_KEY) } catch (_) {}
      return false
    }
    const data = await res.json()
    if (!Array.isArray(data.messages) || (!props.embedded && data.messages.length === 0)) {
      try { window.localStorage.removeItem(CHAT_STORAGE_KEY) } catch (_) {}
      return false
    }

    conversationId.value = convId
    followUpSuggestions.value = []
    emit('active', convId, data.title)
    try { window.localStorage.setItem(CHAT_STORAGE_KEY, String(convId)) } catch {}
    const recentMessages = props.embedded ? data.messages : data.messages.slice(-CHAT_VISIBLE_HISTORY_LIMIT)
    historyTruncated.value = !props.embedded && data.messages.length > CHAT_VISIBLE_HISTORY_LIMIT
    messages.value = recentMessages.map((m) => ({
      tempId: ++tempIdCounter,
      role: m.role,
      content: m.content ?? '',
    }))

    if (data.csrf?.hash) {
      const meta = document.querySelector('meta[name="csrf-token"]')
      if (meta) meta.setAttribute('content', data.csrf.hash)
    }
    fetchBriefing()
    scrollToBottom()
    return true
  } catch (_) {
    return false
  }
}

const abortActive = () => {
  if (activeController) {
    activeController.abort()
    activeController = null
  }
}

const sendMessage = async () => {
  if (!input.value.trim() || loading.value) return
  if (!conversationId.value) {
    lastError.value = 'Iniciá una conversación antes de enviar el mensaje.'
    return
  }

  abortActive()

  const userMsg = { tempId: ++tempIdCounter, role: 'user', content: input.value }
  messages.value.push(userMsg)
  briefingDismissed.value = true
  const sentContent = input.value
  input.value = ''
  loading.value = true
  streamingText.value = ''
  pendingToolCalls.value = []
  lastError.value = ''
  resetRobotState()
  robotState.value = 'thinking'
  scrollToBottom()

  const streamingMsg = {
    tempId: ++tempIdCounter,
    role: 'assistant',
    content: '',
    streaming: true,
  }
  messages.value.push(streamingMsg)
  scrollToBottom()

  let timeoutId
  try {
    const body = new FormData()
    body.append('conversationId', String(conversationId.value ?? ''))
    body.append('content', sentContent)
    if (safeScreen) body.append('screen', safeScreen)
    const stream = props.embedded || !!props.workspaceUrl

    activeController = new AbortController()
    timeoutId = setTimeout(() => {
      if (activeController) {
        try { activeController.abort('timeout') } catch (_) { /* noop */ }
      }
    }, REQUEST_TIMEOUT_MS)

    const csrfToken = getCsrfToken()
    const res = await fetch(`${CHATBOT_BASE_PATH}/mensajes${stream ? '/stream' : ''}`, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': stream ? 'text/event-stream' : 'application/json' },
      signal: activeController.signal,
    })

    if (res.status === 429) throw new Error('Alcanzaste el límite de consultas. Esperá un minuto')
    if (!res.ok) throw new Error('No se pudo procesar el mensaje')

    const data = stream ? await readChatStream(res, text => {
      streamingText.value = text
      const current = messages.value.find(m => m.tempId === streamingMsg.tempId)
      if (current) current.content = text
      scrollToBottom()
    }) : await res.json()
    if (data.error) {
      throw new Error(data.error)
    }

    isConnected.value = true
    pendingToolCalls.value = Array.isArray(data.pendingToolCalls)
      ? data.pendingToolCalls.filter(item => item?.status === 'PENDIENTE' && /^[a-f0-9]{64}$/.test(item.confirmation_id)
        && typeof item.preview?.summary === 'string' && item.preview.summary.trim())
      : []
    let assistantText = '(sin respuesta)'
    if (Array.isArray(data.messages)) {
      const assistantMsg = data.messages.find((m) => m.role === 'assistant')
      assistantText = assistantMsg?.content ?? '(respuesta vacía)'
    }
    const idx = messages.value.findIndex((m) => m.tempId === streamingMsg.tempId)
    if (idx >= 0) {
      messages.value[idx] = {
        tempId: streamingMsg.tempId,
        role: 'assistant',
        content: assistantText,
        tables: data.tables,
        streaming: false,
      }
    }
    emit('sent')
    if (data.screen_events?.some(e => e.type === 'refresh' && e.target === 'conversations')) emit('refresh')
    followUpSuggestions.value = Array.isArray(data.suggestions)
      ? data.suggestions.filter((item) => typeof item === 'string' && item.trim())
      : []
    showRobotSuccessBriefly()
    fetchBriefing()
  } catch (e) {
    console.error('[chatbot] sendMessage error:', e.name, e.message)
    if (e.name === 'AbortError') {
      streamingMsg.content = '(cancelado o tiempo agotado)'
      robotState.value = 'error'
    } else {
      isConnected.value = false
      robotState.value = typeof navigator !== 'undefined' && navigator.onLine === false ? 'offline' : 'error'
      lastError.value = `No pude comunicarme con el asistente. (${e.message}). Reintentá.`
    }
    input.value = sentContent
    messages.value = messages.value.filter(m => m.tempId !== streamingMsg.tempId && m.tempId !== userMsg.tempId)
  } finally {
    clearTimeout(timeoutId)
    loading.value = false
    streamingText.value = ''
    activeController = null
    scrollToBottom()
  }
}

const decide = async (proposal, action) => {
  if (loading.value || !pendingToolCalls.value.includes(proposal)) return
  const id = proposal.confirmation_id
  loading.value = true
  lastError.value = ''
  activeController = new AbortController()
  const timeout = setTimeout(() => activeController?.abort(), REQUEST_TIMEOUT_MS)
  const remove = () => {
    pendingToolCalls.value = pendingToolCalls.value.filter(item => item.confirmation_id !== id)
  }
  try {
    const body = new FormData()
    body.append('confirmation_id', id)
    body.append('action', action)
    const res = await fetch(`${CHATBOT_BASE_PATH}/confirmar`, {
      method: 'POST', body, credentials: 'same-origin',
      headers: { 'X-CSRF-TOKEN': getCsrfToken(), 'Accept': 'application/json' },
      signal: activeController.signal,
    })
    if ([403, 404, 409, 422].includes(res.status)) {
      remove()
      lastError.value = 'La propuesta ya no está disponible. Pedí una nueva vista previa.'
      return
    }
    if (!res.ok) throw new Error()
    const data = await res.json()
    if (data.confirmation_id !== id || data.status !== (action === 'confirm' ? 'EJECUTADA' : 'CANCELADA')) throw new Error()
    remove()
    const content = action === 'confirm' ? (data.result?.summary || 'Operación realizada.')
      : action === 'correct' ? 'Propuesta descartada. Indicá qué querés corregir.' : 'Propuesta cancelada.'
    messages.value.push({ tempId: ++tempIdCounter, role: 'assistant', content })
    showRobotSuccessBriefly()
  } catch {
    lastError.value = 'No pude verificar el resultado. Reintentá la misma decisión en un minuto.'
  } finally {
    clearTimeout(timeout)
    loading.value = false
    activeController = null
    scrollToBottom()
  }
}

const sendSuggestion = (text) => {
  if (loading.value) return
  input.value = text
  sendMessage()
}

const onVoiceTranscript = (text) => {
  input.value = text
  sendMessage()
}

const openConversation = async (id, text = '') => {
  if (loading.value) return false
  loading.value = true
  lastError.value = ''
  try {
    if (id && !(await restoreConversation(id))) {
      lastError.value = 'No se pudo abrir la conversación. Actualizá la lista.'
      return false
    }
    if (!id) {
      conversationId.value = null
      messages.value = []
      await startConversation()
      if (!conversationId.value) return false
    }
    pendingToolCalls.value = []
    briefingDismissed.value = !!messages.value.length
    input.value = text
    await nextTick()
    return true
  } finally {
    loading.value = false
    nextTick(() => composer.value?.focus())
  }
}
function compose(text) {
  if (loading.value) return
  input.value = text
  composer.value?.focus()
}
defineExpose({ openConversation, compose, input, loading })

onMounted(async () => {
  if (props.embedded) {
    loading.value = true
    if (!(await restoreConversation())) await startConversation()
    loading.value = false
    briefingDismissed.value = !!messages.value.length
  } else if (isOpen.value) ensureConversation()
  window.addEventListener('beforeunload', abortActive)
})

onBeforeUnmount(() => {
  resetRobotState()
  abortActive()
  window.removeEventListener('beforeunload', abortActive)
})
</script>

<style scoped>
.answer-skeleton { width: min(85%, 27rem); padding: 1rem 1.25rem; background: rgb(var(--surface-raised)); border: 1px solid rgb(var(--border)); border-radius: .35rem 1.25rem 1.25rem; }
.chat-compose { field-sizing: content; max-height: 8rem; resize: none; }
</style>
