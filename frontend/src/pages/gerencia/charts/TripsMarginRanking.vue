<script setup>
import { computed } from 'vue'

/**
 * Ranking de margen con barras alrededor del cero: a la derecha el margen
 * positivo, a la izquierda la pérdida. El valor va escrito, así que el signo
 * no depende del color.
 */
const props = defineProps({
  title: { type: String, required: true },
  description: { type: String, default: '' },
  items: { type: Array, default: () => [] },
  formatter: { type: Function, default: (value) => String(value) },
  emptyText: { type: String, default: 'Sin datos suficientes para este período.' },
  limit: { type: Number, default: 8 },
})

const data = computed(() => props.items
  .filter((item) => item.value !== null && item.value !== undefined && Number.isFinite(Number(item.value)))
  .map((item) => ({ key: item.key, label: item.label, value: Number(item.value) }))
  .sort((a, b) => b.value - a.value))
const visible = computed(() => data.value.slice(0, props.limit))
const hidden = computed(() => Math.max(0, data.value.length - visible.value.length))
const maximum = computed(() => Math.max(0, ...data.value.map((item) => Math.abs(item.value))))
const hasData = computed(() => data.value.length > 0 && maximum.value > 0)
const width = (value) => (maximum.value <= 0 ? 0 : Math.max(1, (Math.abs(value) / maximum.value) * 50))
const tone = (value) => (value < 0 ? 'text-danger-strong' : 'text-success-strong')
const bar = (value) => (value < 0 ? 'bg-danger' : 'bg-success')
</script>

<template>
  <article class="rounded-xl border border-border bg-surface-raised p-5 shadow-card sm:p-6">
    <h3 class="text-base font-bold text-ink">{{ title }}</h3>
    <p v-if="description" class="mt-1 text-sm leading-6 text-ink-muted">{{ description }}</p>

    <ul v-if="hasData" class="mt-4 space-y-3" :aria-label="title">
      <li v-for="item in visible" :key="item.key" :title="`${item.label}: ${formatter(item.value)}`">
        <div class="mb-1 flex items-baseline justify-between gap-3 text-sm">
          <span class="min-w-0 truncate font-medium text-ink">{{ item.label }}</span>
          <span class="shrink-0 tabular-nums" :class="tone(item.value)">{{ formatter(item.value) }}</span>
        </div>
        <div class="relative h-2 rounded-full bg-surface-muted" aria-hidden="true">
          <span class="absolute inset-y-[-3px] left-1/2 w-px bg-border-strong"></span>
          <span
            class="absolute inset-y-0"
            :class="[bar(item.value), item.value < 0 ? 'rounded-l-full' : 'rounded-r-full']"
            :style="{
              width: `${width(item.value)}%`,
              left: item.value < 0 ? `${50 - width(item.value)}%` : '50%',
            }"
          ></span>
        </div>
      </li>
    </ul>
    <p v-else role="status" class="mt-4 rounded-lg bg-surface-subtle px-4 py-5 text-sm text-ink-muted">{{ emptyText }}</p>

    <p v-if="hidden > 0" class="mt-3 text-xs text-ink-muted">Y {{ hidden }} más con valores menores.</p>
    <p v-if="hasData" class="mt-3 text-xs text-ink-muted">A la derecha, margen positivo; a la izquierda, pérdida.</p>
  </article>
</template>
