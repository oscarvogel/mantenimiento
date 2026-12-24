<script setup>
/**
 * Cuenta corriente de choferes, etapa 1 (solo consulta).
 *
 * Muestra cuánto se le debe a cada chofer o cuánto debe él, con los datos de
 * los viajes y pagos existentes. No modifica nada: no carga adelantos, no paga
 * liquidaciones ni cambia viajes.
 */
import { computed } from 'vue'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import EmptyState from './components/EmptyState.vue'
import { fieldClass, formatMoney, secondaryButton } from './helpers.js'

const props = defineProps({ data: { type: Object, required: true } })

const links = computed(() => props.data.links ?? {})
const rows = computed(() => props.data.rows ?? [])
const totals = computed(() => props.data.totals ?? {})
const pagination = computed(() => props.data.pagination ?? {})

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
const countLabel = (count, singular, plural) => `${Number(count ?? 0)} ${Number(count ?? 0) === 1 ? singular : plural}`
const lastPaymentText = (row) => {
  if (!row.last_payment_at) return 'Sin pagos'
  const amount = row.last_payment_ars === null || row.last_payment_ars === undefined ? '' : ` · ${formatMoney(Math.abs(Number(row.last_payment_ars)))}`

  return `${fmtDate(row.last_payment_at)}${amount}`
}

const listUrl = (changes) => {
  const query = new URLSearchParams(window.location.search)
  for (const [key, value] of Object.entries(changes)) {
    if (value === null) query.delete(key)
    else query.set(key, String(value))
  }
  const suffix = query.toString()

  return `${links.value.accounts ?? '/viajes/cuentas-choferes'}${suffix ? `?${suffix}` : ''}`
}
const pageUrl = (page) => listUrl({ pagina: page <= 1 ? null : page })
const pageNumbers = computed(() => {
  const pages = Number(pagination.value.pages ?? 1)
  const current = Number(pagination.value.page ?? 1)
  const from = Math.max(1, current - 2)
  const to = Math.min(pages, from + 4)
  const numbers = []
  for (let page = from; page <= to; page += 1) numbers.push(page)

  return numbers
})
</script>

<template>
  <div class="min-w-0">
    <PageHeading
      eyebrow="Viajes · Cuentas de choferes"
      title="Cuentas de choferes"
      description="Cuánto se le debe a cada chofer o cuánto debe él, con los viajes y pagos que ya están cargados. Es una vista de solo consulta: no paga liquidaciones ni modifica viajes."
      :back="{ href: links.tripsBase ?? '/viajes/operativos', label: 'Ir a viajes operativos' }"
    />

    <p v-if="data.limited_to_branches" class="mb-4 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-medium text-warning-strong" data-testid="driver-accounts-scope">
      Solo incluye los viajes de tus sucursales.
    </p>

    <section aria-label="Totales" class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2">
      <article class="min-w-0 rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Total que debemos a los choferes</p>
        <p class="mt-2 break-words text-xl font-bold text-danger-strong" data-testid="driver-accounts-we-owe">{{ formatMoney(totals.we_owe_ars ?? 0) }}</p>
        <p class="text-xs text-ink-muted">Suma de los saldos positivos filtrados</p>
      </article>
      <article class="min-w-0 rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Total que nos deben los choferes</p>
        <p class="mt-2 break-words text-xl font-bold text-success-strong" data-testid="driver-accounts-they-owe">{{ formatMoney(totals.they_owe_ars ?? 0) }}</p>
        <p class="text-xs text-ink-muted">Suma de los saldos negativos filtrados, en positivo</p>
      </article>
    </section>

    <form method="get" :action="links.accounts ?? '/viajes/cuentas-choferes'" class="mb-4 flex flex-wrap items-end gap-2">
      <label class="block min-w-0 flex-1 sm:flex-none">
        <span class="mb-1 block text-xs font-semibold text-ink-muted">Buscar chofer</span>
        <input type="search" name="q" :value="data.search ?? ''" placeholder="Nombre o apellido" :class="[fieldClass, 'w-full max-w-xs']" data-testid="driver-accounts-search" />
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-semibold text-ink-muted">Saldo</span>
        <select name="saldo" :class="fieldClass" data-testid="driver-accounts-balance-filter">
          <option value="todos" :selected="(data.balance ?? 'todos') === 'todos'">Todos</option>
          <option value="le_debemos" :selected="data.balance === 'le_debemos'">Le debemos</option>
          <option value="nos_debe" :selected="data.balance === 'nos_debe'">Nos debe</option>
          <option value="al_dia" :selected="data.balance === 'al_dia'">Al día</option>
        </select>
      </label>
      <button type="submit" :class="secondaryButton">Filtrar</button>
    </form>

    <PanelCard title="Choferes con cuenta" :count="pagination.total ?? rows.length" flush>
      <EmptyState
        v-if="rows.length === 0"
        title="No hay choferes para mostrar"
        description="No encontramos choferes con viajes o pagos para estos filtros. Probá con otro nombre o cambiá el filtro de saldo."
        data-testid="driver-accounts-empty"
      />
      <ul v-else class="divide-y divide-border-subtle sm:hidden" data-testid="driver-accounts-cards">
        <li v-for="row in rows" :key="row.id" class="min-w-0 space-y-1 px-4 py-3 text-sm">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <a :href="`${links.accounts ?? '/viajes/cuentas-choferes'}/${row.id}`" class="break-words font-semibold text-primary hover:underline">{{ row.nombre_completo }}</a>
              <span v-if="row.dado_de_baja" class="ml-2 rounded-full bg-surface-muted px-2 py-0.5 text-xs font-semibold text-ink-muted">Dado de baja</span>
              <p class="text-xs text-ink-muted">{{ countLabel(row.pending_payments_count, 'pendiente de pago', 'pendientes de pago') }} · {{ countLabel(row.open_trips_count, 'abierto', 'abiertos') }} · {{ countLabel(row.unsettled_count, 'sin liquidar', 'sin liquidar') }}</p>
              <p class="text-xs text-ink-muted">Último pago: {{ lastPaymentText(row) }}</p>
            </div>
            <p class="shrink-0 text-right text-xs font-semibold" :class="balanceClass(row.saldo_ars)">{{ balancePhrase(row.saldo_ars) }}</p>
          </div>
          <a :href="`${links.accounts ?? '/viajes/cuentas-choferes'}/${row.id}`" :class="`${secondaryButton} mt-2 w-full`">Ver cuenta</a>
        </li>
      </ul>
      <div v-if="rows.length > 0" class="hidden overflow-x-auto sm:block">
        <table class="ui-table w-full min-w-[52rem] text-left text-sm" data-testid="driver-accounts-table">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">Chofer</th>
              <th class="px-3 py-2">Saldo</th>
              <th class="px-3 py-2">Pendientes</th>
              <th class="px-3 py-2">Abiertos</th>
              <th class="px-3 py-2">Sin liquidar</th>
              <th class="px-3 py-2">Último pago</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in rows" :key="row.id">
              <td class="px-3 py-2">
                <a :href="`${links.accounts ?? '/viajes/cuentas-choferes'}/${row.id}`" class="font-semibold text-primary hover:underline">{{ row.nombre_completo }}</a>
                <span v-if="row.dado_de_baja" class="ml-2 rounded-full bg-surface-muted px-2 py-0.5 text-xs font-semibold text-ink-muted">Dado de baja</span>
                <span v-if="row.documento" class="block text-xs text-ink-muted">{{ row.documento }}</span>
              </td>
              <td class="whitespace-nowrap px-3 py-2 font-semibold" :class="balanceClass(row.saldo_ars)" data-testid="driver-row-balance">{{ balancePhrase(row.saldo_ars) }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ countLabel(row.pending_payments_count, 'viaje', 'viajes') }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ countLabel(row.open_trips_count, 'viaje', 'viajes') }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ countLabel(row.unsettled_count, 'viaje', 'viajes') }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ lastPaymentText(row) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <nav v-if="rows.length > 0 && Number(pagination.pages ?? 1) > 1" aria-label="Paginación" class="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle px-4 py-3 text-sm" data-testid="driver-accounts-pagination">
        <p class="text-xs text-ink-muted">Mostrando {{ pagination.from }}–{{ pagination.to }} de {{ pagination.total }}</p>
        <div class="flex flex-wrap items-center gap-2">
          <a v-if="Number(pagination.page ?? 1) > 1" :href="pageUrl(Number(pagination.page) - 1)" class="font-semibold text-primary hover:underline">Anterior</a>
          <a v-for="number in pageNumbers" :key="number" :href="pageUrl(number)" class="px-2 py-1 font-semibold" :class="number === Number(pagination.page) ? 'rounded bg-primary text-primary-foreground' : 'text-primary hover:underline'">{{ number }}</a>
          <a v-if="Number(pagination.page ?? 1) < Number(pagination.pages ?? 1)" :href="pageUrl(Number(pagination.page) + 1)" class="font-semibold text-primary hover:underline">Siguiente</a>
        </div>
      </nav>
    </PanelCard>
  </div>
</template>
