<script setup>
import { computed } from 'vue'
import { formatMoney, formatNumber } from '../../../ui/format.js'

/**
 * Puente entre el margen de viajes y el margen después de mantenimiento.
 *
 * El gráfico de viajes no debe mezclar mantenimiento: este bloque muestra la
 * resta real, el desglose preventivo/correctivo y los repuestos identificados.
 * Con filtro por cliente o chofer el mantenimiento no es atribuible y se
 * publica como dato informativo, sin restarlo del margen filtrado.
 */
const props = defineProps({
  margin: { type: [Number, String], default: null },
  maintenanceCost: { type: [Number, String], default: null },
  marginAfter: { type: [Number, String], default: null },
  detail: { type: Object, default: () => ({}) },
  blocked: { type: Boolean, default: false },
  includeParts: { type: Boolean, default: true },
})

const money = (value) => formatMoney(value, { empty: 'Sin datos' })
const number = (value) => formatNumber(value, 0)
const numeric = (value) => (value === null || value === undefined ? null : Number(value))

const marginValue = computed(() => numeric(props.margin))
const maintenanceValue = computed(() => numeric(props.maintenanceCost))
const afterValue = computed(() => numeric(props.marginAfter))
const hasMaintenance = computed(() => maintenanceValue.value !== null)
const canApply = computed(() => !props.blocked && marginValue.value !== null && hasMaintenance.value)

const maintenanceShare = computed(() => {
  if (!canApply.value || marginValue.value <= 0 || maintenanceValue.value <= 0) return 0
  return Math.min(100, (maintenanceValue.value / marginValue.value) * 100)
})
const afterShare = computed(() => Math.max(0, 100 - maintenanceShare.value))

const preventive = computed(() => numeric(props.detail?.preventive_cost))
const corrective = computed(() => numeric(props.detail?.corrective_cost))
const parts = computed(() => numeric(props.detail?.parts_identified) ?? 0)
const missingAmount = computed(() => Number(props.detail?.orders_without_amount ?? 0))
const missingConversion = computed(() => Number(props.detail?.orders_without_conversion ?? 0))
const isPartial = computed(() => Boolean(props.detail?.is_partial))

const afterLabel = computed(() => {
  if (props.blocked) return 'No atribuible'
  if (!hasMaintenance.value) return 'Sin datos'
  return money(afterValue.value)
})
const afterTone = computed(() => {
  if (props.blocked || !hasMaintenance.value || afterValue.value === null) return 'text-ink-muted'
  return afterValue.value < 0 ? 'text-danger-strong' : 'text-success-strong'
})
const maintenanceLabel = computed(() => {
  if (!hasMaintenance.value) return 'Sin monto valorizado'
  return props.includeParts ? 'Con repuestos' : 'Sin repuestos'
})
</script>

<template>
  <article class="rounded-xl border border-border bg-surface-raised p-5 shadow-card sm:p-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h3 class="text-base font-bold text-ink">Del margen de viajes al margen después de mantenimiento</h3>
        <p class="mt-1 max-w-2xl text-sm leading-6 text-ink-muted">
          El mantenimiento de las OT finalizadas del período se resta del margen de viajes. Los gráficos de viajes
          quedan separados para no mezclar el antes y el después.
        </p>
      </div>
      <span
        v-if="isPartial"
        class="rounded-full bg-warning-subtle px-2.5 py-1 text-xs font-semibold text-warning-strong"
      >Resultado parcial</span>
    </div>

    <div class="mt-5 grid gap-3 sm:grid-cols-3">
      <div class="rounded-lg bg-surface p-4">
        <p class="text-xs font-semibold text-ink-muted">Margen de viajes</p>
        <p class="mt-2 text-xl font-bold tabular-nums text-ink">{{ money(marginValue) }}</p>
        <p class="mt-1 text-xs text-ink-muted">Antes de mantenimiento</p>
      </div>
      <div class="rounded-lg bg-surface p-4">
        <p class="text-xs font-semibold text-ink-muted">Mantenimiento</p>
        <p class="mt-2 text-xl font-bold tabular-nums" :class="hasMaintenance ? 'text-warning-strong' : 'text-ink-muted'">
          {{ hasMaintenance ? money(maintenanceValue) : 'Sin monto valorizado' }}
        </p>
        <p class="mt-1 text-xs text-ink-muted">{{ maintenanceLabel }}</p>
      </div>
      <div class="rounded-lg bg-surface p-4">
        <p class="text-xs font-semibold text-ink-muted">Margen después de mantenimiento</p>
        <p class="mt-2 text-xl font-bold tabular-nums" :class="afterTone">{{ afterLabel }}</p>
        <p class="mt-1 text-xs text-ink-muted">
          {{ blocked ? 'Dato informativo; no se imputa al filtro' : 'Margen de viajes menos mantenimiento' }}
        </p>
      </div>
    </div>

    <div v-if="canApply && marginValue > 0" class="mt-5">
      <div class="flex h-4 overflow-hidden rounded-full bg-surface-muted" role="img" :aria-label="`Margen de viajes ${money(marginValue)}; mantenimiento ${money(maintenanceValue)}; margen después ${money(afterValue)}`">
        <span class="h-full bg-success-strong/70" :style="{ width: `${afterShare}%` }"></span>
        <span class="h-full bg-warning-strong/80" :style="{ width: `${maintenanceShare}%` }"></span>
      </div>
      <p class="mt-2 text-xs text-ink-muted">
        {{ money(maintenanceValue) }} de mantenimiento sobre {{ money(marginValue) }} de margen de viajes
        ({{ formatNumber(maintenanceShare, 1) }}%).
      </p>
    </div>

    <div v-if="blocked" class="mt-4 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-xs leading-5 text-warning-strong">
      Con filtro por cliente o chofer el mantenimiento es del camión, no del subconjunto de viajes. Se muestra como
      dato informativo y no se descuenta del margen filtrado.
    </div>

    <div v-else-if="!hasMaintenance" class="mt-4 rounded-lg bg-surface px-3 py-2 text-xs leading-5 text-ink-muted">
      No hay costo de mantenimiento valorizado para este período. El margen después queda sin datos; no se asume
      que el mantenimiento haya costado cero.
    </div>

    <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-2">
      <div class="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2">
        <dt class="text-ink-muted">Mantenimiento preventivo</dt>
        <dd class="font-semibold tabular-nums text-ink">{{ money(preventive) }}</dd>
      </div>
      <div class="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2">
        <dt class="text-ink-muted">Mantenimiento correctivo</dt>
        <dd class="font-semibold tabular-nums text-ink">{{ money(corrective) }}</dd>
      </div>
      <div class="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2">
        <dt class="text-ink-muted">Repuestos identificados</dt>
        <dd class="font-semibold tabular-nums text-ink">{{ parts > 0 ? money(parts) : 'Sin desglose' }}</dd>
      </div>
      <div class="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2">
        <dt class="text-ink-muted">OT sin monto / sin conversión</dt>
        <dd class="font-semibold tabular-nums text-ink">
          {{ missingAmount > 0 ? `${number(missingAmount)} sin monto` : '0 sin monto' }}
          <span v-if="missingConversion > 0" class="block text-xs font-normal text-warning-strong">
            {{ number(missingConversion) }} sin conversión a ARS
          </span>
        </dd>
      </div>
    </dl>
  </article>
</template>
