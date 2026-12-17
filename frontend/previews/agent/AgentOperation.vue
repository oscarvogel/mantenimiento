<script setup>
import { computed, ref } from 'vue'
import { ArrowRightIcon, CheckCircleIcon, ExclamationTriangleIcon, ArrowPathIcon } from '@heroicons/vue/24/outline'
import { fieldClass, primaryButton, secondaryButton } from '../../src/ui/buttons.js'
import { formatDate } from '../../src/ui/format.js'

const props = defineProps({
  operation: { type: Object, required: true },
  state: { type: String, default: 'edit' },
  values: { type: Object, default: () => ({}) },
  feedback: String,
})
const emit = defineEmits(['change', 'review', 'edit', 'confirm', 'cancel', 'retry'])
const filter = ref('')
const rows = computed(() => (props.operation.rows ?? []).filter(row =>
  row.join(' ').toLocaleLowerCase('es').includes(filter.value.trim().toLocaleLowerCase('es'))))
const current = field => props.values[field.key] ?? field.value
</script>

<template>
  <article class="rounded-card bg-surface-raised p-5 shadow-card sm:p-6">
    <h2 class="text-lg font-bold">{{ operation.title }}</h2>
    <p v-if="state === 'processing'" role="status" class="mt-5 flex items-center gap-3">
      <ArrowPathIcon class="size-5 motion-safe:animate-spin" />{{ feedback || 'Procesando la solicitud…' }}
    </p>
    <div v-else-if="state === 'success'" role="status" class="mt-4 flex items-center gap-3">
      <CheckCircleIcon class="size-7 shrink-0 text-success" />{{ feedback }}
    </div>
    <template v-else-if="operation.fields">
      <div v-if="state === 'error'" role="alert" class="mt-4 flex gap-3 rounded-2xl bg-warning-subtle p-4 text-sm text-warning-foreground">
        <ExclamationTriangleIcon class="size-5 shrink-0" />{{ feedback }}
      </div>
      <div v-if="operation.id === 'trip'" class="mt-4 flex items-center gap-3 rounded-2xl bg-primary-subtle px-4 py-3 font-semibold text-primary">
        <span class="min-w-0 break-words">{{ values.from ?? operation.fields.find(f => f.key === 'from')?.value }}</span>
        <ArrowRightIcon class="size-5 shrink-0" />
        <span class="min-w-0 break-words">{{ values.to ?? operation.fields.find(f => f.key === 'to')?.value }}</span>
      </div>
      <dl v-if="state === 'review'" class="mt-4 divide-y divide-border-subtle text-sm">
        <div v-for="field in operation.fields" :key="field.key" class="flex justify-between gap-4 py-2">
          <dt class="text-ink-muted">{{ field.label }}</dt>
          <dd class="min-w-0 break-words text-right font-semibold">{{ field.type === 'date' ? formatDate(current(field), 'Sin completar') : current(field) || 'Sin completar' }}</dd>
        </div>
      </dl>
      <div v-else class="mt-5 grid gap-4 sm:grid-cols-2">
        <label v-for="field in operation.fields" :key="field.key" class="min-w-0">
          <span class="mb-1.5 block text-sm font-semibold">{{ field.label }}</span>
          <select v-if="field.options" :class="fieldClass" :value="current(field)" @change="emit('change', field.key, $event.target.value)">
            <option value="">Seleccioná una opción</option>
            <option v-for="option in field.options" :key="option">{{ option }}</option>
          </select>
          <input v-else :type="field.type" :class="fieldClass" :value="current(field)" @input="emit('change', field.key, $event.target.value)">
        </label>
      </div>
      <div class="mt-6 flex flex-wrap justify-end gap-3">
        <button :class="secondaryButton" @click="emit(state === 'review' ? 'edit' : 'cancel')">{{ state === 'review' ? 'Editar' : 'Cancelar' }}</button>
        <button v-if="state === 'review'" :class="primaryButton" @click="emit('confirm')">Confirmar</button>
        <button v-else-if="state === 'error'" :class="primaryButton" @click="emit('retry')">Reintentar</button>
        <button v-else :class="primaryButton" @click="emit('review')">Revisar</button>
      </div>
    </template>
    <template v-else-if="operation.rows">
      <div v-if="operation.bars" class="my-5">
        <p class="text-xs font-semibold text-ink-muted">Margen en {{ operation.unit }}</p>
        <p class="mt-1 text-3xl font-bold tabular-nums">{{ operation.metric }}</p>
        <div v-for="bar in operation.bars" :key="bar.label" class="mt-4 grid grid-cols-[auto_1fr_auto] items-center gap-3 text-xs tabular-nums">
          <span>{{ bar.label }}</span>
          <div class="rounded-full bg-surface-muted"><div class="h-2.5 rounded-full bg-primary" :style="{ width: bar.width + '%' }" /></div>
          <strong>{{ bar.value }}</strong>
        </div>
      </div>
      <input v-model="filter" type="search" placeholder="Buscar en los resultados" aria-label="Buscar en los resultados" class="my-4" :class="fieldClass">
      <table class="w-full text-sm" :aria-label="operation.title">
        <tbody class="divide-y divide-border-subtle">
          <tr v-for="[label, detail] in rows" :key="label">
            <th scope="row" class="py-3 text-left font-semibold">{{ label }}</th><td class="py-3 text-right">{{ detail }}</td>
          </tr>
        </tbody>
      </table>
      <p v-if="!rows.length" class="text-sm text-ink-muted">Sin coincidencias. Probá con otro término.</p>
    </template>
    <ol v-else class="mt-4 space-y-4">
      <li v-for="(step, index) in operation.steps" :key="step" class="flex items-start gap-3 text-sm leading-6">
        <span class="size-6 shrink-0 rounded-full bg-primary-subtle text-center font-bold text-primary">{{ index + 1 }}</span>{{ step }}
      </li>
    </ol>
  </article>
</template>
