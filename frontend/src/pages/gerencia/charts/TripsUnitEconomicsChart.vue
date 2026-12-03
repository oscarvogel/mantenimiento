<script setup>
import { computed } from 'vue'
import { formatMoney } from '../../../ui/format.js'

/**
 * Economía unitaria del período: facturación y costo por kilómetro. La brecha
 * entre las dos líneas es el margen por kilómetro, independiente del volumen
 * y de la inflación de los importes absolutos.
 */
const props = defineProps({
  rows: { type: Array, default: () => [] },
  monthLabel: { type: Function, default: (key) => String(key) },
  maxMonths: { type: Number, default: 12 },
})

const WIDTH = 760
const HEIGHT = 260
const PAD = { left: 64, right: 18, top: 18, bottom: 34 }
const PLOT_W = WIDTH - PAD.left - PAD.right
const PLOT_H = HEIGHT - PAD.top - PAD.bottom

const compactMoney = new Intl.NumberFormat('es-AR', {
  style: 'currency',
  currency: 'ARS',
  notation: 'compact',
  maximumFractionDigits: 1,
})
const money = (value) => formatMoney(value, { cents: true, empty: 'Sin datos' })
const numeric = (value) => (value === null || value === undefined ? null : Number(value))

const data = computed(() => props.rows
  .filter((row) => row && row.key)
  .slice(-props.maxMonths)
  .map((row) => ({
    key: row.key,
    label: props.monthLabel(row.key),
    revenue: numeric(row.revenue_per_km),
    cost: numeric(row.cost_per_km),
  })))

const maximum = computed(() => Math.max(
  0,
  ...data.value.flatMap((row) => [row.revenue ?? 0, row.cost ?? 0]),
))
const hasData = computed(() => data.value.length > 0 && maximum.value > 0)
const top = computed(() => maximum.value * 1.15)
const step = computed(() => (data.value.length > 0 ? PLOT_W / data.value.length : PLOT_W))

const x = (index) => PAD.left + step.value * (index + 0.5)
const y = (value) => PAD.top + PLOT_H - (value / top.value) * PLOT_H
const grid = computed(() => [0, 0.25, 0.5, 0.75, 1].map((ratio) => ({
  ratio,
  value: top.value * ratio,
  y: PAD.top + PLOT_H - PLOT_H * ratio,
})))

const revenuePoints = computed(() => data.value
  .map((row, index) => (row.revenue === null ? null : { x: x(index), y: y(row.revenue), value: row.revenue, label: row.label }))
  .filter(Boolean))
const costPoints = computed(() => data.value
  .map((row, index) => (row.cost === null ? null : { x: x(index), y: y(row.cost), value: row.cost, label: row.label }))
  .filter(Boolean))
const line = (points) => points.map((point, index) => `${index === 0 ? 'M' : 'L'} ${point.x.toFixed(1)} ${point.y.toFixed(1)}`).join(' ')
const revenuePath = computed(() => line(revenuePoints.value))
const costPath = computed(() => line(costPoints.value))
const areaPath = computed(() => {
  if (revenuePoints.value.length < 2 || costPoints.value.length < 2) return ''
  const forward = revenuePoints.value.map((point) => `${point.x.toFixed(1)} ${point.y.toFixed(1)}`)
  const backward = [...costPoints.value].reverse().map((point) => `${point.x.toFixed(1)} ${point.y.toFixed(1)}`)
  return `M ${forward.join(' L ')} L ${backward.join(' L ')} Z`
})
const xLabelStep = computed(() => (data.value.length > 8 ? 2 : 1))
const description = computed(() => data.value
  .map((row) => `${row.label}: facturación ${money(row.revenue)} por km, costo ${money(row.cost)} por km`)
  .join('. '))
</script>

<template>
  <article class="rounded-xl border border-border bg-surface-raised p-5 shadow-card sm:p-6">
    <h3 class="text-base font-bold text-ink">Facturación y costo por km</h3>
    <p class="mt-1 text-sm leading-6 text-ink-muted">
      Economía unitaria del período. La brecha entre las líneas es el margen por km: si el costo supera la
      facturación, la brecha se invierte.
    </p>

    <div v-if="hasData" class="mt-4 overflow-x-auto">
      <svg
        :viewBox="`0 0 ${WIDTH} ${HEIGHT}`"
        class="h-auto w-full min-w-[36rem]"
        role="img"
        :aria-label="`Facturación y costo por km. ${description}`"
      >
        <g aria-hidden="true">
          <line
            v-for="lineItem in grid"
            :key="`grid-${lineItem.ratio}`"
            :x1="PAD.left"
            :x2="WIDTH - PAD.right"
            :y1="lineItem.y"
            :y2="lineItem.y"
            stroke="rgb(var(--border-subtle))"
            stroke-width="1"
          />
          <text
            v-for="lineItem in grid"
            :key="`axis-${lineItem.ratio}`"
            :x="PAD.left - 8"
            :y="lineItem.y + 4"
            text-anchor="end"
            fill="rgb(var(--ink-muted))"
            font-size="10"
          >{{ compactMoney.format(lineItem.value) }}</text>

          <path v-if="areaPath" :d="areaPath" fill="rgb(var(--success))" fill-opacity="0.12" />

          <path
            :d="revenuePath"
            fill="none"
            stroke="rgb(var(--primary))"
            stroke-width="2.5"
            stroke-linecap="round"
            stroke-linejoin="round"
          />
          <path
            :d="costPath"
            fill="none"
            stroke="rgb(var(--accent))"
            stroke-width="2.5"
            stroke-linecap="round"
            stroke-linejoin="round"
          />

          <g v-for="point in revenuePoints" :key="`revenue-${point.label}`">
            <circle :cx="point.x" :cy="point.y" r="3.5" fill="rgb(var(--primary))">
              <title>{{ point.label }} · Facturación por km: {{ money(point.value) }}</title>
            </circle>
          </g>
          <g v-for="point in costPoints" :key="`cost-${point.label}`">
            <circle :cx="point.x" :cy="point.y" r="3.5" fill="rgb(var(--accent))">
              <title>{{ point.label }} · Costo por km: {{ money(point.value) }}</title>
            </circle>
          </g>

          <text
            v-for="(row, index) in data"
            v-show="index % xLabelStep === 0"
            :key="`month-${row.key}`"
            :x="x(index)"
            :y="HEIGHT - 12"
            text-anchor="middle"
            fill="rgb(var(--ink-muted))"
            font-size="10"
          >{{ row.label }}</text>
        </g>
      </svg>
    </div>
    <p v-else role="status" class="mt-4 rounded-lg bg-surface-subtle px-4 py-5 text-sm text-ink-muted">
      No hay meses con kilómetros y resultado para graficar.
    </p>

    <ul class="mt-4 flex flex-wrap gap-4 text-xs text-ink-muted">
      <li class="inline-flex items-center gap-2"><span class="h-0.5 w-3 bg-primary" aria-hidden="true"></span>Facturación por km</li>
      <li class="inline-flex items-center gap-2"><span class="h-0.5 w-3 bg-accent" aria-hidden="true"></span>Costo por km</li>
      <li class="inline-flex items-center gap-2"><span class="size-2.5 rounded-sm bg-success/15" aria-hidden="true"></span>Brecha = margen por km</li>
    </ul>
  </article>
</template>
