<script setup>
import { computed } from 'vue'
import { formatMoney } from '../../../ui/format.js'

/**
 * Evolución mensual del resultado: barras de facturación y costo, y una línea
 * de margen. Los meses sin resultado quedan sin barra, no en cero.
 */
const props = defineProps({
  rows: { type: Array, default: () => [] },
  monthLabel: { type: Function, default: (key) => String(key) },
  maxMonths: { type: Number, default: 12 },
})

const WIDTH = 760
const HEIGHT = 260
const PAD = { left: 72, right: 18, top: 18, bottom: 34 }
const PLOT_W = WIDTH - PAD.left - PAD.right
const PLOT_H = HEIGHT - PAD.top - PAD.bottom

const compactMoney = new Intl.NumberFormat('es-AR', {
  style: 'currency',
  currency: 'ARS',
  notation: 'compact',
  maximumFractionDigits: 1,
})
const money = (value) => formatMoney(value, { empty: 'Sin datos' })
const numeric = (value) => (value === null || value === undefined ? null : Number(value))

const data = computed(() => props.rows
  .filter((row) => row && row.key)
  .slice(-props.maxMonths)
  .map((row) => ({
    key: row.key,
    label: props.monthLabel(row.key),
    revenue: numeric(row.revenue),
    cost: numeric(row.operating_cost),
    margin: numeric(row.margin),
  })))

const maximum = computed(() => {
  const values = data.value.flatMap((row) => [row.revenue, row.cost, row.margin]).filter((value) => value !== null)
  return {
    min: Math.min(0, ...values),
    max: Math.max(0, ...values),
  }
})
const span = computed(() => maximum.value.max - maximum.value.min)
const hasData = computed(() => data.value.length > 0 && span.value > 0)
const step = computed(() => (data.value.length > 0 ? PLOT_W / data.value.length : PLOT_W))
const barWidth = computed(() => Math.min(22, Math.max(6, step.value * 0.2)))

const x = (index) => PAD.left + step.value * (index + 0.5)
const y = (value) => PAD.top + ((maximum.value.max - value) / span.value) * PLOT_H
const zeroY = computed(() => y(0))
const grid = computed(() => [0, 0.25, 0.5, 0.75, 1].map((ratio) => {
  const value = maximum.value.min + span.value * ratio
  return { ratio, value, y: y(value) }
}))
const marginPoints = computed(() => data.value
  .map((row, index) => (row.margin === null ? null : { x: x(index), y: y(row.margin), value: row.margin, label: row.label }))
  .filter(Boolean))
const marginPath = computed(() => marginPoints.value
  .map((point, index) => `${index === 0 ? 'M' : 'L'} ${point.x.toFixed(1)} ${point.y.toFixed(1)}`)
  .join(' '))
const xLabelStep = computed(() => (data.value.length > 8 ? 2 : 1))
const description = computed(() => data.value
  .map((row) => `${row.label}: facturación ${money(row.revenue)}, costo ${money(row.cost)}, margen ${money(row.margin)}`)
  .join('. '))
</script>

<template>
  <article class="rounded-xl border border-border bg-surface-raised p-5 shadow-card sm:p-6">
    <h3 class="text-base font-bold text-ink">Evolución mensual</h3>
    <p class="mt-1 text-sm leading-6 text-ink-muted">
      Facturación, costo operativo y margen de los viajes con resultado. Los meses sin datos no se dibujan como cero.
    </p>

    <div v-if="hasData" class="mt-4 overflow-x-auto">
      <svg
        :viewBox="`0 0 ${WIDTH} ${HEIGHT}`"
        class="h-auto w-full min-w-[36rem]"
        role="img"
        :aria-label="`Evolución mensual del resultado. ${description}`"
      >
        <g aria-hidden="true">
          <line
            v-for="line in grid"
            :key="`grid-${line.ratio}`"
            :x1="PAD.left"
            :x2="WIDTH - PAD.right"
            :y1="line.y"
            :y2="line.y"
            stroke="rgb(var(--border-subtle))"
            stroke-width="1"
          />
          <line
            v-if="maximum.min < 0"
            :x1="PAD.left"
            :x2="WIDTH - PAD.right"
            :y1="zeroY"
            :y2="zeroY"
            stroke="rgb(var(--ink-subtle))"
            stroke-width="1.5"
          />
          <text
            v-for="line in grid"
            :key="`axis-${line.ratio}`"
            :x="PAD.left - 8"
            :y="line.y + 4"
            text-anchor="end"
            fill="rgb(var(--ink-muted))"
            font-size="10"
          >{{ compactMoney.format(line.value) }}</text>

          <g v-for="(row, index) in data" :key="`bars-${row.key}`">
            <rect
              v-if="row.revenue !== null"
              :x="x(index) - barWidth - 1"
              :y="y(row.revenue)"
              :width="barWidth"
              :height="Math.max(0, zeroY - y(row.revenue))"
              rx="2"
              fill="rgb(var(--primary))"
            >
              <title>{{ row.label }} · Facturación: {{ money(row.revenue) }}</title>
            </rect>
            <rect
              v-if="row.cost !== null"
              :x="x(index) + 1"
              :y="y(row.cost)"
              :width="barWidth"
              :height="Math.max(0, zeroY - y(row.cost))"
              rx="2"
              fill="rgb(var(--accent))"
            >
              <title>{{ row.label }} · Costo: {{ money(row.cost) }}</title>
            </rect>
            <text
              v-if="index % xLabelStep === 0"
              :x="x(index)"
              :y="HEIGHT - 12"
              text-anchor="middle"
              fill="rgb(var(--ink-muted))"
              font-size="10"
            >{{ row.label }}</text>
          </g>

          <path
            v-if="marginPoints.length > 1"
            :d="marginPath"
            fill="none"
            stroke="rgb(var(--success))"
            stroke-width="2.5"
            stroke-linecap="round"
            stroke-linejoin="round"
          />
          <circle
            v-for="point in marginPoints"
            :key="`margin-${point.label}`"
            :cx="point.x"
            :cy="point.y"
            r="4"
            fill="rgb(var(--surface-raised))"
            stroke="rgb(var(--success))"
            stroke-width="2.5"
          >
            <title>{{ point.label }} · Margen: {{ money(point.value) }}</title>
          </circle>
        </g>
      </svg>
    </div>
    <p v-else role="status" class="mt-4 rounded-lg bg-surface-subtle px-4 py-5 text-sm text-ink-muted">
      No hay meses con resultado para graficar.
    </p>

    <ul class="mt-4 flex flex-wrap gap-4 text-xs text-ink-muted">
      <li class="inline-flex items-center gap-2"><span class="size-2.5 rounded-sm bg-primary" aria-hidden="true"></span>Facturación</li>
      <li class="inline-flex items-center gap-2"><span class="size-2.5 rounded-sm bg-accent" aria-hidden="true"></span>Costo operativo</li>
      <li class="inline-flex items-center gap-2"><span class="h-0.5 w-3 bg-success" aria-hidden="true"></span>Margen</li>
    </ul>
  </article>
</template>
