<script setup>
/**
 * Formalizar el cobro de un tramo en la cuenta corriente del cliente.
 *
 * Lo usan la cola de cierre comercial y el panel «Cierre del viaje». Cuando el
 * tramo tiene una factura electrónica autorizada vinculada (#662), precarga la
 * modalidad «Factura emitida» y el importe proporcional sugerido.
 */
import { computed, nextTick, ref } from 'vue'
import { formatDate } from '../../../ui/format.js'
import { fieldClass, primaryButton, secondaryButton, today } from '../helpers.js'
import { estimateLeg, invoiceTypeLabel, money, signedMoney } from '../cierreComercial.js'

const props = defineProps({
  csrf: { type: Object, default: () => ({}) },
  legsBase: { type: String, required: true },
  returnTo: { type: String, default: '' },
  modalities: { type: Array, default: () => [] },
  invoiceTypes: { type: Array, default: () => [] },
  currencies: { type: Array, default: () => ['ARS'] },
  currentRates: { type: Object, default: () => ({}) },
})

const dialog = ref(null)
const selected = ref(null)
const sourceComprobanteId = ref(null)
const form = ref({})

const open = (row) => {
  selected.value = row
  const comprobante = row.comprobante ?? null
  if (comprobante) {
    sourceComprobanteId.value = comprobante.id
    form.value = {
      modalidad: 'FACTURA_EMITIDA',
      documento_fecha: comprobante.fecha,
      documento_tipo: comprobante.tipo,
      documento_numero: comprobante.numero_documento,
      importe: comprobante.importe_sugerido ?? comprobante.importe_total,
      moneda: comprobante.moneda,
      cotizacion: comprobante.moneda === 'ARS' ? '' : (comprobante.cotizacion ?? props.currentRates[comprobante.moneda] ?? ''),
      observaciones: '',
    }
  } else {
    sourceComprobanteId.value = null
    const currency = row.moneda ?? 'ARS'
    form.value = {
      modalidad: 'MEMO_AUTORIZADO',
      documento_fecha: today(),
      documento_numero: '',
      documento_tipo: 'FACTURA_A',
      importe: row.flete_estimado ?? '',
      moneda: currency,
      cotizacion: currency === 'ARS' ? '' : (props.currentRates[currency] ?? ''),
      observaciones: '',
    }
  }
  nextTick(() => dialog.value?.showModal())
}

defineExpose({ open })

const isPesos = computed(() => form.value.moneda === 'ARS')
const previewArs = computed(() => {
  const amount = Number(form.value.importe)
  const rate = isPesos.value ? 1 : Number(form.value.cotizacion)
  if (!(amount > 0) || !(rate > 0)) return null

  return Math.round(amount * rate * 100) / 100
})
const previewDifference = computed(() => {
  const estimated = selected.value?.flete_estimado_ars
  if (previewArs.value === null || estimated === null || estimated === undefined) return null

  return Math.round((previewArs.value - Number(estimated)) * 100) / 100
})
const onCurrencyChange = () => {
  form.value.cotizacion = isPesos.value ? '' : (props.currentRates[form.value.moneda] ?? '')
}
const documentHelp = computed(() => ({
  MEMO_AUTORIZADO: 'La deuda nace con el memo autorizado, a la cotización de su fecha. Si después se factura, la factura no vuelve a generar deuda.',
  FACTURA_EMITIDA: 'La deuda nace con la factura emitida, a la cotización de su fecha de emisión. Registrá la factura hecha en el sistema de facturación.',
  CIERRE_COMERCIAL_APROBADO: 'Para viajes cobrables sin memo ni factura. El sistema emite una liquidación interna no fiscal con número propio.',
}[form.value.modalidad] ?? ''))
</script>

<template>
  <dialog ref="dialog" aria-labelledby="formalize-title" @click.self="dialog?.close()" class="m-auto w-[min(48rem,calc(100vw-2rem))] max-h-[calc(100vh-2rem)] overflow-y-auto rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60">
    <form v-if="selected" method="post" :action="`${props.legsBase}${selected.tramo_id}/formalizar`" class="p-5 sm:p-6" data-testid="formalize-form">
      <input type="hidden" :name="csrf.name" :value="csrf.hash" />
      <input type="hidden" name="volver" :value="props.returnTo" />
      <input v-if="sourceComprobanteId && form.modalidad === 'FACTURA_EMITIDA'" type="hidden" name="comprobante_id" :value="sourceComprobanteId" />
      <h2 id="formalize-title" class="text-lg font-bold text-ink">Formalizar el cobro · Viaje #{{ selected.numero }} · Tramo {{ selected.orden }}</h2>
      <p class="mt-1 text-sm text-ink-muted">{{ selected.cliente }} · {{ selected.origen }} → {{ selected.destino }} · Estimado del viaje: {{ estimateLeg(selected) }}</p>
      <p v-if="sourceComprobanteId && selected.comprobante && form.modalidad === 'FACTURA_EMITIDA'" class="mt-4 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong" data-testid="formalize-invoice-source">
        Factura electrónica autorizada: {{ invoiceTypeLabel(selected.comprobante.tipo) }} {{ selected.comprobante.numero_documento }} · {{ formatDate(selected.comprobante.fecha) }}
        <span v-if="selected.comprobante.importe_proporcional" class="mt-1 block text-xs">El importe sugerido es la parte proporcional del total de la factura según el neto facturado del tramo. Podés ajustarlo antes de confirmar.</span>
      </p>

      <div class="mt-4 grid gap-3 sm:grid-cols-2">
        <label class="block sm:col-span-2"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cómo se formaliza</span>
          <select v-model="form.modalidad" name="modalidad" :class="fieldClass" required>
            <option v-for="option in props.modalities" :key="option.value" :value="option.value">{{ option.label }}</option>
          </select>
          <span class="mt-1 block text-xs text-ink-muted">{{ documentHelp }}</span>
        </label>
        <label v-if="form.modalidad === 'FACTURA_EMITIDA'" class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Tipo de factura</span>
          <select v-model="form.documento_tipo" name="documento_tipo" :class="fieldClass" required>
            <option v-for="type in props.invoiceTypes" :key="type" :value="type">{{ invoiceTypeLabel(type) }}</option>
          </select>
        </label>
        <label v-if="form.modalidad !== 'CIERRE_COMERCIAL_APROBADO'" class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">{{ form.modalidad === 'FACTURA_EMITIDA' ? 'Punto de venta y número' : 'Número o referencia del memo' }}</span>
          <input v-model="form.documento_numero" type="text" name="documento_numero" maxlength="60" required :class="fieldClass" />
        </label>
        <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">{{ form.modalidad === 'FACTURA_EMITIDA' ? 'Fecha de emisión' : (form.modalidad === 'MEMO_AUTORIZADO' ? 'Fecha de autorización del memo' : 'Fecha de aprobación') }}</span>
          <input v-model="form.documento_fecha" type="date" name="documento_fecha" :max="today()" required :class="fieldClass" />
        </label>
        <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Importe del documento</span>
          <input v-model="form.importe" type="number" name="importe" min="0.01" step="0.01" required :class="fieldClass" />
        </label>
        <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda</span>
          <select v-model="form.moneda" name="moneda" :class="fieldClass" @change="onCurrencyChange">
            <option v-for="currency in props.currencies" :key="currency" :value="currency">{{ currency }}</option>
          </select>
        </label>
        <label v-if="!isPesos" class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización definitiva a ARS</span>
          <input v-model="form.cotizacion" type="number" name="cotizacion" min="0.000001" step="0.000001" required :class="fieldClass" />
          <span class="mt-1 block text-xs text-ink-muted">La de la fecha del documento. Queda congelada: si el {{ form.moneda }} cambia después, el cargo no se recalcula.</span>
        </label>
        <label class="block sm:col-span-2"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span>
          <input v-model="form.observaciones" type="text" name="observaciones" maxlength="500" :class="fieldClass" />
        </label>
      </div>

      <div class="mt-4 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong" data-testid="formalize-preview">
        <template v-if="previewArs !== null">
          Se registra un cargo de <strong>{{ money(previewArs) }}</strong> en la cuenta corriente de {{ selected.cliente }}.
          <span v-if="previewDifference !== null && previewDifference !== 0" class="block text-xs">Diferencia con la estimación del viaje: {{ signedMoney(previewDifference) }}.</span>
        </template>
        <template v-else>Completá el importe{{ isPesos ? '' : ' y la cotización' }} para ver el cargo en ARS.</template>
      </div>

      <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4">
        <button type="button" :class="secondaryButton" @click="dialog?.close()">Volver</button>
        <button type="submit" :class="primaryButton">Formalizar y registrar cargo</button>
      </div>
    </form>
  </dialog>
</template>
