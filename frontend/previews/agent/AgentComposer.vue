<script setup>
import { ref } from 'vue'
import { ArrowUpIcon, CameraIcon, MicrophoneIcon, PaperClipIcon } from '@heroicons/vue/24/outline'
import { iconButton } from '../../src/ui/buttons.js'

defineProps({ enabled: Boolean })
const emit = defineEmits(['send', 'attach', 'camera', 'voice'])
const message = ref('')
</script>

<template>
  <form class="rounded-[26px] bg-surface-raised p-3 shadow-card ring-1 ring-border-subtle focus-within:ring-2 focus-within:ring-primary" @submit.prevent="enabled && message.trim() && emit('send', message.trim())">
    <textarea v-model="message" rows="2" aria-label="Mensaje al agente" placeholder="Escribí lo que necesitás hacer…"
      class="block w-full resize-none bg-transparent px-3 py-1 text-base text-ink placeholder:text-ink-muted focus:outline-none" />
    <div class="flex items-center">
      <button v-for="[event, icon, label] in [['attach', PaperClipIcon, 'Adjuntar archivo'], ['camera', CameraIcon, 'Tomar foto'], ['voice', MicrophoneIcon, 'Dictar mensaje']]"
        :key="event" type="button" :class="iconButton" :disabled="!enabled" :aria-label="label" :title="label" @click="emit(event)">
        <component :is="icon" class="size-5" />
      </button>
      <button class="ml-auto grid size-11 place-items-center rounded-full bg-action text-action-foreground disabled:cursor-not-allowed" aria-label="Enviar mensaje" :disabled="!enabled || !message.trim()">
        <ArrowUpIcon class="size-5" stroke-width="2.5" />
      </button>
    </div>
  </form>
</template>
