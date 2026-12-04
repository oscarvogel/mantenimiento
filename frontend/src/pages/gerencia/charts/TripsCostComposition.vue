<script setup>
import { computed } from 'vue'
import { formatMoney, formatNumber } from '../../../ui/format.js'

/**
 * Composición del costo operativo del período. Cada porción lleva su importe y
 * su porcentaje en la leyenda, así que no depende solo del color.
 */
const props = defineProps({
  items: { type: Array, default: () => [] },
})

const RADIUS = 42
const CIRCUMFERENCE = 2 * Math.PI * RADIUS

const money = (value) => formatMoney(value, { empty: 'Sin datos' })
const data = computed(() => props.items
  .map((item) => ({
    key: item.key,
    label: item.label,
    color: item.color,
    value: item.value === null || item.value === undefined ? 0 : Number(item.value),
  }))
  .filter((item) => item.value > 0))
const total = computed(() => data.value.reduce((sum, item) => sum + item.value, 0))
const segments = computed(() => {
  let offset = 0
  return data.value.map((item) => {
    const length = total.value > 0 ? (item.value / total.value) * CIRCUMFERENCE : 0
    const segment = {
      ...item,
      length,
      offset,
      percentage: total.value > 0 ? (item.value / total.value) * 100 : 0,
    }
    offset += length
    return segment
  })
})
</script>

<template>
  <article class="rounded-xl border border-border bg-surface-raised p-5 shadow-card sm:p-6">
    <h3 class="text-base font-bold text-ink">Composición del costo operativo de viajes</h3>
    <p class="mt-1 text-sm leading-6 text-ink-muted">
      Cómo se reparte el costo operativo de los viajes con resultado. No incluye mantenimiento: ese costo se
      muestra en la tarjeta Mantenimiento y en Resultado por camión.
    </p>

    <div v-if="total > 0" class="mt-5 flex flex-col items-center gap-5 sm:flex-row sm:justify-center sm:gap-7">
      <div
        class="relative size-40 shrink-0"
        role="img"
        :aria-label="`Costo operativo total ${money(total)}: ${segments.map((segment) => `${segment.label} ${money(segment.value)}`).join(', ')}`"
      >
        <svg class="size-full -rotate-90" viewBox="0 0 100 100" aria-hidden="true">
          <circle cx="50" cy="50" :r="RADIUS" fill="none" stroke="rgb(var(--surface-muted))" stroke-width="12" />
          <circle
            v-for="segment in segments"
            :key="segment.key"
            cx="50"
            cy="50"
            :r="RADIUS"
            fill="none"
            :stroke="segment.color"
            stroke-width="12"
            :stroke-dasharray="`${segment.length} ${CIRCUMFERENCE - segment.length}`"
            :stroke-dashoffset="-segment.offset"
            stroke-linecap="butt"
          />
        </svg>
        <div class="absolute inset-0 flex flex-col items-center justify-center px-6 text-center">
          <span class="text-lg font-bold tracking-tight text-ink">{{ money(total) }}</span>
          <span class="text-xs text-ink-muted">costo operativo</span>
        </div>
      </div>
      <ul class="grid w-full gap-2 sm:max-w-xs">
        <li v-for="segment in segments" :key="segment.key" class="flex items-center justify-between gap-3 text-sm">
          <span class="inline-flex min-w-0 items-center gap-2 text-ink-muted">
            <span class="size-2.5 shrink-0 rounded-full" :style="{ backgroundColor: segment.color }" aria-hidden="true"></span>
            <span class="truncate">{{ segment.label }}</span>
          </span>
          <span class="shrink-0 text-right">
            <span class="font-semibold tabular-nums text-ink">{{ money(segment.value) }}</span>
            <span class="block text-xs tabular-nums text-ink-muted">{{ formatNumber(segment.percentage, 1) }}%</span>
          </span>
        </li>
      </ul>
    </div>
    <p v-else role="status" class="mt-4 rounded-lg bg-surface-subtle px-4 py-5 text-sm text-ink-muted">
      No hay costos con importe para graficar.
    </p>
  </article>
</template>
