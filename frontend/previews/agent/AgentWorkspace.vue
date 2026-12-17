<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import {
  ArrowLeftIcon, Bars3Icon, ChartBarIcon, ChatBubbleLeftIcon, ChevronRightIcon,
  ClockIcon, Cog6ToothIcon, ClipboardDocumentListIcon, CurrencyDollarIcon,
  PlusIcon, QuestionMarkCircleIcon, ReceiptPercentIcon, SparklesIcon, TruckIcon,
  WrenchScrewdriverIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'
import ThemeToggle from '../../src/components/ThemeToggle.vue'
import AgentOperation from './AgentOperation.vue'
import AgentComposer from './AgentComposer.vue'
import AgentUsage from './AgentUsage.vue'
import AgentSettings from './AgentSettings.vue'
import { iconButton } from '../../src/ui/buttons.js'
import logo from '../../../assets/brand/vogel-consultoria-sin-fondo.png'
import robot from '../../../assets/brand/chatbot/robot-fab.svg?url'

const props = defineProps({ data: { type: Object, required: true }, portalUrl: String })
const icons = { trip: TruckIcon, reading: ClockIcon, repair: WrenchScrewdriverIcon, expense: ReceiptPercentIcon, profit: ChartBarIcon, help: QuestionMarkCircleIcon }
const sections = [
  ['home', 'Agente IA', SparklesIcon], ['pending', 'Pendientes', ClipboardDocumentListIcon],
  ['activity', 'Actividad', ClockIcon], ['usage', 'Consumo y costos', CurrencyDollarIcon],
  ['settings', 'Configuración', Cog6ToothIcon],
]
const states = { edit: 'Formulario', review: 'Revisión', processing: 'Procesando', success: 'Resultado', error: 'Error' }
const feedback = {
  success: 'Ejemplo de confirmación. No se guardó ningún cambio.',
  error: 'No se pudo guardar. Revisá los datos y volvé a intentar.',
}
const screen = ref('home')
const operation = computed(() => [...props.data.examples, ...props.data.pending].find(item => item.id === screen.value))
const state = ref('edit')
const drafts = ref({})
const current = computed(() => drafts.value[screen.value] ?? {})
const menuOpen = ref(false)
const desktop = window.matchMedia?.('(min-width: 1024px)')
function closeOnResize() {
  menuOpen.value = false
}
onMounted(() => desktop?.addEventListener('change', closeOnResize))
onBeforeUnmount(() => desktop?.removeEventListener('change', closeOnResize))
const menuButton = ref(null)
const closeButton = ref(null)
const content = ref(null)
const headerTitle = computed(() => sections.find(([id]) => id === screen.value)?.[1] ?? 'Agente IA')
function change(key, value) {
  drafts.value[screen.value] = { ...current.value, [key]: value }
}
function open(id) {
  screen.value = id
  state.value = 'edit'
  menuOpen.value = false
  nextTick(() => {
    content.value?.focus({ preventScroll: true })
    window.scrollTo(0, 0)
  })
}
function toggleMenu() {
  menuOpen.value = !menuOpen.value
  nextTick(() => (menuOpen.value ? closeButton : menuButton).value?.focus())
}
function cancel() {
  delete drafts.value[screen.value]
  open('home')
}
</script>

<template>
  <div class="agent-layout min-h-screen bg-surface-subtle text-ink lg:grid lg:grid-cols-[16rem_minmax(0,1fr)]" @keydown.esc="menuOpen && toggleMenu()">
    <button v-if="menuOpen" class="fixed inset-0 z-30 bg-secondary-900/60 lg:hidden" aria-label="Cerrar navegación" tabindex="-1" @click="toggleMenu" />
    <aside id="agent-menu" class="fixed inset-y-0 left-0 z-40 w-[min(18rem,90vw)] overflow-y-auto bg-surface-inverse px-4 py-5 text-white lg:sticky lg:top-0 lg:block lg:h-dvh lg:w-auto"
      :class="{ hidden: !menuOpen }">
      <div class="mb-7 flex items-center gap-2">
        <img :src="logo" alt="" class="h-10 w-14 object-contain">
        <span class="text-sm font-bold">Vogel Consultoría</span>
        <button ref="closeButton" class="ml-auto p-2 lg:hidden" aria-label="Cerrar menú" @click="toggleMenu"><XMarkIcon class="size-5" /></button>
      </div>
      <a v-if="portalUrl" :href="portalUrl" class="mb-4 flex items-center gap-2 px-2 text-sm"><ArrowLeftIcon class="size-4" />Volver al portal</a>
      <button class="flex min-h-11 w-full items-center justify-center gap-2 rounded-full bg-accent text-sm font-bold text-secondary-900 hover:bg-accent-400" @click="open('home')">
        <PlusIcon class="size-5" />Nueva conversación
      </button>
      <nav aria-label="Espacio de trabajo" class="mt-7 space-y-1">
        <p class="px-3 pb-2 text-[11px] font-semibold uppercase tracking-widest text-white/70">Espacio de trabajo</p>
        <button v-for="[key, title, icon] in sections" :key="key" :aria-current="screen === key || (operation && key === 'home') ? 'page' : undefined"
          class="agent-link" @click="open(key)">
          <component :is="icon" class="size-5" />{{ title }}
          <span v-if="key === 'pending'" class="ml-auto text-xs text-white/80">{{ data.pending.length }}</span>
        </button>
      </nav>
      <nav aria-label="Conversaciones" class="mt-6 space-y-1 border-t border-white/15 pt-5">
        <p class="px-3 pb-2 text-[11px] font-semibold uppercase tracking-widest text-white/70">Conversaciones</p>
        <button v-for="item in data.conversations" :key="item.id" class="agent-link" @click="open(item.id)">
          <ChatBubbleLeftIcon class="size-4 shrink-0" /><span class="truncate">{{ item.title }}</span>
        </button>
      </nav>
    </aside>

    <div class="min-w-0" :inert="menuOpen || undefined">
      <header class="flex min-h-16 items-center gap-2 border-b border-border-subtle px-3 sm:px-7">
        <button ref="menuButton" class="lg:hidden" :class="iconButton" aria-label="Abrir menú" aria-controls="agent-menu" :aria-expanded="menuOpen" @click="toggleMenu">
          <Bars3Icon class="size-6" />
        </button>
        <span class="text-sm font-bold sm:hidden">Agente IA</span>
        <span class="hidden text-sm font-bold sm:block">{{ headerTitle }}</span>
        <span class="ml-auto shrink-0 rounded-full bg-primary-subtle px-3 py-1 text-xs font-semibold text-primary">Vista previa</span>
        <ThemeToggle class="text-ink" />
      </header>
      <main ref="content" tabindex="-1" class="mx-auto flex min-h-[calc(100dvh-4rem)] max-w-[52rem] flex-col px-4 py-6 outline-none sm:px-8 sm:py-9">
        <template v-if="screen === 'home'">
          <div class="mb-6 text-center">
            <img :src="robot" class="mx-auto mb-3 size-16 rounded-full bg-white shadow-card" alt="">
            <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">¿Qué hacemos hoy, {{ data.name }}?</h1>
            <p class="mt-2 text-sm text-ink-muted sm:text-base">Consultá, registrá y gestioná tu flota desde acá.</p>
          </div>
          <AgentComposer />
          <div class="mt-4 grid grid-cols-2 gap-3">
            <button v-for="item in data.examples" :key="item.id" class="agent-action group" @click="open(item.id)">
              <component :is="icons[item.id]" class="size-5 shrink-0 text-primary" />
              <span>{{ item.title }}</span>
              <ChevronRightIcon class="ml-auto hidden size-4 text-ink-muted group-hover:text-primary sm:block" />
            </button>
          </div>
        </template>
        <section v-if="screen === 'home' || screen === 'pending'" :class="{ 'mt-8': screen === 'home' }">
          <h1 v-if="screen === 'pending'" class="mb-6 text-2xl font-bold">Pendientes</h1>
          <h2 class="mb-2 font-bold">Situaciones que requieren atención</h2>
          <div class="divide-y divide-border-subtle">
            <button v-for="item in data.pending" :key="item.id" class="flex min-h-12 w-full items-center gap-3 py-3 text-left text-sm hover:text-primary" @click="open(item.id)">
              <component :is="icons[item.action]" class="size-5 shrink-0 text-ink-muted" />
              {{ item.title }}<ChevronRightIcon class="ml-auto size-4 shrink-0" />
            </button>
          </div>
        </section>
        <AgentUsage v-else-if="screen === 'activity' || screen === 'usage'" :key="screen" :activity="screen === 'activity'" :usage="data.usage" :totals="data.totals" />
        <AgentSettings v-else-if="screen === 'settings'" :providers="data.providers" />
        <template v-else-if="operation">
          <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <button class="flex min-h-11 items-center gap-2 text-sm font-semibold text-primary" @click="open('home')"><ArrowLeftIcon class="size-4" />Volver al agente</button>
            <label v-if="operation.fields" class="text-xs text-ink-muted">Ver estado
              <select v-model="state" class="ml-2 min-h-10 rounded-full bg-surface-muted px-3 text-sm font-semibold text-ink">
                <option v-for="(title, value) in states" :key="value" :value="value">{{ title }}</option>
              </select>
            </label>
          </div>
          <p v-if="operation.prompt" class="mb-5 max-w-[90%] self-end rounded-[20px] rounded-br-md bg-surface-inverse px-5 py-3 text-sm text-white">{{ operation.prompt }}</p>
          <div v-if="operation.reply" class="mb-4 flex items-center gap-3">
            <img :src="robot" alt="" class="size-10 rounded-full bg-white">
            <p class="text-sm leading-6">{{ operation.reply }}</p>
          </div>
          <AgentOperation :key="operation.id" :operation="operation" :state="state" :values="current" :feedback="feedback[state]"
            @change="change" @review="state = 'review'" @edit="state = 'edit'" @confirm="state = 'success'" @retry="state = 'edit'" @cancel="cancel" />
          <div class="mt-auto pt-6"><AgentComposer /></div>
        </template>
        <p class="mt-4 text-center text-xs leading-5 text-ink-muted">Datos de ejemplo. El envío está desactivado y los cambios no se guardan.</p>
      </main>
    </div>
  </div>
</template>

<style scoped>
.agent-link {
  @apply flex min-h-11 w-full items-center gap-3 rounded-xl px-3 text-left text-sm text-white/90 hover:bg-white/10;
}
.agent-link[aria-current] {
  @apply bg-white/10 font-semibold text-white;
  box-shadow: inset 3px 0 rgb(var(--accent));
}
.agent-action {
  @apply flex flex-col items-start justify-start gap-2 rounded-2xl bg-surface-raised px-4 py-4 text-left text-sm font-semibold shadow-card hover:ring-1 hover:ring-primary sm:min-h-16 sm:flex-row sm:items-center sm:gap-3;
}
</style>
