<script setup>
import { primaryButton, secondaryButton } from '../../ui/buttons.js'
import * as format from '../../ui/format.js'
/**
 * Resultado del viaje para la empresa.
 *
 * La pantalla del viaje se usa para liquidar con el chofer y no muestra el
 * margen ni los costos de la empresa. Esos valores están acá: facturación,
 * costo operativo, costos asignados y sin asignar, margen e indicadores por km.
 * El flete de facturación de cada tramo también se carga desde acá, y es el
 * único lugar del viaje con el estado y los botones para facturar.
 */
import { computed, nextTick, ref } from 'vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import TripBillingPanel from './components/TripBillingPanel.vue'
import { fieldClass } from './helpers.js'
import { legAmountDisplay } from './legAmountDisplay.js'

const props = defineProps({ data: { type: Object, required: true } })

const trip = computed(() => props.data.trip ?? {})
const totals = computed(() => props.data.totals ?? {})
const legs = computed(() => props.data.legs ?? [])
const kpis = computed(() => props.data.kpis ?? {})
const draft = computed(() => Boolean(props.data.draft))

const money = (value) => format.formatMoney(value ?? 0, { currency: 'ARS', cents: true })
const moneyOrNoData = (value) => (value === null || value === undefined ? 'Sin datos suficientes' : money(value))
const number = (value, digits = 0) => (value === null || value === undefined ? 'Sin datos' : Number(value).toLocaleString('es-AR', { minimumFractionDigits: digits, maximumFractionDigits: digits }))
const marginTone = (value) => (value === null || value === undefined ? 'text-ink-muted' : (value < 0 ? 'text-danger-strong' : 'text-success-strong'))
const pct = (value) => (value === null || value === undefined ? 'Sin datos suficientes' : `${String(value).replace('.', ',')} %`)
const legInvoiceDisplay = (leg) => legAmountDisplay(leg, 'invoice')
const legLiquidationDisplay = (leg) => legAmountDisplay(leg, 'liquidation')

const csrf = computed(() => props.data.csrf ?? { name: 'csrf_test_name', hash: '' })
const currencies = computed(() => (props.data.options?.currencies?.length ? props.data.options.currencies : [{ code: 'ARS', label: 'Peso argentino' }]))
const canEditLegInvoice = (leg) => Boolean(props.data.canEditInvoice && props.data.links?.legsBase) && !leg.facturacion?.comprobante_id
const invoiceDialog = ref(null)
const invoiceDraft = ref(null)
const openInvoice = (leg) => {
  const currency = leg.moneda || 'ARS'
  invoiceDraft.value = {
    id: leg.id,
    title: `${leg.orden}. ${leg.origen} → ${leg.destino}`,
    isNew: leg.flete_facturacion === null || leg.flete_facturacion === undefined,
    amount: leg.flete_facturacion ?? '',
    currency,
    rate: currency === 'ARS' ? '1' : (leg.cotizacion ?? ''),
    reason: '',
  }
  nextTick(() => invoiceDialog.value?.showModal())
}
const setInvoiceCurrency = () => {
  const code = invoiceDraft.value.currency
  invoiceDraft.value.rate = code === 'ARS' ? '1' : String(currencies.value.find((currency) => currency.code === code)?.rate ?? '')
}

const missingNote = computed(() => {
  if (!totals.value.has_legs) return 'El viaje todavía no tiene tramos: no hay facturación ni margen para calcular.'
  const pending = totals.value.legs_without_amounts ?? []
  if (pending.length > 0) return `Faltan los fletes de facturación o de liquidación de los tramos ${pending.join(', ')}: el margen del viaje queda sin datos suficientes. El flete de facturación se carga acá con «Cargar flete», también con el viaje cerrado.`
  if (totals.value.commission_ars === null || totals.value.commission_ars === undefined) return 'Falta definir el chofer responsable o su porcentaje: sin comisión no se puede calcular el costo ni el margen.'
  return null
})

const costs = computed(() => [
  ['Combustible', money(totals.value.fuel_amount_ars)],
  ['Gastos', money(totals.value.expense_amount_ars)],
  ['Comisión del chofer', moneyOrNoData(totals.value.commission_ars)],
  ['Otros haberes', money(totals.value.other_earnings_ars)],
])

const indicators = computed(() => [
  ['Km recorridos', kpis.value.km === null || kpis.value.km === undefined ? 'Sin datos' : `${number(kpis.value.km)} km`],
  ['Toneladas', kpis.value.tons === null || kpis.value.tons === undefined ? 'Sin datos' : `${number(kpis.value.tons, 2)} t`],
  ['Facturación por km', moneyOrNoData(kpis.value.invoice_per_km)],
  ['Costo por km', moneyOrNoData(kpis.value.cost_per_km)],
  ['Combustible por km', moneyOrNoData(kpis.value.fuel_cost_per_km)],
  ['Margen por km', moneyOrNoData(kpis.value.margin_per_km)],
])
</script>

<template>
  <div>
    <PageHeading eyebrow="Viajes · Empresa" :title="`Resultado para la empresa · Viaje #${trip.numero ?? ''}`" description="Facturación, costos, comisión y margen del viaje. Es información interna: no forma parte de la liquidación del chofer." :back="{ href: data.links?.back ?? '/viajes/operativos', label: 'Volver al viaje' }">
      <template #actions>
        <a v-if="data.links?.summaryPdf" :href="data.links.summaryPdf" data-testid="company-result-summary-pdf" :class="secondaryButton">
          <ArrowDownTrayIcon class="size-4" aria-hidden="true" />{{ draft ? 'Resumen del viaje (borrador)' : 'Resumen del viaje (PDF)' }}
        </a>
      </template>
    </PageHeading>

    <p v-if="draft" data-testid="company-result-draft" class="mb-5 rounded-lg border border-warning/40 bg-warning-subtle px-4 py-3 text-sm font-semibold text-warning-strong">
      Viaje sin cerrar ({{ trip.estado_label }}): los importes pueden cambiar hasta el cierre.
    </p>
    <p v-if="missingNote" data-testid="company-result-missing" class="mb-5 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong">{{ missingNote }}</p>

    <section aria-label="Resultado del viaje" class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Facturación</p>
        <p class="mt-2 text-xl font-bold text-ink" data-testid="company-result-invoice">{{ moneyOrNoData(totals.invoice_ars) }}</p>
      </article>
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Costo operativo</p>
        <p class="mt-2 text-xl font-bold text-ink">{{ moneyOrNoData(totals.operating_cost_ars) }}</p>
        <p class="mt-1 text-xs text-ink-muted">combustible, gastos, comisión y otros haberes</p>
      </article>
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Margen del viaje</p>
        <p class="mt-2 text-xl font-bold" :class="marginTone(totals.margin_ars)" data-testid="company-result-margin">{{ moneyOrNoData(totals.margin_ars) }}</p>
        <p class="mt-1 text-xs text-ink-muted">{{ pct(totals.margin_pct) }}</p>
      </article>
    </section>

    <div class="mb-5 grid gap-5 lg:grid-cols-2">
      <PanelCard title="Costos del viaje">
        <dl class="space-y-2 text-sm">
          <div v-for="[label, value] in costs" :key="label" class="flex items-center justify-between gap-3"><dt class="text-ink-muted">{{ label }}</dt><dd class="font-semibold text-ink">{{ value }}</dd></div>
          <div class="flex items-center justify-between gap-3 border-t border-border-subtle pt-2"><dt class="text-ink-muted">Costos asignados a tramos</dt><dd class="font-semibold text-ink">{{ money(totals.assigned_costs_ars) }}</dd></div>
          <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Costos sin asignar</dt><dd class="font-semibold text-ink">{{ money(totals.unassigned_costs_ars) }}</dd></div>
        </dl>
        <p class="mt-3 text-xs text-ink-muted">Los costos sin asignar suman al margen del viaje, no al de un tramo. Los anticipos y adelantos del chofer no son costo del viaje.</p>
        <p v-if="Number(totals.fuel_without_price ?? 0) > 0" class="mt-2 text-xs text-warning-strong">{{ totals.fuel_without_price === 1 ? '1 carga' : `${totals.fuel_without_price} cargas` }} de combustible sin precio: el costo y el margen no las incluyen todavía.</p>
      </PanelCard>
      <PanelCard title="Indicadores">
        <dl class="grid gap-3 text-sm sm:grid-cols-2">
          <div v-for="[label, value] in indicators" :key="label"><dt class="text-xs font-semibold text-ink-muted">{{ label }}</dt><dd class="mt-0.5 font-semibold text-ink">{{ value }}</dd></div>
        </dl>
      </PanelCard>
    </div>

    <PanelCard title="Margen por tramo" :count="legs.length" class="mb-5" flush>
      <p v-if="legs.length === 0" class="p-5 text-sm text-ink-muted">Todavía no hay tramos cargados.</p>
      <div v-else class="overflow-x-auto">
        <table class="ui-table w-full min-w-[56rem] text-left text-sm" data-testid="company-result-legs">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">#</th>
              <th class="px-3 py-2">Recorrido</th>
              <th class="px-3 py-2 text-right">Flete facturación</th>
              <th class="px-3 py-2 text-right">Flete liquidación</th>
              <th class="px-3 py-2 text-right">Comisión</th>
              <th class="px-3 py-2 text-right">Costos asignados</th>
              <th class="px-3 py-2 text-right">Margen</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="leg in legs" :key="leg.id">
              <td class="px-3 py-2 text-ink-muted">{{ leg.orden }}</td>
              <td class="px-3 py-2"><p class="font-semibold text-ink">{{ leg.origen }} → {{ leg.destino }}</p><p v-if="leg.cliente" class="mt-0.5 text-xs text-ink-muted">{{ leg.cliente }}</p></td>
              <td class="px-3 py-2 text-right text-ink" data-testid="company-leg-invoice-cell">
                <span class="block" data-testid="company-leg-invoice-primary">{{ legInvoiceDisplay(leg).primary }}</span>
                <span v-if="legInvoiceDisplay(leg).secondary" class="block text-xs font-normal text-ink-muted" data-testid="company-leg-invoice-ars">{{ legInvoiceDisplay(leg).secondary }}</span>
                <button v-if="canEditLegInvoice(leg)" type="button" aria-haspopup="dialog" class="mt-1 text-xs font-semibold text-primary hover:text-primary-hover" :data-testid="`company-leg-invoice-edit-${leg.id}`" @click="openInvoice(leg)">{{ leg.flete_facturacion === null || leg.flete_facturacion === undefined ? 'Cargar flete' : 'Editar flete' }}</button>
              </td>
              <td class="px-3 py-2 text-right text-ink-muted" data-testid="company-leg-liquidation-cell">
                <span class="block" data-testid="company-leg-liquidation-primary">{{ legLiquidationDisplay(leg).primary }}</span>
                <span v-if="legLiquidationDisplay(leg).secondary" class="block text-xs font-normal text-ink-muted" data-testid="company-leg-liquidation-ars">{{ legLiquidationDisplay(leg).secondary }}</span>
                <span class="block text-xs font-normal text-ink-muted" data-testid="company-leg-basis-mode">{{ leg.modo_liquidacion_label || 'Monto acordado' }}</span>
              </td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ moneyOrNoData(leg.commission_ars) }}</td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ money(leg.assigned_costs_ars) }}</td>
              <td class="px-3 py-2 text-right font-semibold" :class="marginTone(leg.margin_ars)">{{ moneyOrNoData(leg.margin_ars) }}<span v-if="leg.margin_pct !== null && leg.margin_pct !== undefined" class="block text-xs font-normal text-ink-muted">{{ pct(leg.margin_pct) }}</span></td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelCard>

    <TripBillingPanel
      :trip-id="Number(trip.id)"
      :legs="legs"
      :facturacion="data.facturacion ?? null"
      :billing-create="data.links?.billingCreate ?? null"
      :billing-base="data.links?.billingBase ?? null"
    />

    <dialog v-if="data.canEditInvoice" ref="invoiceDialog" aria-labelledby="company-invoice-title" class="m-auto w-[min(32rem,calc(100vw-2rem))] max-h-[calc(100vh-2rem)] overflow-y-auto rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60" @close="invoiceDraft = null" @click.self="invoiceDialog?.close()">
      <form v-if="invoiceDraft" method="post" :action="`${data.links.legsBase}${invoiceDraft.id}/flete-facturacion`" class="p-5 sm:p-6" data-testid="company-invoice-form">
        <input type="hidden" :name="csrf.name" :value="csrf.hash" />
        <h2 id="company-invoice-title" class="text-lg font-bold text-ink">{{ invoiceDraft.isNew ? 'Cargar' : 'Editar' }} flete de facturación</h2>
        <p class="mt-1 text-sm text-ink-muted">{{ invoiceDraft.title }}. No cambia la liquidación del chofer.</p>
        <div class="mt-5 grid gap-4 sm:grid-cols-2">
          <label class="block sm:col-span-2">
            <span class="mb-1.5 block text-sm font-semibold text-ink">Flete de facturación ({{ invoiceDraft.currency }})</span>
            <input v-model="invoiceDraft.amount" type="number" name="flete_facturacion" min="0" step="0.01" required :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold text-ink">Moneda</span>
            <select v-model="invoiceDraft.currency" name="moneda" required :class="fieldClass" @change="setInvoiceCurrency">
              <option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option>
            </select>
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold text-ink">Cotización a ARS</span>
            <input v-model="invoiceDraft.rate" type="number" name="cotizacion" min="0.000001" step="0.000001" :required="invoiceDraft.currency !== 'ARS'" :disabled="invoiceDraft.currency === 'ARS'" :class="fieldClass" />
          </label>
          <label v-if="data.invoiceReasonRequired && !invoiceDraft.isNew" class="block sm:col-span-2">
            <span class="mb-1.5 block text-sm font-semibold text-ink">Motivo de la corrección</span>
            <input v-model="invoiceDraft.reason" type="text" name="motivo_correccion" minlength="5" maxlength="255" required :class="fieldClass" />
            <span class="mt-1.5 block text-xs text-ink-muted">El viaje está finalizado: el cambio queda auditado con este motivo.</span>
          </label>
        </div>
        <div class="mt-5 flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4">
          <button type="button" :class="secondaryButton" @click="invoiceDialog?.close()">Volver</button>
          <button type="submit" :class="primaryButton">Guardar flete</button>
        </div>
      </form>
    </dialog>
  </div>
</template>
