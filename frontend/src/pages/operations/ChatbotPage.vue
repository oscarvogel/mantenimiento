<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { PencilSquareIcon, CheckIcon, XMarkIcon, PlusIcon, MagnifyingGlassIcon, SparklesIcon } from '@heroicons/vue/24/outline'
import ChatWidget from './components/ChatWidget.vue'
import ChatUsage from './components/ChatUsage.vue'

const props = defineProps({ data: { type: Object, required: true } })
const params = new URLSearchParams(location.search)
const widget = ref(null)
const active = ref(0)
const editing = ref(null)
const section = ref('Conversaciones')
const conversations = ref([])
const drafts = ref([])
const more = ref(false)
const error = ref('')
const notice = ref('')
const saving = ref(false)
const loading = ref(false)
const usage = ref(null)
const query = ref('')
const result = ref(null)
const type = ref(props.data.types[0])
const labels = { equipo: 'Equipo', chofer: 'Chofer', cliente: 'Cliente', viaje: 'Viaje', ot: 'Orden de trabajo', lectura: 'Lectura', plan: 'Plan', neumatico: 'Neumático', comprobante: 'Comprobante' }
const sections = props.data.canViewUsage
  ? ['Conversaciones', 'Borradores', 'Pendientes', 'Consumo y proveedor']
  : ['Conversaciones', 'Borradores', 'Pendientes']
const visible = computed(() => drafts.value.filter(d => d.estado === (section.value === 'Pendientes' ? 'pendiente' : 'borrador')))
const activeName = ref('')
const title = computed(() => conversations.value.find(c => c.id === active.value)?.title || activeName.value || 'Nueva conversación')
const renaming = ref(false)
const name = ref('')
const nameField = ref(null)
const editButton = ref(null)

function activate(id, currentTitle) {
  active.value = id
  activeName.value = currentTitle || ''
  renaming.value = false
}

async function beginRename() {
  name.value = title.value
  renaming.value = true
  await nextTick()
  nameField.value?.select()
}

function cancelRename() {
  renaming.value = false
  nextTick(() => editButton.value?.focus())
}

async function rename() {
  if (saving.value || !name.value.trim()) return
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const data = await request('conversaciones/nombre', { conversationId: active.value, title: name.value.trim() })
    activeName.value = data.title
    const current = conversations.value.find(c => c.id === active.value)
    if (current) current.title = data.title
    cancelRename()
  } catch (e) { error.value = e.message }
  finally { saving.value = false }
}

async function request(path, fields) {
  const headers = { Accept: 'application/json' }
  const csrf = document.querySelector('meta[name="csrf-token"]')
  if (fields) headers['X-CSRF-TOKEN'] = csrf?.content ?? ''
  const response = await fetch(props.data.base + '/' + path, {
    method: fields ? 'POST' : 'GET', headers, credentials: 'same-origin',
    body: fields ? new URLSearchParams(fields) : undefined,
  })
  const data = await response.json().catch(() => null)
  if (csrf && data?.csrf?.hash) csrf.content = data.csrf.hash
  if (!response.ok || !data) throw new Error(data?.error || 'No se pudo completar la solicitud. Reintentá.')
  return data
}

let revision = 0
async function refresh(append = false) {
  const current = ++revision
  loading.value = true
  error.value = ''
  try {
    const data = await request('espacio?offset=' + (append ? conversations.value.length : 0))
    if (revision !== current) return
    conversations.value = append ? conversations.value.concat(data.conversations) : data.conversations
    more.value = data.more
    drafts.value = data.drafts
  } catch (e) { error.value = e.message }
  finally { if (revision === current) loading.value = false }
}
async function select(name) {
  section.value = name
  notice.value = ''
  if (name !== sections[3]) return refresh()
  error.value = ''
  usage.value = null
  try { usage.value = await request('consumo') }
  catch (e) { error.value = e.message }
}
async function open(id, draft = null) {
  if (saving.value || widget.value?.loading) return
  if (widget.value?.input?.trim() && !window.confirm('Hay texto sin enviar. ¿Querés descartarlo?')) return
  if (await widget.value?.openConversation(Number(id), draft?.contenido)) {
    editing.value = draft
    notice.value = ''
    error.value = ''
  }
}
async function save(state, text, draft = editing.value) {
  if (saving.value) return
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const data = await request('borradores', {
      conversationId: draft?.conversacion_id || active.value, content: text, state,
      id: draft?.id || 0, revision: draft?.revision || 0,
    })
    if (draft === editing.value && (state === 'archivado' || text === widget.value.input)) {
      editing.value = null
      if (state !== 'archivado') widget.value.compose('')
    }
    if (state !== 'archivado') section.value = state === 'pendiente' ? 'Pendientes' : 'Borradores'
    if (data.screen_events?.some(e => e.type === 'refresh' && e.target === 'drafts')) await refresh()
    notice.value = state === 'archivado' ? 'Archivado.' : 'Guardado. Podés retomarlo desde la lista.'
  } catch (e) { error.value = e.message }
  finally { saving.value = false }
}
async function lookup() {
  saving.value = true
  error.value = ''
  result.value = null
  try { result.value = await request('resolver', { type: type.value, query: query.value }) }
  catch (e) { error.value = e.message }
  finally { saving.value = false }
}
function choose(row) {
  widget.value.compose([widget.value.input, labels[type.value] + ' ' + row.label].filter(Boolean).join(' '))
  result.value = null
  query.value = ''
}
function sent() {
  if (editing.value) save('archivado', '')
}
onMounted(() => refresh())
</script>

<template>
  <section class="workspace text-ink" aria-labelledby="workspace-title">
    <header class="flex flex-wrap items-center justify-between gap-2">
      <h1 id="workspace-title" class="text-xl font-semibold">Centro de Operaciones IA</h1>
      <a :href="data.home" class="text-sm text-primary underline">Volver al inicio</a>
    </header>
    <div v-if="error" role="alert" class="text-sm text-danger">{{ error }} <button class="underline" @click="select(section)">Actualizar</button></div>
    <p v-if="notice" role="status" class="text-sm">{{ notice }}</p>
    <div class="desk">
      <aside class="min-w-0 overflow-auto p-4 text-sm" aria-label="Mi espacio">
        <button class="flex w-full items-center justify-center gap-2 rounded-lg bg-primary px-3 py-3 font-medium text-primary-foreground" :disabled="saving || widget?.loading" @click="open(0)">
          <PlusIcon class="size-4" /> Nueva conversación
        </button>
        <nav class="my-4 flex flex-wrap gap-1 border-b border-border pb-4" aria-label="Secciones del asistente">
          <button v-for="name in sections" :key="name" class="rounded-lg px-2 py-2" :aria-pressed="section === name" @click="select(name)">{{ name }}</button>
          <a v-if="data.automations" class="p-2 underline" :href="data.automations">Automatizaciones</a>
        </nav>
        <p v-if="loading" role="status">Actualizando…</p>
        <template v-if="section === sections[0]">
          <button v-for="c in conversations" :key="c.id" class="block w-full truncate rounded-xl px-3 py-3 text-left" :title="c.title" :aria-current="active === c.id" @click="open(c.id)">{{ c.title }}</button>
          <button v-if="more" :disabled="loading" class="p-2 underline" @click="refresh(true)">Ver anteriores</button>
          <p v-if="!loading && !conversations.length" class="p-2">Todavía no hay conversaciones.</p>
        </template>
        <template v-else-if="section !== sections[3]">
          <p v-if="!loading && !visible.length" class="p-2">No hay {{ section.toLowerCase() }}.</p>
          <div v-for="d in visible" :key="d.id" class="border-t border-border py-2">
            <button class="line-clamp-2 w-full break-words text-left font-medium" @click="open(d.conversacion_id, d)">{{ d.contenido }}</button>
            <button class="mr-3 py-2 underline" @click="open(d.conversacion_id, d)">Retomar</button>
            <button class="py-2 underline" :disabled="saving" @click="save('archivado', '', d)">Archivar</button>
          </div>
        </template>
        <template v-else>
          <button class="p-2 underline" @click="select(sections[0])">Volver al chat</button>
        </template>
      </aside>
      <ChatUsage v-if="section === sections[3]" :usage="usage" :error="error" />
      <div v-show="section !== sections[3]" class="flex min-h-0 min-w-0 flex-col" :inert="saving && !renaming || undefined">
        <div class="flex min-h-16 shrink-0 items-center gap-2 border-b border-border px-4">
          <form v-if="renaming" class="flex min-w-0 flex-1 items-center gap-2" @submit.prevent="rename" @keydown.esc.prevent="cancelRename">
            <input ref="nameField" v-model="name" aria-label="Nombre de la conversación" maxlength="100" required :disabled="saving"
              class="min-w-0 flex-1 rounded-xl border border-border bg-surface-raised px-3 py-2 focus:ring-2 focus:ring-primary">
            <button :disabled="saving || !name.trim()" class="rounded-full bg-primary p-2.5 text-primary-foreground" aria-label="Guardar nombre"><CheckIcon class="size-5" /></button>
            <button type="button" :disabled="saving" class="p-2" aria-label="Cancelar cambio de nombre" @click="cancelRename"><XMarkIcon class="size-5" /></button>
          </form>
          <template v-else>
            <h2 class="truncate font-semibold" :title="title">{{ title }}</h2>
            <button ref="editButton" :disabled="!active || saving || loading || widget?.loading" class="rounded-full p-2 text-primary hover:bg-surface-muted"
              aria-label="Cambiar nombre de la conversación" title="Cambiar nombre" @click="beginRename"><PencilSquareIcon class="size-5" /></button>
          </template>
        </div>
        <ChatWidget ref="widget" embedded :initial-id="Number(params.get('conversation')) || undefined" :screen="params.get('screen') || 'chatbot'"
          @active="activate" @refresh="refresh()" @sent="sent">
          <template #welcome>
            <div class="mx-auto max-w-md py-6 text-center">
              <SparklesIcon class="mx-auto mb-3 size-8 text-primary" />
              <h2 class="text-xl font-semibold">¿Qué querés consultar hoy?</h2>
              <p class="mt-2 text-sm text-ink-muted">Revisá tu flota o pedí una guía paso a paso. Las operaciones de escritura están desactivadas.</p>
            </div>
          </template>
          <template #tools="{ text, busy, conversation }">
            <div v-if="text.trim() || editing" class="flex flex-wrap items-center gap-3 text-xs">
              <span v-if="editing">Editando {{ editing.estado }}</span>
              <button v-for="state in ['borrador', 'pendiente']" :key="state" class="py-2 underline" :disabled="!text.trim() || busy || saving || !conversation" @click="save(state, text)">
                {{ state === 'borrador' ? 'Guardar borrador' : 'Dejar pendiente' }}
              </button>
            </div>
          </template>
        </ChatWidget>
      </div>
      <aside v-if="section !== sections[3] && data.types.length" class="min-w-0 overflow-auto border-border p-4 text-sm xl:border-l" aria-label="Contexto">
        <h2 class="font-semibold">Buscar un registro</h2>
        <p class="my-2 text-ink-muted">Elegí una coincidencia para incluirla en tu consulta.</p>
        <form class="grid gap-2" @submit.prevent="lookup">
          <select v-model="type" aria-label="Tipo de registro" class="rounded-lg border border-border bg-surface-raised p-2" :disabled="saving" @change="result = null">
            <option v-for="key in data.types" :key="key" :value="key">{{ labels[key] }}</option>
          </select>
          <input v-model="query" aria-label="Referencia" class="min-w-0 rounded-lg border border-border bg-surface-raised p-2" placeholder="Nombre o #123" minlength="2" maxlength="80" required :disabled="saving" @input="result = null">
          <button class="flex items-center justify-center gap-2 rounded-lg border border-border p-2" :disabled="saving"><MagnifyingGlassIcon class="size-4" /> Buscar</button>
        </form>
        <div v-if="result" aria-live="polite" class="mt-3">
          <p>{{ result.status === 'none' ? 'Sin coincidencias.' : result.has_more ? 'Hay más resultados. Afiná la búsqueda.' : 'Seleccioná un registro' }}</p>
          <button v-for="row in result.candidates" :key="row.id" :disabled="widget?.loading" class="block w-full break-words border-b border-border py-3 text-left text-primary" @click="choose(row)">{{ row.label }}</button>
        </div>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.workspace { display: grid; gap: 1rem; min-width: 0; }
.desk > * { background: rgb(var(--surface-raised)); border: 1px solid rgb(var(--border)); border-radius: 1.25rem; overflow: hidden; }
.desk > aside, .desk > section { overflow: auto; }
.desk { display: grid; gap: 1rem; grid-template-columns: minmax(0,1fr); }
.desk > div { min-height: 32rem; height: 70dvh; }
.desk > aside:first-child { max-height: 16rem; }
button[aria-pressed=true], button[aria-current=true] { background: color-mix(in srgb, rgb(var(--primary)) 10%, transparent); color: rgb(var(--primary)); font-weight: 600; }
button:disabled { opacity: .5; cursor: not-allowed; }
button:enabled:hover { text-decoration: underline; }
@media(min-width: 960px) {
  .desk { grid-template-columns: 15rem minmax(0,1fr); grid-template-rows: minmax(34rem,calc(100dvh - 12rem)); }
  .desk > div { height: auto; }
  .desk > aside:first-child { max-height: none; }
  .desk > aside:last-child { grid-column: 1/-1; }
}
@media(min-width: 1230px) {
  .desk:has(aside:last-child[aria-label="Contexto"]) { grid-template-columns: 16.5rem minmax(0,1fr) 16rem; }
  .desk > aside:last-child { grid-column: auto; }
}
</style>
