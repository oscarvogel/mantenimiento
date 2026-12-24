<script setup>
/**
 * Detalle de la cuenta corriente de un chofer (etapa 1, solo consulta).
 *
 * El saldo actual no depende del filtro de fechas. Los viajes abiertos y los
 * viajes sin liquidar se muestran aparte porque no están incluidos en el saldo.
 */
import { computed } from 'vue'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import EmptyState from './components/EmptyState.vue'
import { fieldClass, formatMoney, secondaryButton } from './helpers.js'

const props = defineProps({ data: { type: Object, required: true } })

const links = computed(() => props.data.links ?? {})
const driver = computed(() => props.data.driver ?? {})
const movements = computed(() => props.data.movements ?? [])
const pendingPayments = computed(() => props.data.pending_payments ?? [])
const openTrips = computed(() => props.data.open_trips ?? [])
const unsettledTrips = computed(() => props.data.unsettled_trips ?? [])
const filters = computed(() => props.data.filters ?? {})

const balanceNumber = (value) => Number(value ?? 0)
const balanceKind = (value) => (balanceNumber(value) > 0.005 ? 'we' : (balanceNumber(value) < -0.005 ? 'they' : 'zero'))
const balancePhrase = (value) => {
  const kind = balanceKind(value)
  if (kind === 'we') return `Le debemos ${formatMoney(Math.abs(balanceNumber(value)))}`
  if (kind === 'they') return `Nos debe ${formatMoney(Math.abs(balanceNumber(value)))}`

  return 'Al día'
}
const balanceClass = (value) => ({ we: 'text-danger-strong', they: 'text-success-strong', zero: 'text-ink-muted' }[balanceKind(value)])

const fmtDate = (value) => {
  const raw = String(value ?? '').slice(0, 10)
  if (!raw) return '—'
  const [year, month, day] = raw.split('-')

  return `${day}/${month}/${year}`
}
const tripStatusLabel = (status) => ({ PLANIFICADO: 'Planificado', EN_CURSO: 'En curso', FINALIZADO: 'Finalizado', CANCELADO: 'Cancelado' }[status] ?? status)
const movementDetail = (row) => {
  const parts = []
  if (row.medio_pago) parts.push(String(row.medio_pago))
  if (row.comprobante) parts.push(`Comprobante ${row.comprobante}`)

  return parts.join(' · ')
}
const accountUrl = computed(() => `${links.value.accounts ?? '/viajes/cuentas-choferes'}/${driver.value.id ?? ''}`)
const periodLabel = computed(() => {
  if (!filters.value.from && !filters.value.to) return ''
  const from = filters.value.from ? fmtDate(filters.value.from) : 'el inicio'
  const to = filters.value.to ? fmtDate(filters.value.to) : 'hoy'

  return `Del ${from} al ${to}`
})
</script>

<template>
  <div class="min-w-0">
    <PageHeading
      eyebrow="Viajes · Cuentas de choferes"
      :title="driver.nombre_completo ?? 'Chofer'"
      :description="driver.documento || driver.legajo ? `Documento ${driver.documento ?? '—'} · Legajo ${driver.legajo ?? '—'} · Cuenta de solo consulta` : 'Cuenta corriente de solo consulta: no modifica viajes ni pagos.'"
      :back="{ href: links.accounts ?? '/viajes/cuentas-choferes', label: 'Volver a cuentas de choferes' }"
    >
      <template #meta>
        <span v-if="driver.dado_de_baja" class="rounded-full bg-surface-muted px-2.5 py-1 text-xs font-semibold text-ink-muted">Dado de baja</span>
      </template>
    </PageHeading>

    <p v-if="data.limited_to_branches" class="mb-4 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-medium text-warning-strong" data-testid="driver-account-scope">
      Solo incluye los viajes de tus sucursales.
    </p>

    <section aria-label="Saldo actual" class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
      <article class="min-w-0 rounded-card bg-surface-raised p-4 shadow-card sm:col-span-1">
        <p class="text-xs font-semibold text-ink-muted">Saldo actual</p>
        <p class="mt-2 break-words text-lg font-bold" :class="balanceClass(data.current_balance_ars)" data-testid="account-current-balance">{{ balancePhrase(data.current_balance_ars) }}</p>
        <p class="mt-1 text-xs text-ink-muted">Positivo: le debemos al chofer. Negativo: nos debe él.</p>
      </article>
      <article class="min-w-0 rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Saldo anterior</p>
        <p class="mt-2 break-words text-lg font-bold" :class="balanceClass(data.previous_balance_ars)" data-testid="account-previous-balance">{{ balancePhrase(data.previous_balance_ars) }}</p>
        <p class="text-xs text-ink-muted">{{ filters.from ? `Antes del ${fmtDate(filters.from)}` : 'Sin filtro desde' }}</p>
      </article>
      <article class="min-w-0 rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Saldo final del período</p>
        <p class="mt-2 break-words text-lg font-bold" :class="balanceClass(data.final_balance_ars)" data-testid="account-final-balance">{{ balancePhrase(data.final_balance_ars) }}</p>
        <p class="text-xs text-ink-muted">{{ periodLabel || 'Sin filtro de fechas: coincide con el saldo actual' }}</p>
      </article>
    </section>

    <form method="get" :action="accountUrl" class="mb-4 flex flex-wrap items-end gap-2" data-testid="account-date-filter">
      <label class="block">
        <span class="mb-1 block text-xs font-semibold text-ink-muted">Desde</span>
        <input type="date" name="desde" :value="filters.from ?? ''" :class="fieldClass" />
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-semibold text-ink-muted">Hasta</span>
        <input type="date" name="hasta" :value="filters.to ?? ''" :class="fieldClass" />
      </label>
      <button type="submit" :class="secondaryButton">Filtrar movimientos</button>
      <a v-if="filters.from || filters.to" :href="accountUrl" :class="secondaryButton">Limpiar</a>
    </form>

    <PanelCard title="Pendientes de pago" :count="pendingPayments.length" flush class="mb-5" data-testid="account-pending-panel">
      <EmptyState
        v-if="pendingPayments.length === 0"
        title="No hay liquidaciones pendientes de pago"
        description="Los viajes finalizados ya pagados, o los que todavía no tienen una liquidación calculable, no aparecen acá."
      />
      <ul v-else class="divide-y divide-border-subtle">
        <li v-for="payment in pendingPayments" :key="payment.viaje_id" class="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm">
          <div class="min-w-0">
            <p class="font-semibold text-ink">Viaje #{{ payment.viaje_numero }}</p>
            <p class="text-xs text-ink-muted">{{ fmtDate(payment.fecha) }} · {{ tripStatusLabel(payment.estado) }}</p>
            <div class="mt-1 flex flex-wrap gap-3">
              <a v-if="payment.settlement_url" :href="payment.settlement_url" class="text-xs font-semibold text-primary hover:underline" data-testid="pending-settlement-link">Ver liquidación</a>
              <a v-if="payment.trip_url" :href="payment.trip_url" class="text-xs font-semibold text-primary hover:underline">Ver viaje</a>
            </div>
          </div>
          <p class="shrink-0 text-right font-semibold" :class="balanceClass(payment.total_ars)">{{ balancePhrase(payment.total_ars) }}</p>
        </li>
      </ul>
    </PanelCard>

    <PanelCard title="Movimientos" :count="movements.length" flush class="mb-5">
      <p v-if="movements.length === 0" class="p-5 text-sm text-ink-muted" data-testid="account-movements-empty">No hay movimientos para este período. El saldo actual sigue siendo el de arriba.</p>
      <ul v-else class="divide-y divide-border-subtle sm:hidden" data-testid="account-movements-cards">
        <li v-for="row in movements" :key="`${row.viaje_id}-${row.numero_renglon}`" class="min-w-0 space-y-1 px-4 py-3 text-sm">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="break-words font-semibold text-ink">{{ row.concepto }}</p>
              <p class="text-xs text-ink-muted">{{ fmtDate(row.fecha) }} · Viaje #{{ row.viaje_numero }}</p>
              <p v-if="movementDetail(row)" class="text-xs text-ink-muted">{{ movementDetail(row) }}</p>
            </div>
            <div class="shrink-0 text-right">
              <p class="font-semibold text-ink">{{ row.direccion === 'A_FAVOR' ? 'A favor' : 'En contra' }} {{ formatMoney(Math.abs(Number(row.importe_ars ?? 0))) }}</p>
              <p class="text-xs" :class="balanceClass(row.saldo_ars)">Saldo: {{ balancePhrase(row.saldo_ars) }}</p>
            </div>
          </div>
          <div class="flex flex-wrap gap-3">
            <a v-if="row.trip_url" :href="row.trip_url" class="text-xs font-semibold text-primary hover:underline">Ver viaje</a>
            <a v-if="row.settlement_url" :href="row.settlement_url" class="text-xs font-semibold text-primary hover:underline">Ver liquidación</a>
          </div>
        </li>
      </ul>
      <div v-if="movements.length > 0" class="hidden overflow-x-auto sm:block">
        <table class="ui-table w-full min-w-[56rem] text-left text-sm" data-testid="account-movements-table">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">Fecha</th>
              <th class="px-3 py-2">Viaje</th>
              <th class="px-3 py-2">Concepto</th>
              <th class="px-3 py-2 text-right">Importe</th>
              <th class="px-3 py-2 text-right">Saldo</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in movements" :key="`${row.viaje_id}-${row.numero_renglon}`">
              <td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDate(row.fecha) }}</td>
              <td class="px-3 py-2">
                <span class="font-semibold text-ink">#{{ row.viaje_numero }}</span>
                <a v-if="row.trip_url" :href="row.trip_url" class="text-xs font-semibold text-primary hover:underline">Ver viaje</a>
                <a v-if="row.settlement_url" :href="row.settlement_url" class="ml-2 text-xs font-semibold text-primary hover:underline">Ver liquidación</a>
              </td>
              <td class="px-3 py-2">
                <span class="font-semibold text-ink">{{ row.concepto }}</span>
                <span v-if="movementDetail(row)" class="block text-xs text-ink-muted">{{ movementDetail(row) }}</span>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right text-ink">
                {{ row.direccion === 'A_FAVOR' ? 'A favor' : 'En contra' }} {{ formatMoney(Math.abs(Number(row.importe_ars ?? 0))) }}
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-semibold" :class="balanceClass(row.saldo_ars)">{{ balancePhrase(row.saldo_ars) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelCard>

    <PanelCard title="Viajes abiertos" :count="openTrips.length" flush class="mb-5" data-testid="account-open-trips">
      <p class="border-b border-border-subtle px-4 py-3 text-sm text-ink-muted">No están en el saldo: los viajes planificados o en curso todavía no se liquidan. Se muestra lo entregado, devuelto y gastado hasta ahora.</p>
      <p v-if="openTrips.length === 0" class="p-5 text-sm text-ink-muted">No hay viajes abiertos.</p>
      <ul v-else class="divide-y divide-border-subtle">
        <li v-for="trip in openTrips" :key="trip.viaje_id" class="min-w-0 space-y-1 px-4 py-3 text-sm">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <p class="font-semibold text-ink">Viaje #{{ trip.viaje_numero }}</p>
              <p class="text-xs text-ink-muted">{{ fmtDate(trip.fecha) }} · {{ tripStatusLabel(trip.estado) }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
              <a v-if="trip.trip_url" :href="trip.trip_url" class="text-xs font-semibold text-primary hover:underline">Ver viaje</a>
              <a v-if="trip.settlement_url" :href="trip.settlement_url" class="text-xs font-semibold text-primary hover:underline">Ver liquidación</a>
            </div>
          </div>
          <p class="text-xs text-ink-muted">Entregado {{ formatMoney(trip.entregado_ars) }} · Devuelto {{ formatMoney(trip.devuelto_ars) }} · Gastado {{ formatMoney(trip.gastado_ars) }}</p>
        </li>
      </ul>
    </PanelCard>

    <PanelCard title="Sin liquidar" :count="unsettledTrips.length" flush data-testid="account-unsettled-trips">
      <p class="border-b border-border-subtle px-4 py-3 text-sm text-ink-muted">No están en el saldo: falta completar la liquidación del viaje o resolver dinero pendiente.</p>
      <p v-if="unsettledTrips.length === 0" class="p-5 text-sm text-ink-muted">No hay viajes sin liquidar.</p>
      <ul v-else class="divide-y divide-border-subtle">
        <li v-for="trip in unsettledTrips" :key="trip.viaje_id" class="min-w-0 space-y-1 px-4 py-3 text-sm">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <p class="font-semibold text-ink">Viaje #{{ trip.viaje_numero }}</p>
              <p class="text-xs text-ink-muted">{{ fmtDate(trip.fecha) }} · {{ tripStatusLabel(trip.estado) }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
              <a v-if="trip.trip_url" :href="trip.trip_url" class="text-xs font-semibold text-primary hover:underline">Ver viaje</a>
              <a v-if="trip.settlement_url" :href="trip.settlement_url" class="text-xs font-semibold text-primary hover:underline">Ver liquidación</a>
            </div>
          </div>
          <p class="text-sm font-medium text-warning-strong" data-testid="unsettled-reason">{{ trip.motivo }}</p>
        </li>
      </ul>
    </PanelCard>
  </div>
</template>
