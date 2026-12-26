<script setup>
/**
 * Panel «Cierre del viaje».
 *
 * Se abre desde el listado de viajes operativos, en un viaje finalizado, para
 * resolver en el mismo lugar los pasos del cierre: facturar los tramos,
 * formalizar el cobro en la cuenta corriente del cliente y marcar pagada la
 * liquidación del chofer. El detalle del viaje sigue siendo la pantalla
 * completa; acá se muestra solo lo que hace falta para cerrar.
 */
import { computed, onMounted, reactive, ref } from 'vue'
import XMarkIcon from '@heroicons/vue/24/outline/XMarkIcon'
import { formatDate } from '../../../ui/format.js'
import { fieldClass, primaryButton, primaryButtonSm, secondaryButton, secondaryButtonSm } from '../helpers.js'
import {
  billingStateLabel,
  billingStateTone,
  comprobanteUrl,
  facturaDeViajeUrl,
  puedeSeleccionarAhora,
  puedeSeleccionarTramo,
} from '../facturacionViaje.js'
import { estimateLeg, money, rateText } from '../cierreComercial.js'
import CsrfInput from './CsrfInput.vue'
import FormalizeLegDialog from './FormalizeLegDialog.vue'
import TripSettlementPaymentModal from './TripSettlementPaymentModal.vue'

const props = defineProps({
  data: { type: Object, required: true },
  tripId: { type: Number, required: true },
  returnPath: { type: String, default: '' },
  detailHref: { type: String, default: '' },
})
const emit = defineEmits(['close'])

const loading = ref(true)
const error = ref('')
const summary = ref(null)
const formalizeDialog = ref(null)
const settlementDialog = ref(null)
const seleccion = reactive({})

const csrf = computed(() => props.data.csrf ?? {})
const links = computed(() => summary.value?.links ?? {})
const trip = computed(() => summary.value?.trip ?? {})
const legs = computed(() => summary.value?.legs ?? [])
const facturacion = computed(() => summary.value?.facturacion ?? null)
const cuenta = computed(() => summary.value?.cuentaCorriente ?? { visible: false })
const settlement = computed(() => summary.value?.settlement ?? {})
const canFormalize = computed(() => Boolean(cuenta.value.canFormalize))

// Facturación: mismas reglas que el detalle (un cliente por factura).
// Sin permiso económico el servidor no manda el flete de facturación.
const canViewInvoiceAmounts = computed(() => Boolean(summary.value?.canViewInvoiceAmounts))
const canInvoice = computed(() => Boolean(facturacion.value?.puede_emitir && links.value.billingCreate))
const tramosSeleccionados = computed(() => legs.value.filter((leg) => Boolean(seleccion[leg.id])))
const puedeSeleccionarLeg = (leg) => puedeSeleccionarAhora(leg, tramosSeleccionados.value)
const withReturn = (url) => {
  if (!props.returnPath) return url
  const separator = url.includes('?') ? '&' : '?'
  return `${url}${separator}volver=${encodeURIComponent(props.returnPath)}`
}
const facturarSeleccionadosUrl = computed(() => withReturn(facturaDeViajeUrl(
  links.value.billingCreate,
  props.tripId,
  tramosSeleccionados.value.map((leg) => leg.id),
)))
const facturarUnoUrl = (leg) => withReturn(facturaDeViajeUrl(links.value.billingCreate, props.tripId, [leg.id]))
const facturaLink = (leg) => comprobanteUrl(links.value.billingBase, leg.facturacion?.comprobante_id)
// Ancla la sección del detalle que resuelve un pendiente sin acción directa.
const detailWithSection = (section) => (props.detailHref ? `${props.detailHref}${section}` : '')

// La guía lleva directo a facturar: arranca por los tramos facturables del
// primer cliente (un cliente por comprobante, la misma regla que la tabla).
const tramosFacturables = computed(() => legs.value.filter((leg) => puedeSeleccionarTramo(leg)))
const facturaDirecta = computed(() => {
  if (!canInvoice.value) return null
  const lista = tramosFacturables.value
  if (lista.length === 0) return null
  const primero = lista[0]
  const clienteId = primero.cliente_facturacion_id ?? primero.cliente_id
  const tramos = (clienteId === null || clienteId === undefined || clienteId === '')
    ? [primero]
    : lista.filter((leg) => puedeSeleccionarAhora(leg, [primero]))
  return {
    tramos,
    url: withReturn(facturaDeViajeUrl(links.value.billingCreate, props.tripId, tramos.map((leg) => leg.id))),
  }
})
const tramoEnProceso = computed(() => legs.value.find(
  (leg) => leg.facturacion?.comprobante_id && leg.facturacion.estado !== 'AUTORIZADO',
) ?? null)

const moneyOrDash = (value) => (value === null || value === undefined ? '—' : money(value))

const routeLabel = computed(() => {
  if (legs.value.length === 0) return 'Sin recorrido'
  const first = legs.value[0]?.origen || 'Sin origen'
  const last = legs.value[legs.value.length - 1]?.destino || 'Sin destino'
  return `${first} → ${last}`
})

const settlementUnavailableReason = computed(() => {
  const current = settlement.value
  if (current.multiple_drivers) return 'La liquidación automática es para viajes con un solo chofer.'
  if (current.driver_percentage === null || current.driver_percentage === undefined) {
    return 'Falta el porcentaje de liquidación del chofer.'
  }
  const faltantes = current.legs_without_amounts ?? []
  if (faltantes.length > 0) {
    return `Faltan importes en ${faltantes.length === 1 ? 'el tramo' : 'los tramos'} ${faltantes.map((orden) => `#${orden}`).join(', ')}.`
  }
  return 'Todavía no se puede calcular la liquidación de este viaje.'
})

const openFormalize = (row) => formalizeDialog.value?.open(row)
const openSettlement = (mode) => { settlementDialog.value = mode }

const dayPart = (value) => String(value ?? '').trim().slice(0, 10)
const isMissingEndDate = (leg) => {
  const value = String(leg?.fecha_fin ?? '').trim()
  return value === '' || value.startsWith('0000-00-00')
}
const legsWithoutEndDate = computed(() => legs.value.filter(
  (leg) => !leg.facturacion?.comprobante_id && isMissingEndDate(leg),
))
const listOrders = (orders) => {
  if (orders.length <= 1) return orders.join('')
  return `${orders.slice(0, -1).join(', ')} y ${orders[orders.length - 1]}`
}
const missingEndDateText = computed(() => {
  const orders = legsWithoutEndDate.value.map((leg) => leg.orden)
  if (orders.length === 0) return ''
  return orders.length === 1
    ? `Falta la fecha de fin del tramo ${orders[0]}.`
    : `Falta la fecha de fin de los tramos ${listOrders(orders)}.`
})
const canCompleteLegEndDate = computed(() => Boolean(summary.value?.canCompleteLegEndDate))
const showsEndDateForm = (leg) => canCompleteLegEndDate.value
  && !leg.facturacion?.comprobante_id
  && isMissingEndDate(leg)
const legEndDateAction = (leg) => {
  const base = String(links.value.operationalLegsBase ?? `/viajes/operativos/${props.tripId}/tramos/`)
  const normalized = base.endsWith('/') ? base : `${base}/`
  return `${normalized}${leg.id}/fecha-fin`
}
const legEndDateMin = (leg) => dayPart(leg.fecha_inicio || trip.value.fecha_salida_real) || undefined
const legEndDateMax = () => dayPart(trip.value.fecha_regreso_real) || undefined

// Guía «Qué falta»: resume los pasos pendientes del cierre. Cada paso enlaza
// directo con la acción o la sección del sistema que permite resolverlo, con
// las mismas reglas y permisos que el resto del panel.
const pendientes = computed(() => {
  const current = summary.value
  if (!current) return []
  const items = []
  if (current.trip?.estado === 'FINALIZADO' && legsWithoutEndDate.value.length > 0) {
    items.push({ key: 'fecha-fin', text: missingEndDateText.value })
  }
  const estadoFact = current.facturacion?.estado
  if (['sin_facturar', 'parcial', 'en_proceso'].includes(estadoFact)) {
    const item = {
      key: 'facturacion',
      text: estadoFact === 'parcial'
        ? 'Faltan facturar tramos del viaje.'
        : (estadoFact === 'en_proceso'
          ? 'Hay comprobantes en proceso de autorización en ARCA.'
          : 'Falta facturar los tramos del viaje.'),
    }
    if (facturaDirecta.value) {
      item.action = {
        label: facturaDirecta.value.tramos.length > 1
          ? `Facturar ${facturaDirecta.value.tramos.length} tramos`
          : 'Facturar',
        href: facturaDirecta.value.url,
        testid: 'closing-pending-action-facturacion',
        tone: 'primary',
      }
    } else if (tramoEnProceso.value) {
      item.action = {
        label: 'Ver comprobante',
        href: facturaLink(tramoEnProceso.value),
        testid: 'closing-pending-action-facturacion',
        tone: 'secondary',
      }
    } else if (current.facturacion?.puede_emitir && (links.value.companyResult || props.detailHref)) {
      item.action = {
        label: 'Revisar los tramos',
        // El flete de facturación se carga en «Resultado para la empresa».
        href: links.value.companyResult || detailWithSection('#viaje-tramos'),
        testid: 'closing-pending-action-facturacion',
        tone: 'secondary',
      }
    }
    items.push(item)
  }
  if (current.cuentaCorriente?.visible) {
    const rows = (current.legs ?? []).map((leg) => leg.cuenta_corriente).filter(Boolean)
    if (rows.some((row) => row.estado_comercial === 'PENDIENTE')) {
      const item = { key: 'cc-pendiente', text: 'Falta formalizar tramos en la cuenta corriente del cliente.' }
      const row = rows.find((candidate) => candidate.estado_comercial === 'PENDIENTE' && candidate.puede_formalizar)
      if (canFormalize.value && row) {
        item.action = {
          label: 'Formalizar',
          testid: 'closing-pending-action-cc-pendiente',
          tone: 'primary',
          run: () => openFormalize(row),
        }
      }
      items.push(item)
    }
    if (rows.some((row) => row.estado_comercial === 'SIN_CLIENTE')) {
      const item = { key: 'cc-sin-cliente', text: 'Hay tramos sin cliente: cargá el cliente en el viaje para poder cobrarlos.' }
      if (current.cuentaCorriente?.canOperateTrips && props.detailHref) {
        item.action = {
          label: 'Cargar cliente',
          href: detailWithSection('#viaje-tramos'),
          testid: 'closing-pending-action-cc-sin-cliente',
          tone: 'secondary',
        }
      }
      items.push(item)
    }
  }
  const currentSettlement = current.settlement ?? {}
  // El pago al chofer puede quedar pendiente al cerrar: solo bloquea que
  // todavía no se pueda calcular la liquidación.
  if (!currentSettlement.paid && !currentSettlement.available) {
    const item = {
      key: 'liquidacion',
      text: 'La liquidación del chofer todavía no se puede calcular.',
    }
    if (props.detailHref) {
      item.action = {
        label: 'Revisar liquidación',
        href: detailWithSection('#viaje-liquidacion'),
        testid: 'closing-pending-action-liquidacion',
        tone: 'secondary',
      }
    }
    items.push(item)
  }
  return items
})

const load = async () => {
  loading.value = true
  error.value = ''
  try {
    const indexUrl = String(props.data.links?.index ?? '/viajes/operativos').replace(/\/$/, '')
    const response = await fetch(`${indexUrl}/${props.tripId}/cierre`, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    const payload = await response.json().catch(() => null)
    if (!response.ok) {
      throw new Error(payload?.message || 'No se pudo cargar el cierre del viaje.')
    }
    summary.value = payload
  } catch (exception) {
    error.value = exception?.message || 'No se pudo cargar el cierre del viaje.'
  } finally {
    loading.value = false
  }
}

onMounted(load)

const settlementModalData = computed(() => ({
  links: {
    markSettlementPaid: links.value.markSettlementPaid,
    voidSettlementPayment: links.value.voidSettlementPayment,
  },
  options: {
    paymentMethods: summary.value?.options?.paymentMethods ?? [],
  },
}))
</script>

<template>
  <div
    class="fixed inset-0 z-40 flex items-center justify-center bg-slate-950/55 p-3 backdrop-blur-[1px] sm:p-5"
    role="dialog"
    aria-modal="true"
    aria-labelledby="trip-closing-title"
    data-testid="trip-closing-panel"
    @click.self="emit('close')"
    @keydown.esc="emit('close')"
  >
    <section class="flex max-h-[calc(100vh-1.5rem)] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-border bg-surface-raised shadow-2xl">
      <header class="flex items-start justify-between gap-4 border-b border-border-subtle px-5 py-4">
        <div>
          <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">Viajes · Cierre</p>
          <h2 id="trip-closing-title" class="mt-1 flex flex-wrap items-center gap-2 text-xl font-bold text-ink">
            Cierre del viaje #{{ trip.numero ?? tripId }}
            <span v-if="trip.estado_label" class="inline-flex rounded-full bg-surface-muted px-2.5 py-1 text-xs font-semibold text-ink-muted">{{ trip.estado_label }}</span>
          </h2>
          <p v-if="summary" class="mt-1 text-sm text-ink-muted">
            {{ routeLabel }}
            <template v-if="trip.tractor"> · {{ trip.tractor }}</template>
            <template v-if="(trip.choferes ?? []).length > 0"> · {{ trip.choferes.join(' · ') }}</template>
          </p>
          <p class="mt-1 text-xs text-ink-muted">Resolvé acá los pasos de facturación, cuenta corriente y liquidación del chofer sin salir del listado.</p>
        </div>
        <button type="button" :class="secondaryButton" aria-label="Cerrar" data-testid="closing-close" @click="emit('close')">
          <XMarkIcon class="size-5" aria-hidden="true" />
        </button>
      </header>

      <div class="overflow-y-auto px-5 py-5">
        <p v-if="loading" class="py-8 text-center text-sm text-ink-muted" data-testid="closing-loading">Cargando el cierre del viaje…</p>

        <div v-else-if="error" class="rounded-xl border border-danger/40 bg-danger-subtle px-4 py-4 text-sm text-danger-strong" data-testid="closing-error">
          <p class="font-bold">{{ error }}</p>
          <button type="button" :class="[secondaryButton, 'mt-3']" data-testid="closing-retry" @click="load">Reintentar</button>
        </div>

        <template v-else-if="summary">
          <section
            class="mb-5 rounded-xl border px-4 py-3"
            :class="pendientes.length === 0 ? 'border-success/40 bg-success-subtle text-success-strong' : 'border-warning/40 bg-warning-subtle text-warning-strong'"
            data-testid="closing-pending-guide"
          >
            <p class="text-sm font-bold">{{ pendientes.length === 0 ? 'El viaje está cerrado' : 'Qué falta para cerrar el viaje' }}</p>
            <ul v-if="pendientes.length" class="mt-2 space-y-2 text-sm">
              <li
                v-for="item in pendientes"
                :key="item.key"
                class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2"
                :data-testid="`closing-pending-${item.key}`"
              >
                <span class="min-w-0 flex-1">{{ item.text }}</span>
                <a
                  v-if="item.action?.href"
                  :href="item.action.href"
                  :class="item.action.tone === 'primary' ? primaryButtonSm : secondaryButtonSm"
                  :data-testid="item.action.testid"
                >{{ item.action.label }}</a>
                <button
                  v-else-if="item.action"
                  type="button"
                  :class="item.action.tone === 'primary' ? primaryButtonSm : secondaryButtonSm"
                  :data-testid="item.action.testid"
                  @click="item.action.run"
                >{{ item.action.label }}</button>
              </li>
            </ul>
            <p
              v-else-if="settlement.available && !settlement.paid"
              class="mt-1 text-sm"
              data-testid="closing-settlement-note"
            >Queda pendiente el pago al chofer. Podés registrarlo cuando lo pagues.</p>
            <p v-else class="mt-1 text-sm">No quedan pasos pendientes: facturación, cuenta corriente y liquidación del chofer están resueltas.</p>
          </section>

          <section class="mb-5" data-testid="closing-billing">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
              <h3 class="text-base font-bold text-ink">1. Facturación de los tramos</h3>
              <span v-if="facturacion" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="billingStateTone(facturacion.estado)" data-testid="closing-billing-state">
                {{ facturacion.estado_label || billingStateLabel(facturacion.estado) }}
              </span>
            </div>
            <p v-if="!facturacion" class="rounded-lg border border-border bg-surface-muted px-3 py-2 text-xs text-ink-muted">No se pudo consultar el estado de facturación.</p>
            <template v-else>
              <p v-if="canInvoice" class="mb-3 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-xs text-info-strong">
                Elegí tramos cerrados del mismo cliente para emitir una factura con un renglón por tramo. Un tramo ya facturado no se vuelve a facturar.
              </p>
              <p v-else-if="!facturacion.puede_emitir" class="mb-3 rounded-lg border border-border bg-surface-muted px-3 py-2 text-xs text-ink-muted" data-testid="closing-billing-readonly">
                Podés ver la facturación del viaje, pero no tenés permiso para emitir comprobantes de venta.
              </p>
              <div v-if="legs.length === 0" class="text-sm text-ink-muted">El viaje no tiene tramos.</div>
              <div v-else class="overflow-x-auto rounded-xl border border-border-subtle">
                <table class="ui-table w-full min-w-[52rem] text-left text-sm" data-testid="closing-billing-table">
                  <thead class="text-xs font-semibold text-ink-subtle">
                    <tr>
                      <th class="px-3 py-2">#</th>
                      <th v-if="canInvoice" class="px-3 py-2 text-center">Facturar</th>
                      <th class="px-3 py-2">Recorrido</th>
                      <th class="px-3 py-2">Cliente</th>
                      <th v-if="canViewInvoiceAmounts" class="px-3 py-2 text-right">Flete facturación</th>
                      <th class="px-3 py-2">Estado</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-border-subtle">
                    <tr v-for="leg in legs" :key="leg.id" :data-testid="`closing-billing-leg-${leg.id}`">
                      <td class="px-3 py-2 text-ink-muted">{{ leg.orden }}</td>
                      <td v-if="canInvoice" class="px-3 py-2 text-center">
                        <input
                          v-if="puedeSeleccionarTramo(leg)"
                          v-model="seleccion[leg.id]"
                          type="checkbox"
                          class="size-4 rounded border-border text-primary"
                          :disabled="!puedeSeleccionarLeg(leg)"
                          :aria-label="`Facturar tramo ${leg.orden}`"
                          :data-testid="`closing-facturar-tramo-${leg.id}`"
                        />
                        <span v-else class="text-xs text-ink-muted">—</span>
                      </td>
                      <td class="px-3 py-2">
                        <p class="font-semibold text-ink">{{ leg.origen }} → {{ leg.destino }}</p>
                        <p v-if="leg.fecha_inicio || leg.fecha_fin" class="text-xs text-ink-muted">
                          {{ leg.fecha_inicio ? formatDate(leg.fecha_inicio) : 'sin inicio' }}<template v-if="leg.fecha_fin"> → {{ formatDate(leg.fecha_fin) }}</template>
                        </p>
                      </td>
                      <td class="px-3 py-2 text-ink-muted">{{ leg.cliente ?? 'Sin cliente' }}</td>
                      <td v-if="canViewInvoiceAmounts" class="px-3 py-2 text-right text-ink">{{ moneyOrDash(leg.flete_facturacion_ars) }}</td>
                      <td class="px-3 py-2 text-xs">
                        <form
                          v-if="showsEndDateForm(leg)"
                          method="post"
                          :action="legEndDateAction(leg)"
                          class="mb-2 space-y-1 rounded-lg border border-border-subtle bg-surface-subtle p-2"
                          :data-testid="`closing-end-date-form-${leg.id}`"
                        >
                          <CsrfInput :csrf="csrf" />
                          <input v-if="returnPath" type="hidden" name="volver" :value="returnPath" />
                          <label :for="`closing-end-date-${leg.id}`" class="block text-[11px] font-semibold text-ink-muted">Fecha de fin</label>
                          <input
                            :id="`closing-end-date-${leg.id}`"
                            type="date"
                            name="fecha_fin"
                            required
                            :min="legEndDateMin(leg)"
                            :max="legEndDateMax()"
                            :class="fieldClass"
                          />
                          <button type="submit" :class="primaryButtonSm">Guardar fecha</button>
                        </form>
                        <template v-if="leg.facturacion?.comprobante_id">
                          <span class="block font-semibold" :class="leg.facturacion.estado === 'AUTORIZADO' ? 'text-success-strong' : 'text-info-strong'">
                            {{ leg.facturacion.estado === 'AUTORIZADO' ? 'Facturado' : 'En proceso' }}
                          </span>
                          <a :href="facturaLink(leg)" class="font-semibold text-primary hover:text-primary-hover" :data-testid="`closing-factura-${leg.id}`">
                            {{ leg.facturacion.numero_visible ? `Factura ${leg.facturacion.numero_visible}` : 'Emisión pendiente' }}
                          </a>
                          <span v-if="leg.facturacion.cae" class="mt-0.5 block text-ink-muted">CAE {{ leg.facturacion.cae }}</span>
                          <span v-else class="mt-0.5 block text-ink-muted">Pendiente de ARCA</span>
                        </template>
                        <template v-else-if="leg.puede_facturar">
                          <span class="inline-flex rounded-full bg-success-subtle px-2 py-0.5 font-semibold text-success-strong">Listo para facturar</span>
                          <a v-if="canInvoice" :href="facturarUnoUrl(leg)" class="mt-1 block font-semibold text-primary hover:text-primary-hover" :data-testid="`closing-facturar-solo-${leg.id}`">Facturar</a>
                        </template>
                        <span v-else class="text-ink-muted">{{ leg.motivo_bloqueo || 'No facturable' }}</span>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <div v-if="canInvoice && tramosSeleccionados.length" class="mt-3 flex justify-end">
                <a :href="facturarSeleccionadosUrl" :class="primaryButton" data-testid="closing-facturar-seleccionados">
                  Facturar seleccionados ({{ tramosSeleccionados.length }})
                </a>
              </div>
            </template>
          </section>

          <section class="mb-5" data-testid="closing-account">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
              <h3 class="text-base font-bold text-ink">2. Cuenta corriente del cliente</h3>
              <span class="text-xs text-ink-muted">Formalizar registra la deuda en la cuenta corriente; facturar no la genera.</span>
            </div>
            <p v-if="!cuenta.visible" class="rounded-lg border border-border bg-surface-muted px-3 py-2 text-xs text-ink-muted" data-testid="closing-account-forbidden">
              No tenés permiso para consultar la cuenta corriente de clientes. Un usuario con permiso de cuenta corriente puede ver y formalizar el cobro de los tramos.
            </p>
            <p v-else-if="legs.length === 0" class="text-sm text-ink-muted">El viaje no tiene tramos.</p>
            <ul v-else class="divide-y divide-border-subtle rounded-xl border border-border-subtle">
              <li v-for="leg in legs" :key="leg.id" class="px-3 py-3 text-sm" :data-testid="`closing-account-leg-${leg.id}`">
                <p class="font-semibold text-ink">Tramo {{ leg.orden }} · {{ leg.origen }} → {{ leg.destino }}</p>
                <template v-if="leg.cuenta_corriente">
                  <p class="mt-0.5 text-xs text-ink-muted">
                    {{ leg.cuenta_corriente.cliente ?? 'Sin cliente' }} · estimación: {{ estimateLeg(leg.cuenta_corriente) }}
                  </p>
                  <div v-if="leg.cuenta_corriente.estado_comercial === 'PENDIENTE'" class="mt-2 flex flex-wrap items-center gap-2">
                    <span class="inline-flex rounded-full bg-warning-subtle px-2.5 py-1 text-xs font-semibold text-warning-strong">{{ leg.cuenta_corriente.estado_comercial_label }}</span>
                    <button
                      v-if="leg.cuenta_corriente.puede_formalizar"
                      type="button"
                      :class="primaryButton"
                      :data-testid="`closing-account-formalize-${leg.id}`"
                      @click="openFormalize(leg.cuenta_corriente)"
                    >
                      {{ leg.cuenta_corriente.comprobante ? 'Formalizar con factura electrónica' : 'Formalizar' }}
                    </button>
                    <span v-else class="text-xs text-ink-muted">No tenés permiso para formalizar cobros.</span>
                    <span v-if="leg.cuenta_corriente.comprobante" class="text-xs text-info-strong">
                      Factura electrónica {{ leg.cuenta_corriente.comprobante.numero_documento }} lista para usar.
                    </span>
                  </div>
                  <div v-else-if="leg.cuenta_corriente.estado_comercial === 'FORMALIZADO'" class="mt-2 text-xs text-ink-muted" data-testid="closing-account-formalized">
                    Formalizado: {{ leg.cuenta_corriente.cargo?.modalidad_label }} {{ leg.cuenta_corriente.cargo?.documento_numero ?? '' }} · {{ formatDate(leg.cuenta_corriente.cargo?.documento_fecha) }}
                    · <strong class="text-ink">{{ money(leg.cuenta_corriente.cargo?.importe_ars) }}</strong>
                    <span v-if="leg.cuenta_corriente.cargo && leg.cuenta_corriente.cargo.moneda !== 'ARS'">
                      ({{ money(leg.cuenta_corriente.cargo.importe, leg.cuenta_corriente.cargo.moneda) }} × {{ rateText(leg.cuenta_corriente.cargo.cotizacion) }})
                    </span>
                  </div>
                  <div v-else-if="leg.cuenta_corriente.estado_comercial === 'NO_COBRABLE'" class="mt-2 text-xs text-ink-muted" data-testid="closing-account-non-collectible">
                    No cobrable: {{ leg.cuenta_corriente.motivo_no_cobrable }}
                  </div>
                  <div v-else-if="leg.cuenta_corriente.estado_comercial === 'SIN_CLIENTE'" class="mt-2 flex flex-wrap items-center gap-2 text-xs text-ink-muted" data-testid="closing-account-no-client">
                    <span>El tramo no tiene cliente.</span>
                    <a v-if="cuenta.canOperateTrips && detailHref" :href="detailHref" :class="secondaryButton">Cargar cliente en el viaje</a>
                  </div>
                </template>
                <p v-else class="mt-1 text-xs text-ink-muted">No se pudo consultar el estado comercial de este tramo.</p>
              </li>
            </ul>
          </section>

          <section class="mb-2" data-testid="closing-settlement">
            <h3 class="mb-2 text-base font-bold text-ink">3. Liquidación del chofer</h3>
            <div v-if="settlement.paid" class="rounded-xl border border-success/40 bg-success-subtle px-4 py-3 text-sm text-success-strong" data-testid="closing-settlement-paid">
              <p class="font-bold">Liquidación pagada</p>
              <p class="mt-1">
                Se pagó {{ money(settlement.payment?.total_ars) }} el {{ formatDate(settlement.payment?.fecha_pago) }}<template v-if="settlement.payment?.pagado_por_nombre"> por {{ settlement.payment.pagado_por_nombre }}</template>.
                <template v-if="settlement.payment?.medio_pago"> Medio: {{ settlement.payment.medio_pago }}.</template>
                <template v-if="settlement.payment?.comprobante"> Comprobante: {{ settlement.payment.comprobante }}.</template>
              </p>
              <p v-if="settlement.payment?.observaciones" class="mt-1 text-xs">{{ settlement.payment.observaciones }}</p>
              <button v-if="settlement.canVoidSettlementPayment" type="button" :class="[secondaryButton, 'mt-3']" data-testid="closing-settlement-void" @click="openSettlement('void')">Revertir pago</button>
            </div>
            <div v-else-if="settlement.available" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border-subtle bg-surface-subtle px-4 py-3" data-testid="closing-settlement-pending">
              <div>
                <p class="text-sm text-ink">Chofer: <strong>{{ settlement.driver ?? 'Sin dato' }}</strong></p>
                <p class="mt-1 text-lg font-bold text-ink">{{ money(settlement.total_ars) }}</p>
                <p class="text-xs text-ink-muted">Comisión + haberes + gastos del chofer − anticipos − caja.</p>
              </div>
              <button v-if="settlement.canMarkSettlementPaid" type="button" :class="primaryButton" data-testid="closing-settlement-pay" @click="openSettlement('pay')">Marcar pagado</button>
              <p v-else class="text-xs text-ink-muted">No tenés permiso para marcar el pago de la liquidación.</p>
            </div>
            <p v-else class="rounded-xl border border-border bg-surface-muted px-4 py-3 text-sm text-ink-muted" data-testid="closing-settlement-unavailable">
              {{ settlementUnavailableReason }}
            </p>
          </section>
        </template>
      </div>

      <footer v-if="summary" class="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle px-5 py-3">
        <a v-if="detailHref" :href="detailHref" class="font-semibold text-primary hover:text-primary-hover" data-testid="closing-detail-link">Ver viaje completo</a>
        <span v-else></span>
        <button type="button" :class="secondaryButton" @click="emit('close')">Cerrar</button>
      </footer>
    </section>

    <FormalizeLegDialog
      v-if="canFormalize && summary"
      ref="formalizeDialog"
      :csrf="csrf"
      :legs-base="links.legsBase"
      :return-to="returnPath"
      :modalities="cuenta.modalities ?? []"
      :invoice-types="cuenta.invoiceTypes ?? []"
      :currencies="cuenta.currencies ?? ['ARS']"
      :current-rates="cuenta.currentRates ?? {}"
    />

    <TripSettlementPaymentModal
      v-if="settlementDialog && summary"
      :mode="settlementDialog"
      :data="settlementModalData"
      :csrf="csrf"
      :settlement="settlement"
      :payment="settlement.payment"
      :return-to="returnPath"
      @close="settlementDialog = null"
    />
  </div>
</template>
