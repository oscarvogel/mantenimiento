<script setup>
import { computed } from 'vue'
import { formatMoney, formatNumber } from '../../../ui/format.js'

/**
 * De la facturación al margen: qué parte de lo facturado se va en cada costo y
 * qué queda. Si el costo supera la facturación, la barra se escala al costo y
 * marca dónde queda cubierta la facturación: la diferencia es pérdida.
 */
const props = defineProps({
  revenue: { type: [Number, String], default: null },
  fuel: { type: [Number, String], default: null },
  expenses: { type: [Number, String], default: null },
  commission: { type: [Number, String], default: null },
  otherEarnings: { type: [Number, String], default: null },
  margin: { type: [Number, String], default: null },
})

const money = (value) => formatMoney(value, { empty: 'Sin datos' })
const percent = (value) => `${formatNumber(value, 1)}%`
const numeric = (value) => (value === null || value === undefined ? null : Number(value))

const values = computed(() => ({
  revenue: numeric(props.revenue),
  fuel: numeric(props.fuel),
  expenses: numeric(props.expenses),
  commission: numeric(props.commission),
  other: numeric(props.otherEarnings),
  margin: numeric(props.margin),
}))
const categories = computed(() => [
  { key: 'fuel', label: 'Combustible', value: values.value.fuel ?? 0, color: 'rgb(var(--primary))' },
  { key: 'expenses', label: 'Gastos', value: values.value.expenses ?? 0, color: 'rgb(var(--accent))' },
  { key: 'commission', label: 'Comisión del chofer', value: values.value.commission ?? 0, color: 'rgb(var(--brand-400))' },
  { key: 'other', label: 'Otros haberes', value: values.value.other ?? 0, color: 'rgb(var(--ink-subtle))' },
])
const totalCost = computed(() => categories.value.reduce((sum, category) => sum + category.value, 0))
const hasData = computed(() => values.value.revenue !== null
  && values.value.revenue > 0
  && values.value.margin !== null
  && totalCost.value > 0)
const negative = computed(() => hasData.value && values.value.margin < 0)

const segments = computed(() => {
  if (!hasData.value) return []
  const denominator = negative.value ? totalCost.value : values.value.revenue
  const costSegments = categories.value
    .filter((category) => category.value > 0)
    .map((category) => ({
      ...category,
      share: (category.value / denominator) * 100,
      amount: category.value,
    }))
  if (negative.value) {
    return costSegments
  }

  return [
    ...costSegments,
    {
      key: 'margin',
      label: 'Margen',
      value: values.value.margin,
      color: 'rgb(var(--success))',
      share: (values.value.margin / denominator) * 100,
      amount: values.value.margin,
    },
  ]
})
const marginPct = computed(() => (values.value.revenue > 0 ? (values.value.margin / values.value.revenue) * 100 : null))
const revenueCoverage = computed(() => (negative.value ? (values.value.revenue / totalCost.value) * 100 : 100))
const loss = computed(() => (negative.value ? Math.abs(values.value.margin) : 0))
const lossShare = computed(() => (negative.value ? 100 - revenueCoverage.value : 0))
const ariaLabel = computed(() => {
  if (!hasData.value) return 'Sin datos para componer la facturación'
  const detalle = segments.value.map((segment) => `${segment.label} ${money(segment.amount)}`).join(', ')
  return negative.value
    ? `La facturación cubre ${percent(revenueCoverage.value)} del costo. Pérdida ${money(loss.value)}. ${detalle}`
    : `Facturación ${money(values.value.revenue)}: ${detalle}. Margen ${percent(marginPct.value)}.`
})
</script>

<template>
  <article class="rounded-xl border border-border bg-surface-raised p-5 shadow-card sm:p-6">
    <h3 class="text-base font-bold text-ink">De la facturación al margen de viajes</h3>
    <p class="mt-1 text-sm leading-6 text-ink-muted">
      Cuánto de lo facturado se va en cada costo operativo del viaje y cuánto queda como margen antes del mantenimiento.
      <template v-if="negative">Si el costo supera la facturación, la barra se escala al costo y la pérdida queda marcada.</template>
    </p>

    <template v-if="hasData">
      <div class="relative mt-5 h-8 overflow-hidden rounded-lg bg-surface-muted" role="img" :aria-label="ariaLabel">
        <div class="flex h-full">
          <div
            v-for="segment in segments"
            :key="segment.key"
            class="h-full"
            :style="{ width: `${segment.share}%`, backgroundColor: segment.color }"
            :title="`${segment.label}: ${money(segment.amount)} (${percent(segment.share)})`"
          ></div>
        </div>
        <template v-if="negative">
          <div
            class="absolute inset-y-0 right-0"
            :style="{ width: `${lossShare}%`, backgroundColor: 'rgb(var(--danger) / 0.35)' }"
            :title="`Pérdida: ${money(loss)}`"
          ></div>
          <span class="absolute inset-y-0 w-0.5 bg-ink" :style="{ left: `${revenueCoverage}%` }" aria-hidden="true"></span>
        </template>
      </div>

      <p v-if="negative" class="mt-2 rounded-lg bg-danger-subtle px-3 py-2 text-xs font-semibold text-danger-strong">
        La facturación cubre {{ percent(revenueCoverage) }} del costo. Pérdida: {{ money(loss) }}.
      </p>

      <ul class="mt-4 grid gap-2 text-sm">
        <li v-for="segment in segments" :key="segment.key" class="flex items-center justify-between gap-3">
          <span class="inline-flex min-w-0 items-center gap-2 text-ink-muted">
            <span class="size-2.5 shrink-0 rounded-sm" :style="{ backgroundColor: segment.color }" aria-hidden="true"></span>
            <span class="truncate">{{ segment.label }}</span>
          </span>
          <span class="shrink-0 text-right">
            <span class="font-semibold tabular-nums text-ink">{{ money(segment.amount) }}</span>
            <span class="block text-xs tabular-nums text-ink-muted">{{ percent(segment.share) }} {{ negative ? 'del costo' : 'de la facturación' }}</span>
          </span>
        </li>
        <li v-if="negative" class="flex items-center justify-between gap-3 border-t border-border-subtle pt-2">
          <span class="inline-flex items-center gap-2 font-semibold text-danger-strong">
            <span class="size-2.5 rounded-sm bg-danger" aria-hidden="true"></span>Pérdida
          </span>
          <span class="text-right">
            <span class="font-bold tabular-nums text-danger-strong">{{ money(loss) }}</span>
            <span class="block text-xs tabular-nums text-ink-muted">{{ percent(lossShare) }} del costo</span>
          </span>
        </li>
      </ul>
    </template>
    <p v-else role="status" class="mt-4 rounded-lg bg-surface-subtle px-4 py-5 text-sm text-ink-muted">
      No hay facturación y costos suficientes para componer el margen.
    </p>
  </article>
</template>
