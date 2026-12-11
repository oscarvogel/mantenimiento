<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { CheckIcon, ChevronUpDownIcon, PlusIcon, XMarkIcon } from '@heroicons/vue/20/solid'
import { fieldClass } from '../helpers.js'

const props = defineProps({
  modelValue: { type: [String, Number, Array, null], default: null },
  options: { type: Array, default: () => [] },
  name: { type: String, required: true },
  placeholder: { type: String, default: 'Seleccioná una opción' },
  multiple: { type: Boolean, default: false },
  required: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  clearable: { type: Boolean, default: true },
  emptyLabel: { type: String, default: 'Sin resultados' },
  searchUrl: { type: String, default: '' },
  allowCreate: { type: Boolean, default: false },
  createLabel: { type: String, default: 'Dar de alta «:term»' },
  id: { type: String, default: '' },
  // Clave del JSON de búsqueda remota. Las localidades responden
  // `{ localities: [...] }`; un cliente puede responder `{ clientes: [...] }`.
  resultsKey: { type: String, default: 'localities' },
  // Convierte un resultado remoto en { value, label, hint }. Si no se pasa,
  // se conserva el contrato histórico de localidades.
  toOption: { type: Function, default: null },
  searchingLabel: { type: String, default: 'Buscando localidades…' },
  searchErrorMessage: { type: String, default: 'No se pudo buscar la localidad' },
})
const emit = defineEmits(['update:modelValue', 'create', 'select', 'clear'])

const root = ref(null)
const input = ref(null)
const open = ref(false)
const query = ref('')
const highlighted = ref(-1)
const remoteOptions = ref([])
const knownRemoteOptions = ref([])
const searching = ref(false)
let searchSequence = 0

const same = (a, b) => String(a ?? '') === String(b ?? '')
const selectedValues = computed(() => {
  if (props.multiple) return Array.isArray(props.modelValue) ? props.modelValue : []
  return props.modelValue === null || props.modelValue === undefined || props.modelValue === '' ? [] : [props.modelValue]
})
const selectedOptions = computed(() => selectedValues.value
  .map((value) => [...props.options, ...knownRemoteOptions.value, ...remoteOptions.value].find((option) => same(option.value, value)))
  .filter(Boolean))
const labelFor = (value) => selectedOptions.value.find((option) => same(option.value, value))?.label ?? String(value ?? '')
const displayText = computed(() => props.multiple ? '' : (selectedOptions.value[0]?.label ?? ''))
const hasSelection = computed(() => selectedValues.value.length > 0)
const filtered = computed(() => {
  const term = query.value.trim().toLowerCase()
  if (props.searchUrl) return term.length >= 2 ? remoteOptions.value : []
  if (term === '') return props.options.slice(0, 50)

  return props.options
    .filter((option) => `${option.label} ${option.hint ?? ''} ${option.value}`.toLowerCase().includes(term))
    .slice(0, 50)
})
const inputValue = computed(() => open.value ? query.value : displayText.value)

// "Crear" solo se ofrece si el texto no coincide con una opción existente,
// comparando sin distinguir mayúsculas ni espacios extremos. Así no se intenta
// crear un duplicado ni se tapa la opción real.
const normalized = (value) => String(value ?? '').trim().toLowerCase()
const createTerm = computed(() => query.value.trim())
const showCreate = computed(() => props.allowCreate
  && !searching.value
  && createTerm.value.length >= 2
  && !filtered.value.some((option) => normalized(option.label) === normalized(createTerm.value)))
const itemCount = computed(() => filtered.value.length + (showCreate.value ? 1 : 0))
const createText = computed(() => props.createLabel.replace(':term', createTerm.value))

const openList = () => {
  if (props.disabled) return
  open.value = true
  query.value = ''
  highlighted.value = filtered.value.length > 0 ? 0 : -1
}
const searchRemote = async (term) => {
  if (!props.searchUrl) return
  const queryText = term.trim()
  const current = ++searchSequence
  if (queryText.length < 2) {
    remoteOptions.value = []
    searching.value = false
    return
  }
  searching.value = true
  try {
    const separator = props.searchUrl.includes('?') ? '&' : '?'
    const response = await fetch(`${props.searchUrl}${separator}q=${encodeURIComponent(queryText)}`, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) throw new Error(props.searchErrorMessage)
    const result = await response.json()
    if (current === searchSequence) {
      const list = Array.isArray(result?.[props.resultsKey]) ? result[props.resultsKey] : []
      remoteOptions.value = list.map((item) => props.toOption
        ? props.toOption(item)
        : { value: item.id, label: item.label })
      const known = new Map(knownRemoteOptions.value.map((option) => [String(option.value), option]))
      remoteOptions.value.forEach((option) => known.set(String(option.value), option))
      knownRemoteOptions.value = [...known.values()]
    }
  } catch {
    if (current === searchSequence) remoteOptions.value = []
  } finally {
    if (current === searchSequence) searching.value = false
  }
}
const closeList = () => {
  open.value = false
  query.value = ''
  highlighted.value = -1
}
const onFocus = () => {
  if (!open.value) openList()
}
const onInput = (event) => {
  open.value = true
  query.value = event.target.value
  highlighted.value = itemCount.value > 0 ? 0 : -1
  if (props.searchUrl) searchRemote(query.value)
}
const select = (option) => {
  if (props.multiple) {
    const exists = selectedValues.value.some((value) => same(value, option.value))
    emit('update:modelValue', exists ? selectedValues.value : [...selectedValues.value, option.value])
    query.value = ''
    open.value = true
    highlighted.value = 0
  } else {
    emit('update:modelValue', option.value)
    closeList()
  }
  emit('select', option)
  input.value?.focus()
}
const createFromQuery = () => {
  const term = query.value.trim()
  if (term.length < 2) return
  emit('create', term)
  closeList()
}
const remove = (value) => {
  if (props.multiple) {
    emit('update:modelValue', selectedValues.value.filter((item) => !same(item, value)))
  } else {
    emit('update:modelValue', null)
    emit('clear')
  }
  input.value?.focus()
}
const clear = () => {
  emit('update:modelValue', props.multiple ? [] : null)
  emit('clear')
  closeList()
  input.value?.focus()
}
const toggle = () => {
  if (open.value) closeList()
  else {
    openList()
    input.value?.focus()
  }
}
const onKeydown = (event) => {
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    if (!open.value) openList()
    else highlighted.value = Math.min(itemCount.value - 1, highlighted.value + 1)
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    highlighted.value = Math.max(0, highlighted.value - 1)
  } else if (event.key === 'Enter') {
    event.preventDefault()
    const option = filtered.value[highlighted.value]
    if (option) select(option)
    else if (showCreate.value) createFromQuery()
  } else if (event.key === 'Escape') {
    event.preventDefault()
    closeList()
  } else if (event.key === 'Tab') {
    closeList()
  } else if (event.key === 'Backspace' && query.value === '' && props.multiple && hasSelection.value) {
    remove(selectedValues.value[selectedValues.value.length - 1])
  }
}
const onClickOutside = (event) => {
  if (root.value && !root.value.contains(event.target)) closeList()
}

onMounted(() => document.addEventListener('mousedown', onClickOutside))
onBeforeUnmount(() => document.removeEventListener('mousedown', onClickOutside))
</script>

<template>
  <div ref="root" class="relative">
    <div
      :class="[fieldClass, 'flex min-h-11 flex-wrap items-center gap-1.5 py-1.5 pr-16', disabled ? 'cursor-not-allowed opacity-60' : 'cursor-text']"
      @click="input?.focus()"
    >
      <!--
        El input va primero en el DOM y las etiquetas se ordenan visualmente
        antes con `order`. Un selector múltiple suele ir dentro de un <label>;
        si el primer control del label fuera el botón de quitar de una etiqueta,
        cualquier clic no interactivo (por ejemplo, al soltar el mouse sobre la
        lista) lo activaría y borraría la selección recién hecha.
      -->
      <input
        ref="input"
        :id="id || undefined"
        type="text"
        :value="inputValue"
        :placeholder="multiple && hasSelection ? '' : placeholder"
        :required="required && !hasSelection"
        :disabled="disabled"
        :aria-expanded="open"
        role="combobox"
        autocomplete="off"
        class="order-last min-w-24 flex-1 border-0 bg-transparent p-0 text-sm text-ink placeholder:text-ink-subtle focus:outline-none focus:ring-0 disabled:cursor-not-allowed"
        @focus="onFocus"
        @input="onInput"
        @keydown="onKeydown"
      />
      <template v-if="multiple">
        <span
          v-for="value in selectedValues"
          :key="value"
          class="inline-flex max-w-full items-center gap-1 rounded-md bg-primary-subtle px-2 py-1 text-xs font-semibold text-primary"
        >
          <span class="truncate">{{ labelFor(value) }}</span>
          <button v-if="!disabled" type="button" class="shrink-0 rounded-sm p-0.5 hover:bg-primary/10" :aria-label="`Quitar ${labelFor(value)}`" @click.stop="remove(value)">
            <XMarkIcon class="size-3" aria-hidden="true" />
          </button>
        </span>
      </template>
    </div>

    <button
      v-if="clearable && hasSelection && !disabled"
      type="button"
      class="absolute right-8 top-1/2 -translate-y-1/2 rounded-md p-1 text-ink-muted hover:bg-surface-muted hover:text-ink"
      aria-label="Limpiar selección"
      @mousedown.prevent
      @click.stop="clear"
    >
      <XMarkIcon class="size-4" aria-hidden="true" />
    </button>
    <button
      type="button"
      class="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1 text-ink-muted hover:bg-surface-muted hover:text-ink"
      :disabled="disabled"
      aria-label="Abrir opciones"
      @mousedown.prevent
      @click.stop="toggle"
    >
      <ChevronUpDownIcon class="size-4" aria-hidden="true" />
    </button>

    <input v-if="!multiple" type="hidden" :name="name" :value="selectedValues[0] ?? ''" />
    <template v-else>
      <input v-for="value in selectedValues" :key="`hidden-${value}`" type="hidden" :name="name" :value="value" />
    </template>

    <ul v-if="open" class="absolute z-50 mt-1 max-h-64 w-full overflow-auto rounded-card bg-surface-raised py-1 shadow-xl" role="listbox">
      <li v-if="searching" class="px-3 py-2 text-sm text-ink-muted">{{ searchingLabel }}</li>
      <li v-else-if="props.searchUrl && query.trim().length < 2" class="px-3 py-2 text-sm text-ink-muted">Escribí al menos dos letras para buscar.</li>
      <li v-else-if="filtered.length === 0" class="px-3 py-2 text-sm text-ink-muted">{{ emptyLabel }}</li>
      <li v-for="(option, index) in filtered" :key="option.value">
        <button
          type="button"
          class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm"
          :class="index === highlighted ? 'bg-primary-subtle text-primary' : 'text-ink hover:bg-surface-muted'"
          role="option"
          :aria-selected="selectedValues.some((value) => same(value, option.value))"
          @mousedown.prevent="select(option)"
          @mouseenter="highlighted = index"
        >
          <span class="min-w-0 flex-1">
            <span class="block truncate font-medium">{{ option.label }}</span>
            <span v-if="option.hint" class="block truncate text-xs text-ink-muted">{{ option.hint }}</span>
          </span>
          <CheckIcon v-if="selectedValues.some((value) => same(value, option.value))" class="size-4 shrink-0 text-primary" aria-hidden="true" />
        </button>
      </li>
      <li v-if="showCreate" class="border-t border-border-subtle">
        <button
          type="button"
          class="flex w-full items-center gap-2 px-3 py-2.5 text-left text-sm font-semibold hover:bg-primary-subtle"
          :class="highlighted === filtered.length ? 'bg-primary-subtle text-primary' : 'text-primary'"
          role="option"
          :aria-selected="highlighted === filtered.length"
          @mousedown.prevent="createFromQuery"
          @mouseenter="highlighted = filtered.length"
        >
          <PlusIcon class="size-4 shrink-0" aria-hidden="true" />
          <span class="min-w-0 truncate">{{ createText }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>
