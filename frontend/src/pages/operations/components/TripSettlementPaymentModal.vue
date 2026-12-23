<script setup>
/**
 * Marcar o revertir el pago de la liquidación del chofer.
 *
 * El importe no se edita: es el total arreglado que calculó el servidor
 * (comisión + haberes + gastos del chofer − anticipos − caja). Acá solo se
 * registra cuándo y cómo se pagó, o el motivo de la reversión.
 */
import { computed, ref } from 'vue'
import XMarkIcon from '@heroicons/vue/24/outline/XMarkIcon'
import CsrfInput from './CsrfInput.vue'
import FormField from './FormField.vue'
import { dangerButton, fieldClass, primaryButton, secondaryButton, today } from '../helpers.js'

const props = defineProps({
  mode: { type: String, required: true },
  data: { type: Object, required: true },
  csrf: { type: Object, required: true },
  settlement: { type: Object, default: null },
  payment: { type: Object, default: null },
  // Ruta interna a la que volver después de confirmar (panel de cierre del viaje).
  returnTo: { type: String, default: '' },
})
const emit = defineEmits(['close'])

const reason = ref('')
const paying = computed(() => props.mode === 'pay')
const action = computed(() => (paying.value ? props.data.links?.markSettlementPaid : props.data.links?.voidSettlementPayment))
const driver = computed(() => props.settlement?.driver ?? 'Sin dato')
const total = computed(() => Number(props.settlement?.total_ars ?? 0))
const money = (value) => new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS', minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value ?? 0))
const methods = computed(() => props.data.options?.paymentMethods ?? [])
</script>

<template>
  <Teleport to="body">
    <div
      class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/55 p-3 backdrop-blur-[1px] sm:p-5"
      data-testid="trip-settlement-payment-modal"
      @click.self="emit('close')"
      @keydown.esc="emit('close')"
    >
      <section
        class="flex max-h-[calc(100vh-1.5rem)] w-full max-w-xl flex-col overflow-hidden rounded-2xl border border-border bg-surface-raised shadow-2xl"
        role="dialog"
        aria-modal="true"
        aria-labelledby="trip-settlement-payment-title"
      >
        <header class="flex items-start justify-between gap-4 border-b border-border-subtle px-5 py-4">
          <div>
            <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">Liquidación del chofer</p>
            <h2 id="trip-settlement-payment-title" class="mt-1 text-xl font-bold text-ink">
              {{ paying ? 'Marcar como pagada' : 'Revertir el pago' }}
            </h2>
            <p class="mt-1 text-sm text-ink-muted">
              {{ paying
                ? `Se registra que la liquidación de ${driver} ya se pagó. El importe sale del saldo calculado y no se puede editar.`
                : 'El pago dejará de contar como pagado, pero el registro y su motivo se conservan en el historial.' }}
            </p>
          </div>
          <button type="button" :class="secondaryButton" aria-label="Cerrar" @click="emit('close')">
            <XMarkIcon class="size-5" aria-hidden="true" />
          </button>
        </header>

        <div class="overflow-y-auto px-5 py-5">
          <template v-if="paying">
            <div class="mb-4 rounded-xl border border-primary/20 bg-primary-subtle px-4 py-3" data-testid="settlement-payment-total">
              <p class="text-xs font-semibold uppercase tracking-wide text-primary">Total a pagar</p>
              <p class="mt-1 text-2xl font-extrabold text-ink">{{ money(total) }}</p>
              <p class="mt-1 text-xs text-ink-muted">Comisión + haberes + gastos del chofer − anticipos − caja.</p>
            </div>

            <form method="post" :action="action" class="grid gap-4">
              <CsrfInput :csrf="csrf" />
              <input v-if="returnTo" type="hidden" name="volver" :value="returnTo" />
              <FormField label="Fecha de pago" for-id="settlement-payment-date">
                <input id="settlement-payment-date" type="date" name="fecha_pago" :value="today()" required :class="fieldClass" />
              </FormField>
              <FormField label="Medio de pago" for-id="settlement-payment-method" hint="Opcional. Sirve para el comprobante.">
                <select id="settlement-payment-method" name="medio_pago_id" :class="fieldClass">
                  <option value="">Sin especificar</option>
                  <option v-for="method in methods" :key="method.id" :value="method.id">{{ method.label }}</option>
                </select>
              </FormField>
              <FormField label="Comprobante" for-id="settlement-payment-receipt" hint="Número o referencia del recibo, si corresponde.">
                <input id="settlement-payment-receipt" type="text" name="comprobante" maxlength="80" :class="fieldClass" />
              </FormField>
              <FormField label="Observaciones" for-id="settlement-payment-notes">
                <textarea id="settlement-payment-notes" name="observaciones" rows="3" maxlength="500" :class="fieldClass"></textarea>
              </FormField>
              <p class="rounded-lg bg-info-subtle px-3 py-2 text-xs text-info-strong">
                Al confirmar, la liquidación queda pagada. Si después necesitás corregirla, se revierte con motivo.
              </p>
              <div class="flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4">
                <button type="button" :class="secondaryButton" @click="emit('close')">Cancelar</button>
                <button type="submit" :class="primaryButton" data-testid="confirm-settlement-payment">Confirmar pago</button>
              </div>
            </form>
          </template>

          <template v-else>
            <div class="mb-4 rounded-xl border border-warning/30 bg-warning-subtle px-4 py-3 text-sm text-warning-strong">
              <p class="font-bold">Pago registrado</p>
              <p class="mt-1">{{ money(payment?.total_ars) }} el {{ String(payment?.fecha_pago ?? '').slice(0, 10).split('-').reverse().join('/') }}<template v-if="payment?.pagado_por_nombre"> por {{ payment.pagado_por_nombre }}</template>.</p>
            </div>
            <form method="post" :action="action" class="grid gap-4">
              <CsrfInput :csrf="csrf" />
              <input v-if="returnTo" type="hidden" name="volver" :value="returnTo" />
              <FormField label="Motivo de la reversión" for-id="settlement-payment-reason" hint="Obligatorio. Queda en el historial del viaje.">
                <textarea id="settlement-payment-reason" v-model="reason" name="motivo_anulacion" rows="4" maxlength="500" required placeholder="Ej.: se marcó como pagada por error" :class="fieldClass"></textarea>
              </FormField>
              <div class="flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4">
                <button type="button" :class="secondaryButton" @click="emit('close')">Cancelar</button>
                <button type="submit" :class="dangerButton" data-testid="confirm-settlement-void">Revertir pago</button>
              </div>
            </form>
          </template>
        </div>
      </section>
    </div>
  </Teleport>
</template>
