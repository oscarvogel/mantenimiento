<script setup>
/**
 * Facturación al cliente de los tramos del viaje.
 *
 * Vive solo en «Resultado para la empresa». Qué tramo se puede facturar y por
 * qué no lo decide el servidor; acá se eligen tramos de un mismo cliente y se
 * abre el formulario de emisión prellenado.
 */
import { computed, reactive } from 'vue'
import PanelCard from './PanelCard.vue'
import { primaryButton } from '../helpers.js'
import {
  billingStateLabel,
  billingStateTone,
  comprobanteUrl,
  facturaDeViajeUrl,
  puedeSeleccionarAhora,
  puedeSeleccionarTramo,
} from '../facturacionViaje.js'

const props = defineProps({
  tripId: { type: Number, required: true },
  legs: { type: Array, default: () => [] },
  facturacion: { type: Object, default: null },
  billingCreate: { type: String, default: null },
  billingBase: { type: String, default: null },
})

const seleccion = reactive({})
const canInvoice = computed(() => Boolean(props.facturacion?.puede_emitir && props.billingCreate))
const seleccionados = computed(() => props.legs.filter((leg) => seleccion[leg.id]))
const puedeSeleccionarLeg = (leg) => puedeSeleccionarAhora(leg, seleccionados.value)
const facturarUrl = (tramos) => {
  const volver = encodeURIComponent(`/viajes/operativos/${props.tripId}/resultado-empresa`)
  return `${facturaDeViajeUrl(props.billingCreate, props.tripId, tramos.map((leg) => leg.id))}&volver=${volver}`
}

// Sin nada elegido se ofrecen los tramos del primer cliente facturable: un
// comprobante es de un solo cliente.
const sugeridos = computed(() => {
  const primero = props.legs.find(puedeSeleccionarTramo)
  if (!primero) return []
  const conCliente = (primero.cliente_facturacion_id ?? primero.cliente_id ?? '') !== ''
  return conCliente ? props.legs.filter((leg) => puedeSeleccionarAhora(leg, [primero])) : [primero]
})
const accion = computed(() => {
  if (!canInvoice.value) return null
  if (seleccionados.value.length) {
    return { label: `Facturar seleccionados (${seleccionados.value.length})`, url: facturarUrl(seleccionados.value) }
  }
  if (!sugeridos.value.length) return null
  return {
    label: sugeridos.value.length > 1 ? `Facturar ${sugeridos.value.length} tramos` : `Facturar tramo ${sugeridos.value[0].orden}`,
    url: facturarUrl(sugeridos.value),
  }
})
</script>

<template>
  <PanelCard title="Facturación al cliente" class="mb-5">
    <template #header-actions>
      <span v-if="facturacion" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="billingStateTone(facturacion.estado)" data-testid="billing-state">
        {{ facturacion.estado_label || billingStateLabel(facturacion.estado) }}
      </span>
    </template>
    <p v-if="!facturacion" class="text-sm text-ink-muted" data-testid="billing-unavailable">No se pudo consultar el estado de facturación.</p>
    <p v-else-if="legs.length === 0" class="text-sm text-ink-muted">El viaje no tiene tramos para facturar.</p>
    <template v-else>
      <p v-if="canInvoice" class="mb-3 text-xs text-ink-muted">Elegí tramos cerrados del mismo cliente para emitir una factura con un renglón por tramo.</p>
      <p v-else class="mb-3 text-xs text-ink-muted" data-testid="billing-readonly">Podés ver la facturación del viaje, pero no tenés permiso para emitir comprobantes de venta.</p>
      <ul class="divide-y divide-border-subtle rounded-xl border border-border-subtle">
        <li v-for="leg in legs" :key="leg.id" class="flex flex-wrap items-start gap-3 px-3 py-3 text-sm" :data-testid="`billing-leg-${leg.id}`">
          <input
            v-if="canInvoice && puedeSeleccionarTramo(leg)"
            v-model="seleccion[leg.id]"
            type="checkbox"
            class="mt-1 size-4 rounded border-border text-primary"
            :disabled="!puedeSeleccionarLeg(leg)"
            :aria-label="`Elegir tramo ${leg.orden} para facturar`"
            :data-testid="`billing-select-${leg.id}`"
          />
          <div class="min-w-0 flex-1">
            <p class="font-semibold text-ink">Tramo {{ leg.orden }} · {{ leg.origen }} → {{ leg.destino }}</p>
            <p class="mt-0.5 text-xs text-ink-muted">{{ leg.cliente ?? 'Sin cliente' }}</p>
          </div>
          <div class="text-xs sm:text-right">
            <template v-if="leg.facturacion?.comprobante_id">
              <span class="block font-semibold" :class="leg.facturacion.estado === 'AUTORIZADO' ? 'text-success-strong' : 'text-info-strong'">{{ leg.facturacion.estado === 'AUTORIZADO' ? 'Facturado' : 'En proceso' }}</span>
              <component
                :is="billingBase ? 'a' : 'span'"
                :href="billingBase ? comprobanteUrl(billingBase, leg.facturacion.comprobante_id) : undefined"
                class="font-semibold"
                :class="billingBase ? 'text-primary hover:text-primary-hover' : 'text-ink'"
                :data-testid="`billing-invoice-${leg.id}`"
              >{{ leg.facturacion.numero_visible ? `Factura ${leg.facturacion.numero_visible}` : 'Emisión pendiente' }}</component>
              <span class="mt-0.5 block text-ink-muted">{{ leg.facturacion.cae ? `CAE ${leg.facturacion.cae}` : 'Pendiente de ARCA' }}</span>
            </template>
            <template v-else-if="leg.puede_facturar">
              <span class="inline-flex rounded-full bg-success-subtle px-2 py-0.5 font-semibold text-success-strong">Listo para facturar</span>
              <a v-if="canInvoice" :href="facturarUrl([leg])" class="mt-1 block font-semibold text-primary hover:text-primary-hover" :data-testid="`billing-create-${leg.id}`">Facturar este tramo</a>
            </template>
            <span v-else class="text-ink-muted">{{ leg.motivo_bloqueo || 'No facturable' }}</span>
          </div>
        </li>
      </ul>
      <div v-if="accion" class="mt-3 flex justify-end">
        <a :href="accion.url" :class="primaryButton" data-testid="billing-create">{{ accion.label }}</a>
      </div>
    </template>
  </PanelCard>
</template>
