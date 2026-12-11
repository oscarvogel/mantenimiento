<script setup>
/**
 * Facturación → Comprobantes: listado con filtros por cliente/número, tipo,
 * estado y período. La empresa está siempre acotada en el servidor; acá solo
 * se muestra lo que el read model devolvió.
 */
import { computed } from 'vue'
import PageHeading from '../operations/components/PageHeading.vue'
import PanelCard from '../operations/components/PanelCard.vue'
import PaginationBar from '../operations/components/PaginationBar.vue'
import StatusBadge from '../operations/components/StatusBadge.vue'
import { fieldClass, formatMoney, primaryButton, secondaryButton } from '../operations/helpers.js'

const props = defineProps({ data: { type: Object, required: true } })

const links = computed(() => props.data.links ?? {})
const rows = computed(() => props.data.rows ?? [])
const pagination = computed(() => props.data.pagination ?? {})
const filters = computed(() => props.data.filters ?? {})
const types = computed(() => props.data.types ?? [])
const statuses = computed(() => props.data.statuses ?? [])
const canEmit = computed(() => Boolean(props.data.canEmit))
const hasFilters = computed(() => ['q', 'tipo', 'estado', 'desde', 'hasta']
  .some((key) => filters.value[key] !== null && filters.value[key] !== undefined && filters.value[key] !== ''))

const currencyLabel = (currency) => ({ PES: 'ARS', DOL: 'USD', EUR: 'EUR' }[currency] ?? currency ?? 'ARS')
const money = (value, currency) => formatMoney(Number(value ?? 0), currencyLabel(currency))
const fmtDate = (value) => {
  const raw = String(value ?? '').slice(0, 10)
  if (!raw) return '—'
  const [year, month, day] = raw.split('-')

  return `${day}/${month}/${year}`
}
const comprobanteUrl = (row) => `${links.value.base ?? ''}${row.id}`
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Facturación"
      title="Comprobantes de venta"
      description="Emití facturas contra ARCA, seguí el estado de cada comprobante y abrí su ficha para ver el CAE y el historial."
      :back="{ href: links.portal ?? '/inicio', label: 'Volver al portal' }"
    >
      <template #actions>
        <a v-if="canEmit" :href="links.create" :class="primaryButton" data-testid="emitir-comprobante">
          Emitir comprobante
        </a>
      </template>
    </PageHeading>

    <form method="get" :action="links.list" class="mb-4 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-6" data-testid="comprobantes-filters">
      <input type="search" name="q" :value="filters.q ?? ''" placeholder="Cliente, número o referencia" :class="[fieldClass, 'lg:col-span-2']" />
      <select name="tipo" :class="fieldClass">
        <option value="">Todos los tipos</option>
        <option v-for="type in types" :key="type.value" :value="type.value" :selected="Number(filters.tipo) === Number(type.value)">{{ type.label }}</option>
      </select>
      <select name="estado" :class="fieldClass">
        <option value="">Todos los estados</option>
        <option v-for="status in statuses" :key="status.value" :value="status.value" :selected="filters.estado === status.value">{{ status.label }}</option>
      </select>
      <div class="flex flex-wrap items-center gap-2 lg:col-span-3">
        <label class="flex min-w-0 flex-1 basis-40 items-center gap-2 text-xs font-semibold text-ink-muted">Desde <input type="date" name="desde" :value="filters.desde ?? ''" :class="[fieldClass, 'min-w-0']" /></label>
        <label class="flex min-w-0 flex-1 basis-40 items-center gap-2 text-xs font-semibold text-ink-muted">Hasta <input type="date" name="hasta" :value="filters.hasta ?? ''" :class="[fieldClass, 'min-w-0']" /></label>
        <button type="submit" :class="secondaryButton">Filtrar</button>
        <a :href="links.list" class="inline-flex items-center text-sm font-semibold text-primary hover:underline">Limpiar</a>
      </div>
    </form>

    <PanelCard title="Comprobantes" :count="pagination.total ?? rows.length" flush>
      <div v-if="rows.length === 0" class="px-5 pb-5 text-sm text-ink-muted" data-testid="comprobantes-empty">
        <p v-if="hasFilters">No hay comprobantes con esos filtros. Probá con otro estado, tipo o período.</p>
        <p v-else>Todavía no hay comprobantes emitidos. Empezá emitiendo el primero para verlo acá con su CAE y su historial.</p>
        <a v-if="canEmit && !hasFilters" :href="links.create" class="mt-3 inline-flex font-semibold text-primary hover:underline">Emitir el primer comprobante</a>
      </div>

      <ul v-else class="divide-y divide-border-subtle sm:hidden" data-testid="comprobantes-cards">
        <li v-for="row in rows" :key="row.id" class="space-y-2 px-4 py-3 text-sm">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <a :href="comprobanteUrl(row)" class="font-semibold text-primary hover:underline">{{ row.numero_visible }}</a>
              <p class="truncate text-xs text-ink-muted">{{ row.tipo_label }} · {{ row.cliente }}</p>
              <p class="text-xs text-ink-muted">{{ fmtDate(row.fecha) }} · Punto de venta {{ row.punto_venta }}</p>
            </div>
            <div class="shrink-0 text-right">
              <p class="font-semibold text-ink">{{ money(row.total, row.moneda) }}</p>
              <StatusBadge class="mt-1" :status="row.estado" />
            </div>
          </div>
          <p v-if="row.cae" class="text-xs text-ink-muted">CAE {{ row.cae }}</p>
          <a :href="comprobanteUrl(row)" class="text-xs font-semibold text-primary hover:underline">Ver ficha</a>
        </li>
      </ul>

      <div v-if="rows.length > 0" class="hidden overflow-x-auto sm:block">
        <table class="w-full min-w-[70rem] text-left text-sm" data-testid="comprobantes-table">
          <thead class="bg-surface-subtle text-xs uppercase tracking-wide text-ink-muted">
            <tr>
              <th class="px-3 py-2">Fecha</th>
              <th class="px-3 py-2">Tipo</th>
              <th class="px-3 py-2">Punto de venta</th>
              <th class="px-3 py-2">Número</th>
              <th class="px-3 py-2">Cliente</th>
              <th class="px-3 py-2 text-right">Total</th>
              <th class="px-3 py-2">Estado</th>
              <th class="px-3 py-2">CAE</th>
              <th class="px-3 py-2"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in rows" :key="row.id">
              <td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDate(row.fecha) }}</td>
              <td class="px-3 py-2 text-ink">{{ row.tipo_label }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ row.punto_venta }}</td>
              <td class="px-3 py-2">
                <a :href="comprobanteUrl(row)" class="font-semibold text-primary hover:underline">{{ row.numero_visible }}</a>
              </td>
              <td class="px-3 py-2">
                <span class="font-semibold text-ink">{{ row.cliente }}</span>
                <span v-if="row.cliente_documento" class="block text-xs text-ink-muted">{{ row.cliente_documento }}</span>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-semibold text-ink">{{ money(row.total, row.moneda) }}</td>
              <td class="px-3 py-2"><StatusBadge :status="row.estado" /></td>
              <td class="max-w-[12rem] truncate px-3 py-2 text-xs text-ink-muted" :title="row.cae ?? ''">{{ row.cae ?? '—' }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right"><a :href="comprobanteUrl(row)" class="text-xs font-semibold text-primary hover:underline">Ver ficha</a></td>
            </tr>
          </tbody>
        </table>
      </div>

      <PaginationBar v-if="rows.length > 0" :pagination="pagination" />
    </PanelCard>
  </div>
</template>
