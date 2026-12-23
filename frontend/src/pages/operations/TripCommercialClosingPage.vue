<script setup>
import * as format from '../../ui/format.js'
/**
 * Control de cierre comercial (#530).
 *
 * Lista los tramos de viajes finalizados y en qué quedó su cobro. Cerrar el
 * viaje no genera deuda: el cargo en la cuenta corriente nace recién cuando
 * Administración formaliza el tramo por memo, factura o cierre interno, con la
 * cotización de ese momento. La estimación del viaje se muestra solo como
 * referencia.
 */
import { computed, nextTick, ref } from 'vue'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import FormalizeLegDialog from './components/FormalizeLegDialog.vue'
import { fieldClass, primaryButton, secondaryButton, dangerButton } from './helpers.js'
import { estimateLeg as estimate, money, rateText } from './cierreComercial.js'

const props = defineProps({ data: { type: Object, required: true } })

const csrf = computed(() => props.data.csrf ?? {})
const links = computed(() => props.data.links ?? {})
const rows = computed(() => props.data.rows ?? [])
const counts = computed(() => props.data.counts ?? {})
const status = computed(() => props.data.status ?? 'PENDIENTE')
const canFormalize = computed(() => Boolean(props.data.canFormalize))
const canOperateTrips = computed(() => Boolean(props.data.canOperateTrips))
const hasActions = computed(() => canFormalize.value || (status.value === 'SIN_CLIENTE' && canOperateTrips.value))
const currentRates = computed(() => props.data.currentRates ?? {})
const currencies = computed(() => props.data.currencies ?? ['ARS'])
const modalities = computed(() => props.data.modalities ?? [])
const invoiceTypes = computed(() => props.data.invoiceTypes ?? [])

const tabs = [
  { key: 'PENDIENTE', label: 'Pendientes' },
  { key: 'SIN_CLIENTE', label: 'Sin cliente' },
  { key: 'FORMALIZADO', label: 'Formalizados' },
  { key: 'NO_COBRABLE', label: 'No cobrables' },
]
const tabUrl = (key) => `${links.value.queue ?? ''}?estado=${key}`
const tabLabels = Object.fromEntries(tabs.map((tab) => [tab.key, tab.label]))

const fmtDate = (value) => format.formatDate(value)

// Formalizar: el diálogo se comparte con el panel de cierre del viaje.
const formalizeDialog = ref(null)
const openFormalize = (row) => formalizeDialog.value?.open(row)

// No cobrable, reabrir y anular comparten un diálogo con motivo.
const reasonDialog = ref(null)
const reasonAction = ref(null)
const openReason = (kind, row) => {
  const config = {
    'no-cobrable': { title: 'Marcar el tramo como no cobrable', help: 'El tramo se cierra sin generar deuda. Es distinto de "sin factura": si se cobra por memo o por cierre interno, formalizalo.', submit: 'Marcar no cobrable', url: `${links.value.legsBase}${row.tramo_id}/no-cobrable`, danger: true },
    reabrir: { title: 'Reabrir el tramo', help: 'El tramo vuelve a pendientes de formalizar. Queda registrado quién lo reabrió y por qué.', submit: 'Reabrir', url: `${links.value.legsBase}${row.tramo_id}/reabrir`, danger: false },
    anular: { title: 'Anular el cargo', help: 'Se agrega un contraasiento en la cuenta corriente y el tramo vuelve a pendientes. El cargo original queda visible como anulado.', submit: 'Anular cargo', url: `${links.value.chargesBase}${row.cargo?.id}/anular`, danger: true },
  }[kind]
  reasonAction.value = { ...config, row }
  nextTick(() => reasonDialog.value?.showModal())
}
</script>

<template>
  <div>
    <PageHeading eyebrow="Viajes · Cuenta corriente" title="Cierre comercial" description="Tramos de viajes finalizados y en qué quedó su cobro. Cerrar el viaje no genera deuda: el cargo nace al formalizar cada tramo." :back="{ href: links.accounts ?? '/clientes/cuenta-corriente', label: 'Ver cuenta corriente de clientes' }" />

    <nav class="mb-4 flex flex-wrap gap-2" aria-label="Estado comercial" data-testid="closing-tabs">
      <a v-for="tab in tabs" :key="tab.key" :href="tabUrl(tab.key)" :aria-current="status === tab.key ? 'page' : undefined" class="inline-flex min-h-10 items-center gap-2 rounded-lg border px-3 py-2 text-sm font-semibold" :class="status === tab.key ? 'border-primary bg-primary-subtle text-primary' : 'border-border bg-surface-raised text-ink hover:bg-surface-muted'">
        {{ tab.label }}<span class="rounded-full bg-surface-muted px-2 py-0.5 text-xs text-ink-muted">{{ counts[tab.key] ?? 0 }}</span>
      </a>
    </nav>

    <form method="get" :action="links.queue" class="mb-4 flex flex-wrap gap-2">
      <input type="hidden" name="estado" :value="status" />
      <input type="search" name="q" :value="data.search ?? ''" placeholder="Buscar cliente, origen, destino o N° de viaje" :class="[fieldClass, 'max-w-md']" />
      <button type="submit" :class="secondaryButton">Buscar</button>
    </form>

    <PanelCard :title="tabLabels[status] ?? 'Tramos'" :count="rows.length" flush>
      <p v-if="rows.length === 0" class="p-5 text-sm text-ink-muted" data-testid="closing-empty">No hay tramos en este estado.</p>
      <ul v-else class="divide-y divide-border-subtle sm:hidden" data-testid="closing-cards">
        <li v-for="row in rows" :key="row.tramo_id" class="space-y-2 px-4 py-3 text-sm" :data-testid="`closing-card-${row.tramo_id}`">
          <div class="flex items-start justify-between gap-3">
            <div>
              <a :href="`${links.tripsBase}/${row.viaje_id}`" class="font-semibold text-primary hover:underline">Viaje #{{ row.numero }} · Tramo {{ row.orden }}</a>
              <p class="text-ink">{{ row.origen }} → {{ row.destino }}</p>
              <p :class="row.cliente ? 'text-ink-muted' : 'text-ink-muted italic'">{{ row.cliente ?? 'Sin cliente' }} · regreso {{ fmtDate(row.fecha_regreso_real) }}</p>
            </div>
            <div class="whitespace-nowrap text-right">
              <template v-if="row.cargo">
                <p class="font-semibold text-ink">{{ money(row.cargo.importe_ars) }}</p>
                <p v-if="row.cargo.moneda !== 'ARS'" class="text-xs text-ink-muted">{{ money(row.cargo.importe, row.cargo.moneda) }} × {{ rateText(row.cargo.cotizacion) }}</p>
              </template>
              <p v-else class="text-xs text-ink-muted">{{ estimate(row) }}</p>
            </div>
          </div>
          <p v-if="row.cargo" class="text-xs text-ink-muted">{{ row.cargo.modalidad_label }} {{ row.cargo.documento_numero ?? '' }} · {{ fmtDate(row.cargo.documento_fecha) }}</p>
          <p v-else-if="row.motivo_no_cobrable" class="text-xs text-ink-muted">Motivo: {{ row.motivo_no_cobrable }}</p>
          <div v-if="hasActions" class="flex flex-wrap gap-2">
            <template v-if="status === 'PENDIENTE' && canFormalize">
              <button type="button" :class="primaryButton" @click="openFormalize(row)">{{ row.comprobante ? 'Formalizar con factura electrónica' : 'Formalizar' }}</button>
              <button type="button" :class="secondaryButton" @click="openReason('no-cobrable', row)">No cobrable</button>
            </template>
            <template v-else-if="status === 'SIN_CLIENTE'">
              <a v-if="canOperateTrips" :href="`${links.tripsBase}/${row.viaje_id}`" :class="secondaryButton">Cargar cliente en el viaje</a>
              <button v-if="canFormalize" type="button" :class="secondaryButton" @click="openReason('no-cobrable', row)">No cobrable</button>
            </template>
            <button v-else-if="status === 'FORMALIZADO' && canFormalize && row.cargo" type="button" :class="secondaryButton" @click="openReason('anular', row)">Anular</button>
            <button v-else-if="status === 'NO_COBRABLE' && canFormalize" type="button" :class="secondaryButton" @click="openReason('reabrir', row)">Reabrir</button>
          </div>
        </li>
      </ul>
      <div v-if="rows.length > 0" class="hidden overflow-x-auto sm:block">
        <table class="ui-table w-full min-w-[60rem] text-left text-sm" data-testid="closing-table">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">Viaje</th>
              <th class="px-3 py-2">Recorrido</th>
              <th class="px-3 py-2">Cliente</th>
              <th class="px-3 py-2">Regreso</th>
              <th class="px-3 py-2 text-right">{{ status === 'FORMALIZADO' ? 'Cargo en ARS' : 'Flete estimado' }}</th>
              <th class="px-3 py-2">{{ status === 'FORMALIZADO' ? 'Documento' : (status === 'NO_COBRABLE' ? 'Motivo' : '') }}</th>
              <th v-if="hasActions" class="px-3 py-2">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in rows" :key="row.tramo_id" :data-testid="`closing-row-${row.tramo_id}`">
              <td class="px-3 py-2"><a :href="`${links.tripsBase}/${row.viaje_id}`" class="font-semibold text-primary hover:underline">#{{ row.numero }}</a><span class="block text-xs text-ink-muted">Tramo {{ row.orden }}<template v-if="row.sucursal"> · {{ row.sucursal }}</template></span></td>
              <td class="px-3 py-2 text-ink">{{ row.origen }} → {{ row.destino }}</td>
              <td class="px-3 py-2" :class="row.cliente ? 'text-ink' : 'text-ink-muted'">{{ row.cliente ?? 'Sin cliente' }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ fmtDate(row.fecha_regreso_real) }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right">
                <template v-if="row.cargo">
                  <span class="font-semibold text-ink">{{ money(row.cargo.importe_ars) }}</span>
                  <span v-if="row.cargo.moneda !== 'ARS'" class="block text-xs text-ink-muted">{{ money(row.cargo.importe, row.cargo.moneda) }} × {{ rateText(row.cargo.cotizacion) }}</span>
                </template>
                <span v-else class="text-ink-muted">{{ estimate(row) }}</span>
              </td>
              <td class="px-3 py-2 text-ink-muted">
                <template v-if="row.cargo">{{ row.cargo.modalidad_label }}<span class="block text-xs">{{ row.cargo.documento_numero ?? '' }} · {{ fmtDate(row.cargo.documento_fecha) }}</span></template>
                <template v-else-if="row.motivo_no_cobrable">{{ row.motivo_no_cobrable }}</template>
              </td>
              <td v-if="hasActions" class="whitespace-nowrap px-3 py-2">
                <div class="flex gap-2">
                  <template v-if="status === 'PENDIENTE' && canFormalize">
                    <button type="button" :class="primaryButton" @click="openFormalize(row)">{{ row.comprobante ? 'Formalizar con factura electrónica' : 'Formalizar' }}</button>
                    <button type="button" :class="secondaryButton" @click="openReason('no-cobrable', row)">No cobrable</button>
                  </template>
                  <template v-else-if="status === 'SIN_CLIENTE'">
                    <a v-if="canOperateTrips" :href="`${links.tripsBase}/${row.viaje_id}`" :class="secondaryButton">Cargar cliente en el viaje</a>
                    <button v-if="canFormalize" type="button" :class="secondaryButton" @click="openReason('no-cobrable', row)">No cobrable</button>
                  </template>
                  <button v-else-if="status === 'FORMALIZADO' && canFormalize && row.cargo" type="button" :class="secondaryButton" @click="openReason('anular', row)">Anular</button>
                  <button v-else-if="status === 'NO_COBRABLE' && canFormalize" type="button" :class="secondaryButton" @click="openReason('reabrir', row)">Reabrir</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelCard>

    <FormalizeLegDialog
      v-if="canFormalize"
      ref="formalizeDialog"
      :csrf="csrf"
      :legs-base="links.legsBase"
      :return-to="data.returnTo"
      :modalities="modalities"
      :invoice-types="invoiceTypes"
      :currencies="currencies"
      :current-rates="currentRates"
    />

    <dialog v-if="canFormalize" ref="reasonDialog" aria-labelledby="reason-title" @click.self="reasonDialog?.close()" class="m-auto w-[min(36rem,calc(100vw-2rem))] rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60">
      <form v-if="reasonAction" method="post" :action="reasonAction.url" class="p-5 sm:p-6" data-testid="reason-form">
        <input type="hidden" :name="csrf.name" :value="csrf.hash" />
        <input type="hidden" name="volver" :value="data.returnTo" />
        <h2 id="reason-title" class="text-lg font-bold text-ink">{{ reasonAction.title }}</h2>
        <p class="mt-1 text-sm text-ink-muted">Viaje #{{ reasonAction.row.numero }} · Tramo {{ reasonAction.row.orden }} · {{ reasonAction.row.cliente ?? 'Sin cliente' }}</p>
        <p class="mt-3 text-sm text-ink-muted">{{ reasonAction.help }}</p>
        <label class="mt-3 block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Motivo</span>
          <textarea name="motivo" rows="3" minlength="5" maxlength="500" required :class="fieldClass"></textarea>
        </label>
        <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4">
          <button type="button" :class="secondaryButton" @click="reasonDialog?.close()">Volver</button>
          <button type="submit" :class="reasonAction.danger ? dangerButton : primaryButton">{{ reasonAction.submit }}</button>
        </div>
      </form>
    </dialog>
  </div>
</template>
