<script setup>
import { primaryButtonSm, secondaryButtonSm } from '../../../ui/buttons.js'

defineProps({ toolCall: { type: Object, required: true }, disabled: Boolean })
defineEmits(['confirm', 'cancel', 'correct'])
</script>

<template>
  <section class="my-2 space-y-3 rounded-2xl bg-warning-subtle p-4 text-sm text-warning-foreground">
    <h3 class="font-bold">{{ toolCall.preview.title || 'Revisá la operación' }}</h3>
    <p>{{ toolCall.preview.summary }}</p>
    <dl v-if="toolCall.preview.items?.length">
      <div v-for="(item, index) in toolCall.preview.items" :key="index" class="flex flex-wrap justify-between gap-2">
        <dt>{{ item.label }}</dt>
        <dd class="font-semibold">{{ item.value }}</dd>
      </div>
    </dl>
    <div class="flex flex-wrap gap-2">
      <button type="button" :class="primaryButtonSm" :disabled="disabled" @click="$emit('confirm')">Confirmar</button>
      <button type="button" :class="secondaryButtonSm" :disabled="disabled" @click="$emit('correct')">Corregir</button>
      <button type="button" :class="secondaryButtonSm" :disabled="disabled" @click="$emit('cancel')">Cancelar</button>
    </div>
  </section>
</template>
