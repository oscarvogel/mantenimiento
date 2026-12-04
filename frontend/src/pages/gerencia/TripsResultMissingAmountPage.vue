<script setup>
import { computed } from 'vue'
import { ArrowLeftIcon, ExclamationTriangleIcon, HomeIcon } from '@heroicons/vue/24/outline'
import * as format from '../../ui/format.js'
import { secondaryButton } from '../../ui/buttons.js'

const props = defineProps({ data: { type: Object, required: true } })

const filters = computed(() => props.data.filters ?? {})
const counts = computed(() => props.data.counts ?? { missing_amount: 0, missing_conversion: 0, missing_parts: 0 })
const items = computed(() => props.data.items ?? [])
const notes = computed(() => props.data.notes ?? {})
const links = computed(() => props.data.links ?? { index: '/gerencial/viajes', portal: '/inicio' })
const canOpenOrders = computed(() => Boolean(props.data.can?.openOrders))

const money = (value) => format.formatMoney(value, { empty: 'Sin monto' })
const number = (value) => format.formatNumber(value, 0)
const date = (value) => format.formatDate(value)

const periodLabel = computed(() => `${date(filters.value.from)} al ${date(filters.value.to)}`)
const title = computed(() => {
  if (filters.value.reason === 'sin_conversion') return 'OT sin conversión histórica a ARS'
  if (filters.value.reason === 'sin_desglose') return 'OT sin desglose de repuestos'
  return 'OT sin monto / revisar'
})
const reasonTone = {
  sin_monto: 'bg-warning-subtle text-warning-strong',
  sin_conversion: 'bg-warning-subtle text-warning-strong',
  sin_desglose: 'bg-surface-muted text-ink-muted',
}
</script>

<template>
  <div>
    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <p class="flex items-center gap-2 text-sm font-semibold text-primary">
          <ExclamationTriangleIcon class="size-5" aria-hidden="true" />Gerencial · Viajes
        </p>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-ink sm:text-3xl">{{ title }}</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-ink-muted">
          Órdenes finalizadas en {{ periodLabel }} que explican por qué el margen después de mantenimiento es parcial.
          No se completa ningún importe faltante con cero.
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <a :href="links.index" :class="secondaryButton"><ArrowLeftIcon class="size-5" aria-hidden="true" />Volver al resultado</a>
        <a :href="links.portal" :class="secondaryButton"><HomeIcon class="size-5" aria-hidden="true" />Inicio</a>
      </div>
    </header>

    <section aria-label="Contadores" class="mt-6 grid gap-3 sm:grid-cols-3">
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Sin monto / revisar</p>
        <p class="mt-2 text-2xl font-bold tabular-nums text-warning-strong">{{ number(counts.missing_amount) }}</p>
        <p class="mt-1 text-xs leading-5 text-ink-muted">Ceros que pueden ser un monto omitido.</p>
      </article>
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Sin conversión a ARS</p>
        <p class="mt-2 text-2xl font-bold tabular-nums text-warning-strong">{{ number(counts.missing_conversion) }}</p>
        <p class="mt-1 text-xs leading-5 text-ink-muted">Moneda original sin importe histórico congelado.</p>
      </article>
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Sin desglose de repuestos</p>
        <p class="mt-2 text-2xl font-bold tabular-nums text-ink">{{ number(counts.missing_parts) }}</p>
        <p class="mt-1 text-xs leading-5 text-ink-muted">Solo afecta al resultado con repuestos excluidos.</p>
      </article>
    </section>

    <section class="mt-5 rounded-xl border border-warning/30 bg-warning-subtle p-4 sm:p-5" aria-labelledby="missing-notes">
      <h2 id="missing-notes" class="text-sm font-bold text-warning-strong">Cómo leer estos datos</h2>
      <ul class="mt-2 space-y-2 text-sm leading-6 text-ink">
        <li>{{ notes.zero }}</li>
        <li>{{ notes.currency }}</li>
        <li v-if="filters.includeParts === false">{{ notes.parts }}</li>
        <li v-if="!canOpenOrders" class="font-semibold text-warning-strong">
          Tu usuario puede ver el resultado, pero no abrir el detalle de las OT. Pedí el permiso «Ver órdenes de trabajo».
        </li>
      </ul>
    </section>

    <section v-if="items.length" class="mt-6 overflow-hidden rounded-card bg-surface-raised shadow-card" aria-labelledby="missing-list">
      <div class="border-b border-border px-5 py-4 sm:px-6">
        <h2 id="missing-list" class="text-lg font-bold text-ink">Órdenes observadas</h2>
        <p class="mt-1 text-xs text-ink-muted">{{ number(items.length) }} OT en el listado</p>
      </div>
      <div class="overflow-x-auto">
        <table class="ui-table w-full min-w-[58rem] text-left text-sm">
          <thead class="bg-surface-muted text-xs font-semibold uppercase tracking-wide text-ink-muted">
            <tr>
              <th class="px-3 py-3">OT</th>
              <th class="px-3 py-3">Camión</th>
              <th class="px-3 py-3">Finalización</th>
              <th class="px-3 py-3">Tipo</th>
              <th class="px-3 py-3">Motivo</th>
              <th class="px-3 py-3 text-right">Importe disponible</th>
              <th class="px-3 py-3 text-right">Acción</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="item in items" :key="item.id" class="hover:bg-surface-subtle">
              <td class="whitespace-nowrap px-3 py-3 font-semibold text-ink">#{{ item.number }}</td>
              <td class="px-3 py-3 text-ink-muted">{{ item.equipment }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-ink-muted">{{ date(item.finished_at) }}</td>
              <td class="px-3 py-3 text-ink-muted">{{ item.origin_label }}</td>
              <td class="px-3 py-3">
                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="reasonTone[item.reason] ?? 'bg-surface-muted text-ink-muted'">{{ item.reason_label }}</span>
                <span v-if="item.currency && item.currency !== 'ARS'" class="mt-1 block text-xs text-ink-muted">
                  Original: {{ item.currency }} {{ format.formatNumber(item.original_amount, 2) }}
                </span>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink">
                {{ item.amount_ars === null ? 'Sin monto' : money(item.amount_ars) }}
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right">
                <a v-if="item.url" :href="item.url" class="font-semibold text-primary hover:text-primary-hover">Abrir OT</a>
                <span v-else class="text-xs text-ink-muted">Sin permiso</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-else class="mt-6 rounded-card bg-surface-raised p-8 text-center shadow-card">
      <p class="text-lg font-bold text-ink">No hay OT con esa observación en el período</p>
      <p class="mx-auto mt-1 max-w-2xl text-sm text-ink-muted">Período consultado: {{ periodLabel }}</p>
      <div class="mt-4 flex justify-center">
        <a :href="links.index" :class="secondaryButton">Volver al resultado</a>
      </div>
    </section>
  </div>
</template>
