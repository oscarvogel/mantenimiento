<script setup>
import * as format from '../../ui/format.js'
import { computed, onMounted, ref } from 'vue'
import { ArrowPathIcon, BanknotesIcon, ChartBarSquareIcon, ClipboardDocumentCheckIcon, EyeIcon, PlusIcon, TruckIcon } from '@heroicons/vue/24/outline'
import EmptyState from './components/EmptyState.vue'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import AutocompleteSelect from './components/AutocompleteSelect.vue'
import TripClosingPanel from './components/TripClosingPanel.vue'
import { fieldClass, iconButtonSm, primaryButton, secondaryButton, tripRouteCounts, tripRouteLabel } from './helpers.js'
import { billingStateLabel, billingStateTone } from './facturacionViaje.js'

const props = defineProps({ data: { type: Object, required: true } })

const filters = computed(() => props.data.filters ?? {})
const options = computed(() => props.data.options ?? { branches: [], statuses: [], equipment: [], settlements: [], drivers: [] })
const trips = computed(() => props.data.trips ?? [])
const pagination = computed(() => ({
  page: 1,
  perPage: 25,
  perPageOptions: [10, 25, 50, 100],
  total: 0,
  pages: 1,
  from: 0,
  to: 0,
  ...(props.data.pagination ?? {}),
}))
const numberFormat = new Intl.NumberFormat('es-AR')
const fmtCount = (value) => numberFormat.format(Number(value ?? 0))
const isFirstPage = computed(() => pagination.value.page <= 1)
const isLastPage = computed(() => pagination.value.page >= pagination.value.pages)
const pageNumbers = computed(() => Array.from({ length: pagination.value.pages }, (_, index) => index + 1))
const links = computed(() => props.data.links ?? { index: '/viajes/operativos', dashboard: '/viajes/operativos/dashboard', create: '/viajes/operativos/nuevo' })
const statusTone = {
  PLANIFICADO: 'bg-info-subtle text-info-strong',
  EN_CURSO: 'bg-success-subtle text-success-strong',
  FINALIZADO: 'bg-surface-muted text-ink-muted',
  CANCELADO: 'bg-danger-subtle text-danger-strong',
}

// El filtro de patente y el orden viajan en la URL: el formulario es GET.
const plate = ref(props.data.filters?.plate ?? '')
const order = ref(props.data.filters?.order ?? 'desc')
const driver = ref(props.data.filters?.driverId ? String(props.data.filters.driverId) : '')
const driverSelectOptions = computed(() => (options.value.drivers ?? []).map((item) => ({ value: String(item.id), label: item.label })))

const fmtDate = (value) => format.formatDate(value)
// Filtros, orden y tamaño viajan en la URL: navegar entre páginas los conserva
// y volver desde el detalle de un viaje recupera la misma página (#532).
const listUrl = (changes) => {
  const query = new URLSearchParams(window.location.search)
  for (const [key, value] of Object.entries(changes)) {
    if (value === null) query.delete(key)
    else query.set(key, String(value))
  }
  const suffix = query.toString()
  return `${links.value.index}${suffix ? `?${suffix}` : ''}`
}
const pageUrl = (page) => listUrl({ pagina: page <= 1 ? null : page })
// Cambiar el tamaño vuelve a la primera página: la posición anterior deja de tener sentido.
const pageSizeUrl = (size) => listUrl({ pagina: null, por_pagina: Number(size) === 25 ? null : size })
const goToPage = (event) => window.location.assign(pageUrl(Number(event.target.value)))
const changePageSize = (event) => window.location.assign(pageSizeUrl(event.target.value))
// El detalle recibe la página, el tamaño y los filtros vigentes para que
// «Volver a viajes operativos» regrese al mismo lugar del listado (#532).
// Con `pagarLiquidacion` el detalle abre el modal de pago ya montado: es el
// mismo destino, con un parámetro más, para no romper el regreso.
const detailUrl = (id, { pagarLiquidacion = false } = {}) => {
  const volver = `${window.location.pathname}${window.location.search}`
  const params = new URLSearchParams({ volver })
  if (pagarLiquidacion) params.set('pagar-liquidacion', '1')
  return `${links.value.index}/${id}?${params}`
}

// Panel «Cierre del viaje»: se abre desde la fila de un viaje finalizado y
// también con `?cierre={id}`, que es adonde vuelven las acciones del panel
// (formalizar, pagar la liquidación) después de guardar.
const panelTripId = ref(null)
const openClosing = (id) => { panelTripId.value = Number(id) }
const returnPathFor = (id) => {
  const [path, query = ''] = String(props.data.returnTo ?? '/viajes/operativos').split('?')
  const params = new URLSearchParams(query)
  params.set('cierre', String(id))
  return `${path}?${params.toString()}`
}
onMounted(() => {
  const cierre = new URLSearchParams(window.location.search).get('cierre')
  if (!cierre || !/^\d+$/.test(cierre) || Number(cierre) <= 0) return
  panelTripId.value = Number(cierre)
  // El parámetro se limpia al abrir: recargar o cerrar el panel no lo reabre.
  const url = new URL(window.location.href)
  url.searchParams.delete('cierre')
  window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`)
})
</script>

<template>
  <div>
    <PageHeading eyebrow="Viajes" title="Viajes operativos" description="Planificá recorridos, asigná equipo y choferes, y seguí el estado de cada viaje desde que sale hasta que regresa.">
      <template #actions>
        <a :href="links.dashboard ?? '/viajes/operativos/dashboard'" :class="secondaryButton"><ChartBarSquareIcon class="mr-2 size-4" aria-hidden="true" />Tablero</a>
        <a v-if="data.canOperate" :href="links.create" :class="primaryButton"><PlusIcon class="mr-2 size-4" aria-hidden="true" />Nuevo viaje</a>
      </template>
    </PageHeading>

    <p class="mb-5 rounded-card bg-surface-raised px-4 py-3 text-sm text-ink-muted shadow-card">
      Este listado muestra solo viajes operativos planificados en el sistema. Los viajes importados del ERP anterior se consultan en
      <a :href="links.history ?? '/viajes'" class="font-semibold text-primary hover:text-primary-hover">Historial</a>.
    </p>

    <PanelCard title="Filtros" class="mb-5">
      <form method="get" class="grid gap-4 md:grid-cols-2 xl:grid-cols-4 xl:items-end">
        <!-- Aplicar filtros vuelve a la primera página y conserva el tamaño elegido. -->
        <input v-if="pagination.perPage !== 25" type="hidden" name="por_pagina" :value="pagination.perPage" />
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Desde</span>
          <input type="date" name="desde" :value="filters.from ?? ''" :class="fieldClass" />
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Hasta</span>
          <input type="date" name="hasta" :value="filters.to ?? ''" :class="fieldClass" />
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Sucursal</span>
          <select name="sucursal" :class="fieldClass">
            <option value="">Todas</option>
            <option v-for="branch in options.branches" :key="branch.id" :value="branch.id" :selected="String(branch.id) === String(filters.branchId ?? '')">{{ branch.code }} · {{ branch.name }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Estado</span>
          <select name="estado" :class="fieldClass">
            <option value="">Todos</option>
            <option v-for="status in options.statuses" :key="status.value" :value="status.value" :selected="status.value === filters.status">{{ status.label }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Pago de liquidación</span>
          <select name="liquidacion" :class="fieldClass">
            <option v-for="option in options.settlements ?? []" :key="option.value" :value="option.value" :selected="option.value === (filters.settlement ?? '')">{{ option.label }}</option>
          </select>
          <span class="mt-1 block text-xs text-ink-muted">Solo aplica a viajes finalizados.</span>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Patente</span>
          <AutocompleteSelect v-model="plate" name="patente" :options="options.equipment ?? []" placeholder="Elegí tractor o acoplado" />
          <span class="mt-1 block text-xs text-ink-muted">Trae todos los viajes del equipo, del más nuevo al más viejo.</span>
        </label>
        <div class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Chofer</span>
          <AutocompleteSelect v-model="driver" name="chofer" :options="driverSelectOptions" placeholder="Todos los choferes" />
        </div>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Orden</span>
          <select name="orden" :class="fieldClass">
            <option value="desc" :selected="order === 'desc'">Más recientes primero</option>
            <option value="asc" :selected="order === 'asc'">Más antiguos primero</option>
          </select>
          <span class="mt-1 block text-xs text-ink-muted">Para ver la historia de una patente, ordená de más antigua a más nueva.</span>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Buscar</span>
          <input type="search" name="buscar" :value="filters.search ?? ''" placeholder="Número u observaciones" :class="fieldClass" />
        </label>
        <div class="flex flex-wrap gap-2 md:col-span-2 xl:col-span-4">
          <button type="submit" :class="primaryButton"><ArrowPathIcon class="mr-2 size-4" aria-hidden="true" />Aplicar filtros</button>
          <a :href="links.index" :class="secondaryButton">Limpiar</a>
        </div>
      </form>
    </PanelCard>

    <PanelCard v-if="trips.length === 0 && data.hasActiveFilters" title="Viajes">
      <EmptyState title="Ningún viaje cumple estos filtros" description="Probá con otro período, estado, patente o chofer, o limpiá los filtros para ver todos los viajes." />
      <div class="mt-2 text-center">
        <a :href="links.index" :class="secondaryButton">Limpiar filtros</a>
      </div>
    </PanelCard>

    <PanelCard v-else-if="trips.length === 0" title="Viajes">
      <EmptyState title="Todavía no hay viajes operativos para mostrar" description="Cuando planifiques un viaje vas a ver acá su recorrido, equipo, choferes y estado. Los viajes importados se consultan en Historial." />
      <div v-if="data.canOperate" class="mt-2 text-center">
        <a :href="links.create" :class="primaryButton"><PlusIcon class="mr-2 size-4" aria-hidden="true" />Planificar el primer viaje</a>
      </div>
    </PanelCard>

    <PanelCard v-else title="Viajes" :count="pagination.total">
      <div class="overflow-x-auto">
        <table class="ui-table w-full min-w-[64rem] text-left text-sm">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-4 py-3">Viaje</th>
              <th class="px-4 py-3">Estado</th>
              <th class="px-4 py-3">Facturación</th>
              <th class="px-4 py-3">Salida</th>
              <th class="px-4 py-3">Recorrido</th>
              <th class="px-4 py-3">Tractor / acoplado</th>
              <th class="px-4 py-3">Choferes</th>
              <th class="px-4 py-3 text-right">Paradas</th>
              <th class="px-4 py-3 text-right">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="trip in trips" :key="trip.id">
              <td class="whitespace-nowrap px-4 py-3">
                <span class="flex items-center gap-2 font-semibold text-ink"><TruckIcon class="size-4 text-ink-muted" aria-hidden="true" />#{{ trip.numero }}</span>
                <span class="mt-0.5 block text-xs text-ink-muted">{{ trip.estado_label }}</span>
              </td>
              <td class="px-4 py-3">
                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="statusTone[trip.estado] ?? 'bg-surface-muted text-ink-muted'">{{ trip.estado_label }}</span>
                <span v-if="trip.recorrido_cerrado && trip.estado === 'EN_CURSO'" class="mt-1 block">
                  <span class="inline-flex rounded-full bg-warning-subtle px-2.5 py-1 text-xs font-semibold text-warning-strong">Recorrido cerrado</span>
                  <span class="mt-0.5 block text-xs text-ink-muted">Falta cerrar el viaje</span>
                </span>
                <span v-if="trip.liquidacion_pagada" class="mt-1 block" data-testid="settlement-paid-badge">
                  <span class="inline-flex rounded-full bg-success-subtle px-2.5 py-1 text-xs font-semibold text-success-strong">Liquidación pagada</span>
                  <span class="mt-0.5 block text-xs text-ink-muted">{{ fmtDate(trip.liquidacion_pagada_at) }}</span>
                </span>
                <span v-else-if="trip.estado === 'FINALIZADO'" class="mt-1 block" data-testid="settlement-pending-badge">
                  <span class="inline-flex rounded-full bg-warning-subtle px-2.5 py-1 text-xs font-semibold text-warning-strong">Pago pendiente</span>
                </span>
              </td>
              <td class="px-4 py-3">
                <span v-if="trip.facturacion_estado" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="billingStateTone(trip.facturacion_estado)" data-testid="trip-billing-state">
                  {{ trip.facturacion_label || billingStateLabel(trip.facturacion_estado) }}
                </span>
                <span v-else class="text-xs text-ink-muted">—</span>
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-ink-muted">{{ fmtDate(trip.fecha_salida_real || trip.fecha_salida_planificada) }}</td>
              <td class="px-4 py-3">
                <p class="font-semibold text-ink">{{ tripRouteLabel(trip) }}</p>
                <p class="mt-0.5 text-xs text-ink-muted">{{ tripRouteCounts(trip) }}</p>
              </td>
              <td class="px-4 py-3 text-ink-muted">
                <p>{{ trip.tractor ?? 'Sin tractor' }}</p>
                <p v-if="trip.acoplado" class="text-xs">{{ (trip.acoplados ?? [trip.acoplado]).join(' · ') }}</p>
              </td>
              <td class="px-4 py-3 text-ink-muted">{{ (trip.choferes ?? []).join(' · ') || 'Sin chofer' }}</td>
              <td class="px-4 py-3 text-right text-ink-muted">{{ trip.paradas }}</td>
              <td class="px-4 py-3 text-right">
                <div class="flex items-center justify-end gap-1 whitespace-nowrap">
                  <a
                    :href="detailUrl(trip.id)"
                    :class="iconButtonSm"
                    title="Ver viaje"
                    data-testid="view-trip-from-list"
                    :aria-label="`Ver viaje #${trip.numero}`"
                  ><EyeIcon class="size-5" aria-hidden="true" /></a>
                  <button
                    v-if="trip.estado === 'FINALIZADO'"
                    type="button"
                    :class="iconButtonSm"
                    title="Cierre del viaje"
                    data-testid="open-trip-closing"
                    :aria-label="`Cierre del viaje #${trip.numero}`"
                    @click="openClosing(trip.id)"
                  ><ClipboardDocumentCheckIcon class="size-5" aria-hidden="true" /></button>
                  <a
                    v-if="data.canMarkSettlementPaid && trip.estado === 'FINALIZADO' && !trip.liquidacion_pagada"
                    :href="detailUrl(trip.id, { pagarLiquidacion: true })"
                    :class="iconButtonSm"
                    title="Marcar pagado"
                    data-testid="mark-settlement-paid-from-list"
                    :aria-label="`Marcar como pagada la liquidación del viaje #${trip.numero}`"
                  ><BanknotesIcon class="size-5" aria-hidden="true" /></a>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <nav aria-label="Paginación de viajes operativos" class="mt-4 flex flex-col gap-3 border-t border-border-subtle pt-4 lg:flex-row lg:items-center lg:justify-between">
        <p class="text-sm text-ink-muted" aria-live="polite">
          Mostrando <span class="font-semibold text-ink">{{ fmtCount(pagination.from) }}–{{ fmtCount(pagination.to) }}</span>
          de <span class="font-semibold text-ink">{{ fmtCount(pagination.total) }}</span> {{ Number(pagination.total) === 1 ? 'viaje' : 'viajes' }}
          · Página {{ pagination.page }} de {{ pagination.pages }}
        </p>
        <div class="flex flex-wrap items-center gap-2">
          <label class="flex items-center gap-2 text-sm font-semibold text-ink-muted">
            Mostrar
            <select :value="pagination.perPage" class="min-h-10 rounded-pill border border-transparent bg-surface-muted px-2 text-ink" aria-label="Viajes por página" @change="changePageSize">
              <option v-for="size in pagination.perPageOptions" :key="size" :value="size">{{ size }}</option>
            </select>
          </label>
          <template v-if="pagination.pages > 1">
            <span v-if="isFirstPage" :class="[secondaryButton, 'cursor-not-allowed opacity-50']" aria-disabled="true">Primera</span>
            <a v-else :href="pageUrl(1)" :class="secondaryButton">Primera</a>
            <span v-if="isFirstPage" :class="[secondaryButton, 'cursor-not-allowed opacity-50']" aria-disabled="true">Anterior</span>
            <a v-else :href="pageUrl(pagination.page - 1)" :class="secondaryButton" rel="prev">Anterior</a>
            <label class="flex items-center gap-2 text-sm font-semibold text-ink-muted">
              Página
              <select :value="pagination.page" class="min-h-10 rounded-pill border border-transparent bg-surface-muted px-2 text-ink" aria-label="Ir a la página" @change="goToPage">
                <option v-for="number in pageNumbers" :key="number" :value="number">{{ number }}</option>
              </select>
            </label>
            <span v-if="isLastPage" :class="[secondaryButton, 'cursor-not-allowed opacity-50']" aria-disabled="true">Siguiente</span>
            <a v-else :href="pageUrl(pagination.page + 1)" :class="secondaryButton" rel="next">Siguiente</a>
            <span v-if="isLastPage" :class="[secondaryButton, 'cursor-not-allowed opacity-50']" aria-disabled="true">Última</span>
            <a v-else :href="pageUrl(pagination.pages)" :class="secondaryButton">Última</a>
          </template>
        </div>
      </nav>
    </PanelCard>

    <TripClosingPanel
      v-if="panelTripId"
      :data="data"
      :trip-id="panelTripId"
      :return-path="returnPathFor(panelTripId)"
      :detail-href="detailUrl(panelTripId)"
      @close="panelTripId = null"
    />
  </div>
</template>
