<script setup>
import { computed, ref, watch } from 'vue'

// Combo de búsqueda para elegir un concepto del catálogo. Se escribe, se filtra y se
// guarda lo elegido: si el texto no coincide con ninguna opción, el valor queda vacío y
// el formulario no envía un concepto inventado.
const props = defineProps({
  concepts: { type: Array, required: true },
  modelValue: { type: [String, Number], default: '' },
  inputId: { type: String, required: true },
  name: { type: String, default: '' },
  placeholder: { type: String, default: 'Buscar concepto por nombre' },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const query = ref('')
const open = ref(false)

const selected = computed(() => props.concepts.find((concept) => String(concept.id) === String(props.modelValue)) ?? null)
watch(selected, (concept) => { query.value = concept ? concept.name : '' }, { immediate: true })

const normalize = (value) => String(value ?? '')
  .toLowerCase()
  .normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '')

const matches = computed(() => {
  const needle = normalize(query.value)
  if (!needle) return props.concepts
  return props.concepts.filter((concept) => normalize(concept.name).includes(needle))
})

const choose = (concept) => {
  emit('update:modelValue', String(concept.id))
  query.value = concept.name
  open.value = false
}

const onInput = () => {
  open.value = true
  // El texto dejó de ser el concepto elegido: no se guarda nada hasta que se elija uno.
  if (selected.value && normalize(query.value) !== normalize(selected.value.name)) emit('update:modelValue', '')
}

const onBlur = () => {
  // Sin concepto elegido el texto no puede quedar como si fuera una opción.
  if (!selected.value) query.value = ''
  setTimeout(() => { open.value = false }, 120)
}
</script>

<template>
  <div class="relative">
    <input
      :id="inputId"
      v-model="query"
      type="text"
      autocomplete="off"
      :placeholder="placeholder"
      :disabled="disabled"
      class="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-ink"
      role="combobox"
      :aria-expanded="open"
      :aria-controls="`${inputId}-list`"
      @input="onInput"
      @focus="open = true"
      @blur="onBlur"
    />
    <input v-if="name" type="hidden" :name="name" :value="modelValue" />
    <ul
      v-if="open && matches.length"
      :id="`${inputId}-list`"
      class="absolute z-20 mt-1 max-h-52 w-full overflow-y-auto rounded-lg border border-border bg-surface-raised shadow-card"
      role="listbox"
    >
      <li v-for="concept in matches" :key="concept.id">
        <button
          type="button"
          class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-surface-muted"
          @mousedown.prevent="choose(concept)"
        >
          <span class="font-semibold text-ink">{{ concept.name }}</span>
          <span class="text-xs text-ink-muted">{{ concept.category }} · $ {{ concept.unitPrice }}</span>
        </button>
      </li>
    </ul>
    <p v-else-if="open" class="mt-1 text-xs text-ink-muted">No hay conceptos que coincidan.</p>
  </div>
</template>
