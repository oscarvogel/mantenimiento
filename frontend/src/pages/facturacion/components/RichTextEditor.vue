<script setup>
/**
 * Editor de texto enriquecido (contenteditable + DOM, sin dependencias).
 *
 * El valor que viaja en el POST es el `<input type="hidden">` con el HTML
 * canónico saneado por `sanitizeRichHtml`; el área editable se construye con
 * nodos seguros (`stripToSafeNodes`), nunca con `innerHTML` crudo. El
 * formato se aplica con `execCommand` cuando existe (jsdom no lo implementa:
 * los botones no rompen) y el pegado inserta solo texto plano.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { RICHTEXT_MAX, RICHTEXT_SIZE_COMMANDS, RICHTEXT_SIZE_OPTIONS, richTextLength, sanitizeRichHtml, stripToSafeNodes } from '../richText.js'

const props = defineProps({
  modelValue: { type: String, default: '' },
  name: { type: String, required: true },
  id: { type: String, default: undefined },
  placeholder: { type: String, default: '' },
  maxLength: { type: Number, default: RICHTEXT_MAX },
  testId: { type: String, default: '' },
  ariaLabel: { type: String, default: '' },
})

const emit = defineEmits(['update:modelValue'])

const editorRef = ref(null)
const localValue = ref(props.modelValue ?? '')
const selectedSize = ref('')

const visibleLength = computed(() => richTextLength(props.modelValue ?? localValue.value ?? ''))
const exceeds = computed(() => visibleLength.value > props.maxLength)

const rebuild = () => {
  if (editorRef.value) stripToSafeNodes(editorRef.value, props.modelValue ?? '')
}

onMounted(rebuild)

watch(
  () => props.modelValue,
  (value) => {
    const next = value ?? ''
    if (next !== localValue.value) {
      localValue.value = next
      rebuild()
    }
  },
)

const syncFromEditor = () => {
  const raw = editorRef.value?.innerHTML ?? ''
  const clean = sanitizeRichHtml(raw)
  localValue.value = clean
  emit('update:modelValue', clean)
}

const exec = (command, value = null) => {
  if (typeof document !== 'undefined' && typeof document.execCommand === 'function') {
    try {
      return document.execCommand(command, false, value)
    } catch {
      return false
    }
  }

  return false
}

const focusEditor = () => {
  try {
    editorRef.value?.focus?.()
  } catch {
    // Sin foco no hay formato que aplicar; el contenido no se toca.
  }
}

const keepSelection = () => {}

const applyFormat = (command) => {
  focusEditor()
  // Siempre en modo etiquetas (`<b>`, `<i>`, `<u>`): el saneador solo
  // reconoce esas etiquetas y no `span` con font-weight/font-style.
  exec('styleWithCSS', false)
  exec(command)
  syncFromEditor()
}

const onSizeChange = (event) => {
  const size = String(event.target.value ?? '')
  selectedSize.value = ''
  if (!Object.hasOwn(RICHTEXT_SIZE_COMMANDS, size)) return

  focusEditor()
  try {
    // En modo CSS el comando devuelve keywords de la allowlist
    // (`x-small`, `small`, `large`, `x-large`) en lugar de `<font size>`.
    exec('styleWithCSS', true)
    exec('fontSize', RICHTEXT_SIZE_COMMANDS[size])
  } finally {
    // Se restaura el modo etiquetas para que bold/italic/underline sigan
    // produciendo `<b>/<i>/<u>` aunque el usuario aplique el tamaño primero.
    exec('styleWithCSS', false)
  }
  syncFromEditor()
}

const insertPlainText = (text) => {
  const editor = editorRef.value
  if (!editor || typeof document === 'undefined') return

  try {
    const selection = document.getSelection?.()
    if (selection && selection.rangeCount > 0 && editor.contains(selection.anchorNode)) {
      const range = selection.getRangeAt(0)
      range.deleteContents()
      const node = document.createTextNode(text)
      range.insertNode(node)
      range.setStartAfter(node)
      range.collapse(true)
      selection.removeAllRanges()
      selection.addRange(range)
      return
    }
  } catch {
    // Se inserta al final del editor.
  }

  editor.appendChild(document.createTextNode(text))
}

const onPaste = (event) => {
  event.preventDefault()
  const text = event.clipboardData?.getData?.('text/plain')
    ?? event.clipboardData?.getData?.('text')
    ?? ''
  if (String(text) === '') {
    syncFromEditor()
    return
  }

  focusEditor()
  const inserted = exec('insertText', String(text))
  if (!inserted) insertPlainText(String(text))
  syncFromEditor()
}
</script>

<template>
  <div>
    <div class="flex flex-wrap items-center gap-1 rounded-t-xl border border-border-subtle bg-surface-muted px-2 py-1.5">
      <button
        type="button"
        aria-label="Negrita"
        title="Negrita"
        :data-testid="testId ? `${testId}-negrita` : undefined"
        class="cursor-pointer rounded-lg px-2 py-1 text-xs font-semibold text-ink hover:bg-surface-subtle focus:outline-none focus:ring-2 focus:ring-primary/25"
        @mousedown.prevent="keepSelection"
        @click="applyFormat('bold')"
      >
        <strong aria-hidden="true">Negrita</strong>
      </button>
      <button
        type="button"
        aria-label="Cursiva"
        title="Cursiva"
        :data-testid="testId ? `${testId}-cursiva` : undefined"
        class="cursor-pointer rounded-lg px-2 py-1 text-xs font-semibold text-ink hover:bg-surface-subtle focus:outline-none focus:ring-2 focus:ring-primary/25"
        @mousedown.prevent="keepSelection"
        @click="applyFormat('italic')"
      >
        <em aria-hidden="true">Cursiva</em>
      </button>
      <button
        type="button"
        aria-label="Subrayado"
        title="Subrayado"
        :data-testid="testId ? `${testId}-subrayado` : undefined"
        class="cursor-pointer rounded-lg px-2 py-1 text-xs font-semibold text-ink hover:bg-surface-subtle focus:outline-none focus:ring-2 focus:ring-primary/25"
        @mousedown.prevent="keepSelection"
        @click="applyFormat('underline')"
      >
        <u aria-hidden="true">Subrayado</u>
      </button>
      <select
        :value="selectedSize"
        aria-label="Tamaño de letra"
        title="Tamaño de letra"
        :data-testid="testId ? `${testId}-tamano` : undefined"
        class="cursor-pointer rounded-lg bg-transparent px-2 py-1 text-xs font-semibold text-ink focus:outline-none focus:ring-2 focus:ring-primary/25"
        @change="onSizeChange"
      >
        <option value="">Tamaño</option>
        <option v-for="option in RICHTEXT_SIZE_OPTIONS" :key="option.value" :value="option.value">{{ option.label }}</option>
      </select>
    </div>

    <div
      ref="editorRef"
      :id="id"
      contenteditable="true"
      role="textbox"
      aria-multiline="true"
      :aria-label="ariaLabel || placeholder || 'Texto enriquecido'"
      :aria-invalid="exceeds ? 'true' : undefined"
      :data-placeholder="placeholder"
      :data-testid="testId ? `${testId}-editor` : undefined"
      class="rich-text-editor min-h-[8rem] w-full whitespace-pre-line break-words rounded-b-xl border border-t-0 border-border-subtle bg-surface-muted px-3 py-2 text-sm text-ink focus:outline-none focus:ring-2 focus:ring-primary/25"
      :class="{ 'border-danger': exceeds }"
      @input="syncFromEditor"
      @paste="onPaste"
      @blur="syncFromEditor"
    ></div>

    <input type="hidden" :name="name" :value="modelValue ?? ''" />

    <p
      class="mt-1 text-right text-xs"
      :class="exceeds ? 'font-semibold text-danger-strong' : 'text-ink-muted'"
      :data-testid="testId ? `${testId}-contador` : undefined"
    >
      {{ visibleLength }} / {{ maxLength }}
    </p>
  </div>
</template>

<style scoped>
.rich-text-editor:empty::before {
  content: attr(data-placeholder);
  color: var(--ink-subtle, #64748b);
  pointer-events: none;
}
</style>
