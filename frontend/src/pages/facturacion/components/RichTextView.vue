<script setup>
/**
 * Visor de texto enriquecido: construye nodos DOM seguros desde el HTML
 * saneado, sin `v-html`. Si el texto queda vacío no renderiza nada.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { richTextToPlain, stripToSafeNodes } from '../richText.js'

const props = defineProps({
  html: { type: String, default: '' },
})

const rootRef = ref(null)
const hasContent = computed(() => richTextToPlain(props.html ?? '').trim() !== '')

const rebuild = () => {
  if (rootRef.value) stripToSafeNodes(rootRef.value, props.html ?? '')
}

onMounted(rebuild)
watch(() => props.html, () => nextTick(rebuild))
</script>

<template>
  <div v-if="hasContent" ref="rootRef" class="whitespace-pre-line break-words"></div>
</template>
