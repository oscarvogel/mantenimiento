<script setup>
import { computed, nextTick, ref } from 'vue'
import { ArrowPathIcon, ChartBarIcon, ExclamationTriangleIcon, HomeIcon } from '@heroicons/vue/24/outline'
import * as format from '../../ui/format.js'
import { fieldClass, primaryButton, secondaryButton } from '../../ui/buttons.js'
import TripsMonthlyChart from './charts/TripsMonthlyChart.vue'
import TripsCostComposition from './charts/TripsCostComposition.vue'
import TripsMarginRanking from './charts/TripsMarginRanking.vue'
import TripsUnitEconomicsChart from './charts/TripsUnitEconomicsChart.vue'
import TripsRevenueToMargin from './charts/TripsRevenueToMargin.vue'
import TripsMaintenanceBridge from './charts/TripsMaintenanceBridge.vue'

const props = defineProps({ data: { type: Object, required: true } })

const filters = computed(() => props.data.filters ?? {})
const options = computed(() => props.data.options ?? { branches: [], equipment: [], drivers: [], customers: [] })
const summary = computed(() => props.data.summary ?? {})
const maintenance = computed(() => props.data.maintenance ?? {})
const maintenanceSummary = computed(() => summary.value.maintenance ?? {})
const equipment = computed(() => props.data.equipment ?? [])
const quality = computed(() => props.data.quality ?? { rows: [], without_result: 0, with_warnings: 0 })
const monthly = computed(() => props.data.monthly ?? [])
const trips = computed(() => props.data.trips ?? [])
const pagination = computed(() => props.data.pagination ?? { page: 1, pages: 1, total: 0 })
const links = computed(() => props.data.links ?? { index: '/gerencial/viajes', portal: '/inicio', history: '/viajes/operativos' })

const money = (value) => format.formatMoney(value, { empty: 'Sin datos' })
const number = (value) => format.formatNumber(value, 0)
const number1 = (value) => format.formatNumber(value, 1)
const pct = (value) => value === null || value === undefined ? 'Sin datos' : `${format.formatNumber(value, 1)}%`
const ratio = (value) => value === null || value === undefined ? 'Sin datos' : format.formatMoney(value, { cents: true })
const date = (value) => format.formatDate(value)
const maintenanceMoney = (row) => {
  if (!row) return 'Sin datos'
  if (row.all_without_amount) return 'Sin monto valorizado'
  return money(row.cost)
}
const afterMargin = (row) => {
  if (row?.has_trips === false) return 'Sin viajes'
  if (row?.maintenance_informational) return 'No atribuible'
  if (row?.margin_after_maintenance === null || row?.margin_after_maintenance === undefined) {
    return row?.maintenance?.all_without_amount ? 'Sin monto valorizado' : 'Sin datos'
  }
  return money(row.margin_after_maintenance)
}
const afterMarginTone = (row) => {
  if (row?.has_trips === false || row?.maintenance_informational) return 'text-ink-muted'
  return marginTone(row?.margin_after_maintenance)
}
const monthLabel = (key) => {
  const [year, month] = String(key ?? '').split('-')
  return year && month ? `${month}/${year}` : String(key ?? '')
}
const marginTone = (value) => value === null || value === undefined ? 'text-ink-muted' : (Number(value) < 0 ? 'text-danger-strong' : 'text-success-strong')
const qualityTone = {
  COMPLETO: 'bg-success-subtle text-success-strong',
  COMBUSTIBLE_SIN_PRECIO: 'bg-warning-subtle text-warning-strong',
  SIN_TRAMOS: 'bg-surface-muted text-ink-muted',
  SIN_FACTURACION: 'bg-warning-subtle text-warning-strong',
  MULTIPLES_CHOFERES: 'bg-warning-subtle text-warning-strong',
  SIN_PORCENTAJE: 'bg-warning-subtle text-warning-strong',
  SIN_LIQUIDACION: 'bg-warning-subtle text-warning-strong',
}

const branchLabel = computed(() => {
  const branch = options.value.branches.find((item) => Number(item.id) === Number(filters.value.branchId))
  return branch?.name ?? 'Todas las autorizadas'
})
const periodLabel = computed(() => `${date(filters.value.from)} al ${date(filters.value.to)} · ${branchLabel.value}`)
const hasTrips = computed(() => pagination.value.total > 0)
const hasMaintenance = computed(() => Number(maintenance.value.equipment_with_maintenance ?? 0) > 0)
const hasData = computed(() => hasTrips.value || hasMaintenance.value || equipment.value.length > 0)
// El período es el dato que explica un reporte vacío: si no hay viajes, los
// filtros se muestran abiertos. El botón del estado vacío permite reabrirlos
// si el operador los cerró a mano.
const filtersPanel = ref(null)
const fromInput = ref(null)
const openFilters = async () => {
  if (filtersPanel.value) {
    filtersPanel.value.open = true
    filtersPanel.value.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }
  await nextTick()
  fromInput.value?.focus()
}

const costComposition = computed(() => {
  const s = summary.value
  return [
    { key: 'fuel', label: 'Combustible', value: s.fuel, color: 'rgb(var(--primary))' },
    { key: 'expenses', label: 'Gastos', value: s.expenses, color: 'rgb(var(--accent))' },
    { key: 'commission', label: 'Comisión del chofer', value: s.commission, color: 'rgb(var(--brand-400))' },
    { key: 'other', label: 'Otros haberes', value: s.other_earnings, color: 'rgb(var(--ink-subtle))' },
  ]
})
const revenueToMargin = computed(() => ({
  revenue: summary.value.revenue,
  fuel: summary.value.fuel,
  expenses: summary.value.expenses,
  commission: summary.value.commission,
  otherEarnings: summary.value.other_earnings,
  margin: summary.value.margin,
}))
const equipmentMargin = computed(() => (props.data.equipment ?? [])
  .filter((row) => row.margin !== null && row.margin !== undefined)
  .map((row) => ({
    key: row.key,
    label: row.label,
    value: row.margin,
  })))
const driverMargin = computed(() => (props.data.drivers ?? []).map((row) => ({
  key: row.key,
  label: row.label,
  value: row.margin,
})))

const cards = computed(() => {
  const s = summary.value
  const m = maintenance.value
  // El costo valorizado vive en summary.maintenance; el objeto superior solo
  // trae los contadores y enlaces. Usar el objeto equivocado dejaba la tarjeta
  // en «Sin datos» aunque hubiera OT con importe.
  const totalMaintenance = summary.value.maintenance ?? {}
  const parts = Number(totalMaintenance.parts_identified ?? 0)
  const partsHint = parts > 0 ? ` · ${money(parts)} en repuestos identificados` : ''
  const maintenanceHint = totalMaintenance.all_without_amount
    ? 'OT finalizadas sin monto valorizado'
    : (m.include_parts === false
      ? `OT finalizadas sin repuestos${partsHint}`
      : `OT finalizadas con repuestos incluidos${partsHint}`)
  const afterHint = m.attribution_blocked
    ? 'No se descuenta en una vista filtrada por cliente o chofer'
    : (m.missing_amount_total > 0 || m.missing_conversion_total > 0
      ? 'Resultado parcial: quedan OT sin monto o sin conversión'
      : 'Facturación menos costo operativo y mantenimiento del período')
  return [
    { label: 'Viajes cerrados', value: number(s.trips), hint: `${number(s.trips_with_result)} con resultado · ${number(s.trips_without_result)} sin datos` },
    { label: 'Facturación', value: money(s.revenue), hint: 'Flete de facturación de los viajes con resultado' },
    { label: 'Costo operativo', value: money(s.operating_cost), hint: 'Combustible + gastos + comisión + otros haberes' },
    { label: 'Margen de viajes', value: money(s.margin), hint: 'Facturación menos costo operativo, antes de mantenimiento', tone: marginTone(s.margin) },
    { label: 'Margen de viajes %', value: pct(s.margin_pct), hint: 'Margen de viajes sobre facturación', tone: marginTone(s.margin) },
    { label: 'Km recorridos', value: s.km === null || s.km === undefined ? 'Sin datos' : `${number(s.km)} km`, hint: s.liters_per_100 === null ? 'Sin consumo calculable' : `${number1(s.liters_per_100)} L/100 km` },
    { key: 'maintenance', label: 'Mantenimiento', value: totalMaintenance.all_without_amount ? 'Sin monto valorizado' : money(totalMaintenance.cost), hint: maintenanceHint, tone: totalMaintenance.is_partial ? 'text-warning-strong' : undefined },
    { label: 'Margen después de mantenimiento', value: m.attribution_blocked ? 'No atribuible' : money(s.margin_after_maintenance), hint: afterHint, tone: m.attribution_blocked ? 'text-ink-muted' : marginTone(s.margin_after_maintenance) },
    { label: 'OT sin monto / revisar', value: number(m.missing_amount_total ?? 0), hint: 'Abrir el listado filtrado por el período', href: m.links?.missing_amount },
  ]
})

const costRows = computed(() => {
  const s = summary.value
  const m = summary.value.maintenance ?? {}
  const rows = [
    { label: 'Combustible', value: money(s.fuel) },
    { label: 'Gastos', value: money(s.expenses) },
    { label: 'Comisión del chofer', value: money(s.commission) },
    { label: 'Otros haberes', value: money(s.other_earnings) },
    { label: 'Mantenimiento de OT', value: m.all_without_amount ? 'Sin monto valorizado' : money(m.cost) },
  ]
  if (Number(m.parts_identified ?? 0) > 0) {
    rows.push({ label: '— Repuestos identificados', value: money(m.parts_identified) })
  }

  return rows
})

const ratios = computed(() => {
  const s = summary.value
  return [
    { label: 'Facturación por km', value: ratio(s.revenue_per_km) },
    { label: 'Costo por km', value: ratio(s.cost_per_km) },
    { label: 'Margen por km', value: ratio(s.margin_per_km) },
    { label: 'Combustible por km', value: ratio(s.fuel_per_km) },
    { label: 'Costo por litro', value: ratio(s.cost_per_liter) },
    { label: 'Consumo', value: s.liters_per_100 === null || s.liters_per_100 === undefined ? 'Sin datos' : `${number1(s.liters_per_100)} L/100 km` },
  ]
})

const groupTables = computed(() => [
  { key: 'branches', title: 'Por sucursal', rows: props.data.branches ?? [] },
  { key: 'drivers', title: 'Por chofer', rows: props.data.drivers ?? [] },
  { key: 'customers', title: 'Por cliente principal', rows: props.data.customers ?? [] },
].filter((table) => table.rows.length > 0))

const pageUrl = (page) => {
  const params = new URLSearchParams(window.location.search)
  if (page <= 1) params.delete('pagina')
  else params.set('pagina', String(page))
  const query = params.toString()
  return `${links.value.index}${query ? `?${query}` : ''}`
}
</script>

<template>
  <div>
    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <p class="flex items-center gap-2 text-sm font-semibold text-primary">
          <ChartBarIcon class="size-5" aria-hidden="true" />Gerencial · Viajes
        </p>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-ink sm:text-3xl">Resultado de viajes</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-ink-muted">
          Facturación, costo operativo y margen de los viajes cerrados, más el mantenimiento de las OT finalizadas del
          período. El margen de viajes conserva la regla de la ficha; cuando falta un dato mínimo se muestra
          <strong class="font-semibold text-ink">Sin datos</strong>, nunca un cero que parezca medido.
        </p>
      </div>
      <a v-if="links.portal" :href="links.portal" :class="[secondaryButton, 'self-start sm:self-auto']">
        <HomeIcon class="size-5" aria-hidden="true" />Volver al inicio
      </a>
    </header>

    <details ref="filtersPanel" class="group mt-6 rounded-card bg-surface-raised shadow-card" :open="!hasData">
      <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 marker:hidden sm:px-5">
        <span class="min-w-0">
          <span class="block text-sm font-semibold text-ink">Período</span>
          <span class="block truncate text-xs text-ink-muted">{{ periodLabel }}</span>
        </span>
        <span class="text-sm font-semibold text-primary group-open:hidden">Editar</span>
        <span class="hidden text-sm font-semibold text-primary group-open:inline">Cerrar</span>
      </summary>
      <form :action="links.index" method="get" class="grid gap-3 border-t border-border-subtle p-4 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7 xl:items-end">
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Desde</span>
          <input ref="fromInput" type="date" name="desde" :value="filters.from ?? ''" :class="fieldClass" />
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Hasta</span>
          <input type="date" name="hasta" :value="filters.to ?? ''" :class="fieldClass" />
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Sucursal</span>
          <select name="sucursal" :class="fieldClass">
            <option value="">Todas</option>
            <option v-for="branch in options.branches" :key="branch.id" :value="branch.id" :selected="Number(filters.branchId) === Number(branch.id)">{{ branch.name }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Equipo</span>
          <select name="equipo" :class="fieldClass">
            <option value="">Todos</option>
            <option v-for="item in options.equipment" :key="item.id" :value="item.id" :selected="Number(filters.equipmentId) === Number(item.id)">{{ item.label }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Chofer</span>
          <select name="chofer" :class="fieldClass">
            <option value="">Todos</option>
            <option v-for="item in options.drivers" :key="item.id" :value="item.id" :selected="Number(filters.driverId) === Number(item.id)">{{ item.label }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Cliente</span>
          <select name="cliente" :class="fieldClass">
            <option value="">Todos</option>
            <option v-for="item in options.customers" :key="item.id" :value="item.id" :selected="Number(filters.customerId) === Number(item.id)">{{ item.label }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold text-ink">Orden</span>
          <select name="orden" :class="fieldClass">
            <option value="margen_desc" :selected="filters.sort === 'margen_desc'">Mejor margen</option>
            <option value="margen_asc" :selected="filters.sort === 'margen_asc'">Peor margen</option>
            <option value="fecha_desc" :selected="filters.sort === 'fecha_desc'">Cierre más reciente</option>
          </select>
        </label>
        <label class="flex items-start gap-3 rounded-lg border border-border-subtle bg-surface p-3 sm:col-span-2 lg:col-span-2">
          <input type="hidden" name="incluir_repuestos" value="0" />
          <input
            type="checkbox"
            name="incluir_repuestos"
            value="1"
            :checked="filters.includeParts !== false"
            class="mt-0.5 size-4 rounded border-border text-primary focus:ring-primary"
          />
          <span>
            <span class="block text-sm font-semibold text-ink">Incluir repuestos</span>
            <span class="block text-xs leading-5 text-ink-muted">Si lo desactivás, solo se restan los repuestos con desglose verificable.</span>
          </span>
        </label>
        <div class="flex flex-wrap gap-2 sm:col-span-2 lg:col-span-4 xl:col-span-7">
          <button type="submit" :class="primaryButton"><ArrowPathIcon class="size-4" aria-hidden="true" />Aplicar</button>
          <a :href="links.index" :class="secondaryButton">Limpiar</a>
        </div>
      </form>
    </details>

    <section aria-label="Indicadores" class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-3 2xl:grid-cols-6">
      <article v-for="card in cards" :key="card.label" :data-testid="card.key ? `card-${card.key}` : null" class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">{{ card.label }}</p>
        <p class="mt-2 text-2xl font-bold tabular-nums" :class="card.tone ?? 'text-ink'">
          <a v-if="card.href" :href="card.href" class="underline decoration-primary/40 underline-offset-4 hover:text-primary">{{ card.value }}</a>
          <template v-else>{{ card.value }}</template>
        </p>
        <p class="mt-1 text-xs leading-5 text-ink-muted">
          <a v-if="card.href" :href="card.href" class="font-semibold text-primary hover:text-primary-hover">{{ card.hint }}</a>
          <template v-else>{{ card.hint }}</template>
        </p>
      </article>
    </section>

    <section
      v-if="maintenance.attribution_blocked || maintenance.missing_amount_total > 0 || maintenance.missing_conversion_total > 0 || maintenance.include_parts === false || maintenance.equipment_with_maintenance > 0"
      class="mt-5 rounded-xl border border-warning/30 bg-warning-subtle p-4 sm:p-5"
      aria-labelledby="trips-maintenance-quality"
    >
      <h2 id="trips-maintenance-quality" class="flex items-center gap-2 text-sm font-bold text-warning-strong">
        <ExclamationTriangleIcon class="size-5" aria-hidden="true" />Mantenimiento y margen parcial
      </h2>
      <p v-if="maintenance.attribution_blocked" class="mt-2 text-sm leading-6 text-ink">
        {{ maintenance.attribution_message }}
      </p>
      <ul class="mt-3 space-y-2 text-sm leading-6 text-ink">
        <li v-if="maintenance.missing_amount_total > 0">
          <strong class="font-semibold">Resultado parcial:</strong>
          {{ number(maintenance.missing_amount_total) }} OT finalizadas del período no tienen monto asignado.
          <a :href="maintenance.links?.missing_amount" class="font-semibold text-primary hover:text-primary-hover">Abrir el listado</a>.
        </li>
        <li v-if="maintenance.missing_conversion_total > 0">
          {{ number(maintenance.missing_conversion_total) }} OT en moneda extranjera no tienen conversión histórica a ARS y no se suman al margen.
          <a :href="maintenance.links?.missing_conversion" class="font-semibold text-primary hover:text-primary-hover">Revisarlas</a>.
        </li>
        <li v-if="maintenance.include_parts === false && maintenance.missing_parts_total > 0">
          {{ number(maintenance.missing_parts_total) }} OT no tienen desglose de repuestos verificable; se mantuvo el total documentado y el margen es parcial.
          <a :href="maintenance.links?.missing_parts" class="font-semibold text-primary hover:text-primary-hover">Ver las OT</a>.
        </li>
      </ul>
      <p class="mt-3 text-xs leading-5 text-ink-muted">{{ maintenance.zero_ambiguity }}</p>
      <p class="mt-2 text-xs leading-5 text-ink-muted">{{ maintenance.overlap_warning }}</p>
      <p v-if="maintenance.can_open_orders === false" class="mt-2 text-xs font-semibold text-warning-strong">
        Tu usuario puede ver el resultado, pero no abrir el detalle de las OT. Pedí el permiso «Ver órdenes de trabajo» para revisarlas.
      </p>
    </section>

    <section v-if="hasTrips" class="mt-6 grid gap-4 lg:grid-cols-2">
      <TripsMonthlyChart :rows="monthly" :month-label="monthLabel" />
      <TripsUnitEconomicsChart :rows="monthly" :month-label="monthLabel" />
    </section>

    <section v-if="hasTrips" class="mt-4 grid gap-4 lg:grid-cols-2">
      <TripsRevenueToMargin v-bind="revenueToMargin" />
      <TripsCostComposition :items="costComposition" />
    </section>

    <section v-if="hasData" class="mt-4">
      <TripsMaintenanceBridge
        :margin="summary.margin"
        :maintenance-cost="maintenanceSummary.cost ?? null"
        :margin-after="summary.margin_after_maintenance"
        :detail="maintenanceSummary"
        :blocked="maintenance.attribution_blocked === true"
        :include-parts="filters.includeParts !== false"
      />
    </section>

    <section v-if="hasTrips && (equipmentMargin.length || driverMargin.length)" class="mt-4 grid gap-4 lg:grid-cols-2">
      <TripsMarginRanking
        v-if="equipmentMargin.length"
        title="Margen por equipo"
        description="Los equipos con mejor margen del período. Las barras a la izquierda son pérdidas."
        :items="equipmentMargin"
        :formatter="money"
        empty-text="No hay equipos con margen calculable."
      />
      <TripsMarginRanking
        v-if="driverMargin.length"
        title="Margen por chofer"
        description="Los choferes con mejor margen del período. Las barras a la izquierda son pérdidas."
        :items="driverMargin"
        :formatter="money"
        empty-text="No hay choferes con margen calculable."
      />
    </section>

    <section v-if="quality.without_result > 0 || quality.with_warnings > 0" class="mt-5 rounded-xl border border-warning/30 bg-warning-subtle p-4 sm:p-5" aria-labelledby="trips-quality">
      <h2 id="trips-quality" class="flex items-center gap-2 text-sm font-bold text-warning-strong">
        <ExclamationTriangleIcon class="size-5" aria-hidden="true" />Calidad de los datos
      </h2>
      <p class="mt-1 text-sm leading-6 text-ink">
        El margen se suma solo sobre los viajes con datos completos. Los viajes sin resultado no se incluyen en la
        facturación ni en el margen, y se muestran igual en el detalle para que el total no esconda filas.
      </p>
      <ul class="mt-3 flex flex-wrap gap-2 text-xs">
        <li v-for="row in quality.rows" :key="row.key">
          <span class="rounded-full px-2.5 py-1 font-semibold" :class="qualityTone[row.key] ?? 'bg-surface-muted text-ink-muted'">
            {{ row.label }}: {{ number(row.count) }}
          </span>
        </li>
      </ul>
    </section>

    <div v-if="hasTrips" class="mt-6 grid gap-4 lg:grid-cols-2">
      <section class="rounded-card bg-surface-raised p-5 shadow-card" aria-labelledby="trips-costs">
        <h2 id="trips-costs" class="text-lg font-bold text-ink">Costos del período</h2>
        <dl class="mt-4 divide-y divide-border-subtle text-sm">
          <div v-for="row in costRows" :key="row.label" class="flex items-center justify-between gap-3 py-2.5">
            <dt class="text-ink-muted">{{ row.label }}</dt>
            <dd class="font-semibold tabular-nums text-ink">{{ row.value }}</dd>
          </div>
          <div class="flex items-center justify-between gap-3 py-2.5">
            <dt class="font-semibold text-ink">Costo operativo</dt>
            <dd class="font-bold tabular-nums text-ink">{{ money(summary.operating_cost) }}</dd>
          </div>
          <div class="flex items-center justify-between gap-3 py-2.5">
            <dt class="font-semibold text-ink">Margen de viajes</dt>
            <dd class="font-bold tabular-nums" :class="marginTone(summary.margin)">{{ money(summary.margin) }}</dd>
          </div>
          <div class="flex items-center justify-between gap-3 py-2.5">
            <dt class="font-semibold text-ink">Margen después de mantenimiento</dt>
            <dd class="font-bold tabular-nums" :class="marginTone(summary.margin_after_maintenance)">
              {{ maintenance.attribution_blocked ? 'No atribuible' : money(summary.margin_after_maintenance) }}
            </dd>
          </div>
        </dl>
        <p v-if="summary.fuel_without_price_trips > 0" class="mt-3 rounded-lg bg-warning-subtle px-3 py-2 text-xs text-warning-strong">
          {{ number(summary.fuel_without_price_trips) }} {{ summary.fuel_without_price_trips === 1 ? 'viaje tiene' : 'viajes tienen' }}
          combustible sin precio: ese costo todavía no está incluido en el margen.
        </p>
      </section>

      <section class="rounded-card bg-surface-raised p-5 shadow-card" aria-labelledby="trips-ratios">
        <h2 id="trips-ratios" class="text-lg font-bold text-ink">Indicadores por km</h2>
        <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
          <div v-for="row in ratios" :key="row.label" class="rounded-lg bg-surface p-3">
            <dt class="text-xs font-semibold text-ink-muted">{{ row.label }}</dt>
            <dd class="mt-1 font-semibold tabular-nums text-ink">{{ row.value }}</dd>
          </div>
        </dl>
      </section>
    </div>

    <section v-if="equipment.length" class="mt-6 overflow-hidden rounded-card bg-surface-raised shadow-card" aria-labelledby="trips-maintenance-equipment">
      <div class="flex flex-wrap items-end justify-between gap-3 border-b border-border px-5 py-4 sm:px-6">
        <div>
          <h2 id="trips-maintenance-equipment" class="text-lg font-bold text-ink">Resultado por camión</h2>
          <p class="mt-1 text-xs text-ink-muted">
            Viajes cerrados y OT finalizadas del período, cruzados por ID de equipo. Incluye camiones con mantenimiento
            y sin viajes cerrados.
          </p>
        </div>
        <p v-if="maintenance.attribution_blocked" class="max-w-md text-xs leading-5 text-warning-strong">
          {{ maintenance.attribution_message }}
        </p>
      </div>
      <div class="overflow-x-auto">
        <table class="ui-table w-full min-w-[72rem] text-left text-sm">
          <thead class="bg-surface-muted text-xs font-semibold uppercase tracking-wide text-ink-muted">
            <tr>
              <th class="px-3 py-3">Camión</th>
              <th class="px-3 py-3 text-right">Viajes</th>
              <th class="px-3 py-3 text-right">Facturación</th>
              <th class="px-3 py-3 text-right">Egresos de viajes</th>
              <th class="px-3 py-3 text-right">Margen de viajes</th>
              <th class="px-3 py-3 text-right">Mantenimiento</th>
              <th class="px-3 py-3 text-right">Margen después</th>
              <th class="px-3 py-3 text-right">OT sin monto</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in equipment" :key="row.key" class="hover:bg-surface-subtle">
              <td class="px-3 py-3">
                <span class="font-semibold text-ink">{{ row.label }}</span>
                <span v-if="!row.has_trips" class="mt-1 block text-xs font-semibold text-warning-strong">Solo mantenimiento en el período</span>
                <span v-if="row.maintenance?.is_partial" class="mt-1 block text-xs text-warning-strong">Resultado parcial</span>
                <span v-if="row.maintenance?.orders_without_conversion > 0" class="mt-1 block text-xs text-warning-strong">
                  {{ number(row.maintenance.orders_without_conversion) }} OT sin conversión a ARS
                </span>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink-muted">
                <template v-if="row.has_trips">{{ number(row.trips) }}<span class="block text-xs">{{ number(row.trips_with_result) }} con resultado</span></template>
                <template v-else>Sin viajes</template>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink">{{ row.has_trips ? money(row.revenue) : 'Sin viajes' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink">{{ row.has_trips ? money(row.operating_cost) : 'Sin viajes' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right font-semibold tabular-nums" :class="marginTone(row.margin)">{{ row.has_trips ? money(row.margin) : 'Sin viajes' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right font-semibold tabular-nums" :class="row.maintenance?.is_partial ? 'text-warning-strong' : 'text-ink'">
                {{ maintenanceMoney(row.maintenance) }}
                <span v-if="row.maintenance?.orders > 0" class="block text-xs font-normal text-ink-muted">
                  {{ number(row.maintenance.orders) }} OT · {{ number(row.maintenance.orders_with_amount) }} valorizadas
                </span>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right font-bold tabular-nums" :class="afterMarginTone(row)">{{ afterMargin(row) }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums">
                <a
                  v-if="row.maintenance?.orders_without_amount > 0"
                  :href="row.links?.missing_amount"
                  class="font-semibold text-primary hover:text-primary-hover"
                >{{ number(row.maintenance.orders_without_amount) }} revisar</a>
                <span v-else class="text-ink-muted">0</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="border-t border-border-subtle px-5 py-3 text-xs leading-5 text-ink-muted sm:px-6">
        El mantenimiento se imputa por ID de equipo, nunca por patente o etiqueta. Un camión sin viajes cerrados no
        produce un porcentaje ficticio: solo muestra su costo de mantenimiento.
      </p>
    </section>

    <section v-if="hasTrips" class="mt-6 overflow-hidden rounded-card bg-surface-raised shadow-card" aria-labelledby="trips-detail">
      <div class="flex flex-wrap items-end justify-between gap-3 border-b border-border px-5 py-4 sm:px-6">
        <div>
          <h2 id="trips-detail" class="text-lg font-bold text-ink">Viajes cerrados</h2>
          <p class="mt-1 text-xs text-ink-muted">{{ number(pagination.total) }} viajes en el período</p>
        </div>
        <a :href="links.history" :class="secondaryButton">Viajes operativos</a>
      </div>
      <div class="overflow-x-auto">
        <table class="ui-table w-full min-w-[78rem] text-left text-sm">
          <thead class="bg-surface-muted text-xs font-semibold uppercase tracking-wide text-ink-muted">
            <tr>
              <th class="px-3 py-3">Viaje</th>
              <th class="px-3 py-3">Unidad</th>
              <th class="px-3 py-3">Chofer</th>
              <th class="px-3 py-3">Recorrido</th>
              <th class="px-3 py-3 text-right">Facturación</th>
              <th class="px-3 py-3 text-right">Costo operativo</th>
              <th class="px-3 py-3 text-right">Margen</th>
              <th class="px-3 py-3 text-right">Margen %</th>
              <th class="px-3 py-3 text-right">Km</th>
              <th class="px-3 py-3">Calidad</th>
              <th class="px-3 py-3 text-right">Detalle</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="trip in trips" :key="trip.id" class="hover:bg-surface-subtle">
              <td class="whitespace-nowrap px-3 py-3">
                <span class="font-semibold text-ink">#{{ trip.numero }}</span>
                <span class="block text-xs text-ink-muted">{{ date(trip.fecha_cierre) }}</span>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-ink-muted">{{ trip.tractor ?? 'Sin tractor' }}</td>
              <td class="px-3 py-3 text-ink-muted">{{ trip.driver }}</td>
              <td class="px-3 py-3 text-ink-muted">
                <span class="block max-w-[18rem] truncate" :title="trip.route">{{ trip.route }}</span>
                <span class="block text-xs">{{ trip.customer }}</span>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink">{{ trip.has_result ? money(trip.revenue) : 'Sin datos' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink">{{ trip.has_result ? money(trip.operating_cost) : 'Sin datos' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right font-semibold tabular-nums" :class="marginTone(trip.margin)">{{ trip.has_result ? money(trip.margin) : 'Sin datos' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right font-semibold tabular-nums" :class="marginTone(trip.margin)">{{ trip.has_result ? pct(trip.margin_pct) : 'Sin datos' }}</td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-ink-muted">{{ trip.km === null ? 'Sin datos' : number(trip.km) }}</td>
              <td class="px-3 py-3">
                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="qualityTone[trip.quality] ?? 'bg-surface-muted text-ink-muted'">{{ trip.quality_label }}</span>
                <span v-if="trip.alerts.includes('combustible_sin_precio')" class="mt-1 block text-xs text-warning-strong">Combustible sin precio</span>
                <span v-if="trip.alerts.includes('sin_km')" class="mt-1 block text-xs text-ink-muted">Sin km confiable</span>
              </td>
              <td class="whitespace-nowrap px-3 py-3 text-right"><a :href="trip.url" class="font-semibold text-primary hover:text-primary-hover">Ver viaje</a></td>
            </tr>
          </tbody>
        </table>
      </div>
      <nav v-if="pagination.pages > 1" aria-label="Paginación del resultado de viajes" class="flex flex-wrap items-center justify-between gap-3 border-t border-border-subtle px-5 py-4">
        <p class="text-xs text-ink-muted">Página {{ pagination.page }} de {{ pagination.pages }} · {{ number(pagination.total) }} viajes</p>
        <div class="flex gap-2">
          <a :href="pageUrl(pagination.page - 1)" :class="[secondaryButton, pagination.page <= 1 ? 'pointer-events-none opacity-50' : '']">Anterior</a>
          <a :href="pageUrl(pagination.page + 1)" :class="[secondaryButton, pagination.page >= pagination.pages ? 'pointer-events-none opacity-50' : '']">Siguiente</a>
        </div>
      </nav>
    </section>

    <section v-if="hasTrips && monthly.length" class="mt-6 overflow-hidden rounded-card bg-surface-raised shadow-card" aria-labelledby="trips-monthly">
      <div class="border-b border-border px-5 py-4 sm:px-6">
        <h2 id="trips-monthly" class="text-lg font-bold text-ink">Evolución mensual</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="ui-table w-full min-w-[42rem] text-left text-sm">
          <thead class="bg-surface-muted text-xs font-semibold uppercase tracking-wide text-ink-muted">
            <tr>
              <th class="px-4 py-3">Mes</th>
              <th class="px-4 py-3 text-right">Viajes</th>
              <th class="px-4 py-3 text-right">Facturación</th>
              <th class="px-4 py-3 text-right">Costo</th>
              <th class="px-4 py-3 text-right">Margen</th>
              <th class="px-4 py-3 text-right">Margen %</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in monthly" :key="row.key">
              <td class="whitespace-nowrap px-4 py-3 font-semibold text-ink">{{ monthLabel(row.key) }}</td>
              <td class="px-4 py-3 text-right tabular-nums text-ink-muted">{{ number(row.trips) }}<span class="block text-xs">{{ number(row.trips_with_result) }} con resultado</span></td>
              <td class="px-4 py-3 text-right tabular-nums text-ink">{{ money(row.revenue) }}</td>
              <td class="px-4 py-3 text-right tabular-nums text-ink">{{ money(row.operating_cost) }}</td>
              <td class="px-4 py-3 text-right font-semibold tabular-nums" :class="marginTone(row.margin)">{{ money(row.margin) }}</td>
              <td class="px-4 py-3 text-right font-semibold tabular-nums" :class="marginTone(row.margin)">{{ pct(row.margin_pct) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="hasTrips && groupTables.length" class="mt-6 grid gap-4 lg:grid-cols-2" aria-label="Cortes del resultado">
      <article v-for="table in groupTables" :key="table.key" class="overflow-hidden rounded-card bg-surface-raised shadow-card">
        <div class="border-b border-border px-5 py-4">
          <h2 class="text-base font-bold text-ink">{{ table.title }}</h2>
        </div>
        <div class="overflow-x-auto">
          <table class="ui-table w-full min-w-[28rem] text-left text-sm">
            <thead class="bg-surface-muted text-xs font-semibold uppercase tracking-wide text-ink-muted">
              <tr>
                <th class="px-4 py-3">Grupo</th>
                <th class="px-4 py-3 text-right">Viajes</th>
                <th class="px-4 py-3 text-right">Facturación</th>
                <th class="px-4 py-3 text-right">Margen</th>
                <th class="px-4 py-3 text-right">Margen %</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="row in table.rows" :key="row.key">
                <td class="px-4 py-3 font-semibold text-ink">{{ row.label }}</td>
                <td class="px-4 py-3 text-right tabular-nums text-ink-muted">{{ number(row.trips) }}<span class="block text-xs">{{ number(row.trips_with_result) }} con resultado</span></td>
                <td class="px-4 py-3 text-right tabular-nums text-ink">{{ money(row.revenue) }}</td>
                <td class="px-4 py-3 text-right font-semibold tabular-nums" :class="marginTone(row.margin)">{{ money(row.margin) }}</td>
                <td class="px-4 py-3 text-right font-semibold tabular-nums" :class="marginTone(row.margin)">{{ pct(row.margin_pct) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </article>
    </section>

    <section v-if="!hasData" class="mt-6 rounded-card bg-surface-raised p-8 text-center shadow-card">
      <p class="text-lg font-bold text-ink">No hay viajes cerrados ni OT finalizadas en el período</p>
      <p class="mx-auto mt-1 max-w-2xl text-sm text-ink-muted">Período consultado: {{ periodLabel }}</p>
      <p class="mx-auto mt-2 max-w-2xl text-sm leading-6 text-ink-muted">
        Probá ampliar las fechas o quitar filtros. Entran los viajes operativos finalizados por fecha de cierre y las
        OT finalizadas por fecha de finalización.
      </p>
      <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
        <button type="button" :class="primaryButton" data-testid="change-period" @click="openFilters">Cambiar período</button>
        <a :href="links.index" :class="secondaryButton">Limpiar filtros</a>
      </div>
    </section>
  </div>
</template>
