<script setup>
import { computed, ref } from 'vue'
import { fieldClass, ghostButtonSm } from '../../src/ui/buttons.js'
import { formatDate } from '../../src/ui/format.js'

const props = defineProps({ usage: { type: Array, required: true }, totals: { type: Object, required: true }, activity: Boolean })
const date = ref('')
const user = ref('')
const model = ref('')
const choices = key => [...new Set(props.usage.map(row => row[key]))]
const filtered = computed(() => props.usage.filter(row => (!date.value || row.date === date.value)
  && (!user.value || row.user === user.value) && (!model.value || row.model === model.value)))
function reset() {
  date.value = user.value = model.value = ''
}
</script>

<template>
  <section>
    <h1 class="text-2xl font-bold">{{ activity ? 'Actividad' : 'Consumo y costos' }}</h1>
    <div v-if="!activity" class="mt-6 rounded-card bg-surface-inverse p-6 text-white">
      <p class="text-sm">{{ totals.period }} · Total del mes</p>
      <p class="my-2 text-3xl font-bold tabular-nums">{{ totals.cost }}</p>
      <p class="text-sm">{{ totals.tokens }} tokens</p>
    </div>
    <div class="mt-6 flex flex-wrap items-center justify-between gap-2">
      <h2 class="font-bold">Consultas ({{ filtered.length }})</h2>
      <button :class="ghostButtonSm" @click="reset">Limpiar filtros</button>
    </div>
    <div class="my-4 grid gap-3 text-sm sm:grid-cols-3">
      <label>Fecha<input v-model="date" type="date" :class="fieldClass" class="mt-1 min-w-0"></label>
      <label>Usuario<select v-model="user" :class="fieldClass" class="mt-1"><option value="">Todos</option><option v-for="item in choices('user')" :key="item">{{ item }}</option></select></label>
      <label>Modelo<select v-model="model" :class="fieldClass" class="mt-1"><option value="">Todos</option><option v-for="item in choices('model')" :key="item">{{ item }}</option></select></label>
    </div>
    <div class="divide-y divide-border-subtle rounded-card bg-surface-raised px-5 shadow-card">
      <details v-for="row in filtered" :key="row.date + row.time + row.user" class="py-4">
        <summary class="cursor-pointer text-sm">
          <span class="font-semibold">{{ row.user }}</span> · {{ formatDate(row.date) }} · {{ row.time }}
          <strong v-if="!activity" class="ml-2 inline-block tabular-nums">USD {{ row.cost }}</strong>
          <span class="mt-1 block truncate text-ink-muted">{{ row.request }}</span>
        </summary>
        <div class="mt-3 break-words rounded-xl bg-surface-subtle p-4 text-sm">
          <p>{{ row.request }}</p>
          <p class="mt-2 font-semibold">{{ row.model }} · {{ row.tokens }} tokens<template v-if="!activity"> · USD {{ row.cost }}</template></p>
        </div>
      </details>
      <p v-if="!filtered.length" class="py-5 text-sm">No hay consultas con esos filtros.</p>
    </div>
  </section>
</template>
