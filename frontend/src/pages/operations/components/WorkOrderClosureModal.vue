<script setup>
import * as uiLabels from '../../../ui/labels.js'
import BaseDialog from '../../../ui/BaseDialog.vue'
import ConceptPicker from './ConceptPicker.vue'
import { computed } from 'vue'
import CsrfInput from './CsrfInput.vue'
import FormField from './FormField.vue'
import UsageReadingInput from './UsageReadingInput.vue'
import { fieldClass, primaryButton, secondaryButton, today } from '../helpers.js'

const props = defineProps({
  order: { type: Object, required: true },
  csrf: { type: Object, required: true },
  formState: { type: Object, required: true },
  costConcepts: { type: Array, default: () => [] },
  useCostConcepts: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'update:formState'])

const taskResults = [
  { value: 'REALIZADA', label: 'Realizada' },
  { value: 'PENDIENTE', label: 'Pendiente / no realizada' },
  { value: 'NO_APLICA', label: 'No aplica' },
]
const isCorrective = computed(() => props.order.serviceName === 'OT correctiva')
const modalTitle = computed(() => `Cerrar ${props.order.number}`)
const closeAction = computed(() => isCorrective.value
  ? String(props.order.closeUrl).replace(/\/cerrar$/, '/cerrar-correctiva')
  : props.order.closeUrl)
const updateFormState = (value) => emit('update:formState', value)
const numericCost = (value) => {
  const normalized = String(value ?? '').trim().replace(',', '.')
  if (normalized === '') return 0
  const parsed = Number(normalized)
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : 0
}

// Conceptos de costo: llegan precargados del tipo de servicio y el operador confirma,
// ajusta o quita. El importe de cada línea es cantidad × importe unitario, redondeado
// una sola vez al centavo; el servidor recalcula el total y no acepta un importe propio.
if (!Array.isArray(props.formState.costos)) props.formState.costos = []
if (props.formState.costo_sin_monto_motivo === undefined) props.formState.costo_sin_monto_motivo = ''

const conceptById = (id) => props.costConcepts.find((concept) => String(concept.id) === String(id)) ?? null
const lineAmount = (line) => {
  const quantity = numericCost(line.cantidad)
  const unitPrice = numericCost(line.importe_unitario)
  return Math.round(quantity * unitPrice * 100) / 100
}
const lineEditable = (line) => {
  const concept = conceptById(line.concepto_id)
  return concept ? concept.editable !== false : true
}
const originLabel = (line) => {
  const concept = conceptById(line.concepto_id)
  if (!concept) return 'Importe informado'
  const samePrice = Number(String(line.importe_unitario ?? '').replace(',', '.')) === Number(concept.unitPrice)
  return samePrice ? 'Precio de lista' : 'Importe ajustado'
}
const hasCostLines = computed(() => (props.formState.costos ?? []).some((line) => String(line.concepto_id ?? '') !== ''))
const requiresReason = computed(() => props.useCostConcepts
  && !hasCostLines.value
  && numericCost(props.formState.costo_mano_obra) + numericCost(props.formState.costo_repuestos) + numericCost(props.formState.otros_costos) === 0)

const addCost = () => { props.formState.costos.push({ concepto_id: '', cantidad: '1', importe_unitario: '0' }) }
const removeCost = (index) => { props.formState.costos.splice(index, 1) }

const costTotal = computed(() => (props.useCostConcepts
  ? (props.formState.costos ?? []).reduce((total, line) => total + lineAmount(line), 0)
  : numericCost(props.formState.costo_mano_obra)
    + numericCost(props.formState.costo_repuestos)
    + numericCost(props.formState.otros_costos)))
const formattedCostTotal = computed(() => costTotal.value.toLocaleString('es-AR', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
}))
const newPart = () => ({ codigo: '', descripcion: '', cantidad: '1', precio_unitario: '0', marca: '', numero_serie_lote: '', comprobante: '', garantia_fecha: '', garantia_km: '', garantia_horas: '', observaciones: '' })
const addPart = () => {
  if (!Array.isArray(props.formState.repuestos)) props.formState.repuestos = []
  props.formState.repuestos.push(newPart())
}
const removePart = (index) => { props.formState.repuestos?.splice(index, 1) }
</script>

<template>
  <BaseDialog eyebrow="Cierre de orden" :title="modalTitle" :description="isCorrective ? 'Describí el trabajo realizado, informá la lectura del equipo y completá los importes del servicio.' : 'Marcá el resultado de cada tarea y dejá el detalle o motivo correspondiente.'" title-id="work-order-closure-title" close-label="Cerrar ventana de cierre" size="xl" data-testid="work-order-closure-modal" @close="emit('close')">

    <div class="overflow-y-auto px-5 py-5 sm:px-6">
      <form method="post" :action="closeAction" class="grid gap-5">
        <CsrfInput :csrf="csrf" />

        <fieldset v-if="!isCorrective" class="grid gap-3">
          <legend class="text-base font-bold text-ink">Tareas de la orden</legend>
          <p class="text-sm text-ink-muted">Completá las {{ order.tasks.length }} tarea{{ order.tasks.length === 1 ? '' : 's' }} antes de confirmar el cierre.</p>

          <article v-for="(task, index) in order.tasks" :key="task.id" class="rounded-2xl bg-surface-subtle p-4">
            <div class="flex items-start gap-3">
              <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary-subtle text-sm font-bold text-primary">{{ index + 1 }}</span>
              <div class="min-w-0 flex-1">
                <h3 class="font-bold text-ink">{{ task.description }}</h3>
                <p class="mt-1 text-xs text-ink-muted">Estado actual: {{ uiLabels.humanizeCode(task.status || 'PENDIENTE') }}</p>
              </div>
            </div>
            <div class="mt-4 grid gap-3 sm:grid-cols-[minmax(12rem,0.8fr)_minmax(0,1.2fr)]">
              <FormField :label="`Resultado de la tarea ${index + 1}`" :for-id="`order-${order.id}-task-${task.id}-result`">
                <select
                  :id="`order-${order.id}-task-${task.id}-result`"
                  v-model="formState.tasks[task.id].resultado"
                  :name="`trabajo_realizado[${task.id}][resultado]`"
                  required
                  :class="fieldClass"
                >
                  <option value="">Seleccionar...</option>
                  <option v-for="result in taskResults" :key="result.value" :value="result.value">{{ result.label }}</option>
                </select>
              </FormField>
              <FormField label="Detalle / motivo" :for-id="`order-${order.id}-task-${task.id}-detail`" hint="Mínimo 5 caracteres.">
                <textarea
                  :id="`order-${order.id}-task-${task.id}-detail`"
                  v-model="formState.tasks[task.id].detalle"
                  :name="`trabajo_realizado[${task.id}][detalle]`"
                  rows="2"
                  :minlength="['PENDIENTE', 'NO_APLICA'].includes(formState.tasks[task.id].resultado) ? 5 : undefined"
                  maxlength="1000"
                  :required="['PENDIENTE', 'NO_APLICA'].includes(formState.tasks[task.id].resultado)"
                  placeholder="Ej.: filtro reemplazado / sin repuesto disponible"
                  :class="fieldClass"
                ></textarea>
              </FormField>
            </div>
          </article>
        </fieldset>

        <fieldset v-else class="grid gap-3 rounded-2xl bg-surface-subtle p-4">
          <FormField label="Trabajo realizado" :for-id="`order-${order.id}-work-performed`" hint="Describí concretamente qué se reparó o reemplazó. Mínimo 5 caracteres.">
            <textarea
              :id="`order-${order.id}-work-performed`"
              v-model="formState.trabajo_realizado_correctivo"
              name="trabajo_realizado_correctivo"
              rows="5"
              minlength="5"
              maxlength="5000"
              required
              placeholder="Ej.: Se reemplazó manguera hidráulica de retorno, se repuso aceite y se verificaron pérdidas."
              :class="fieldClass"
            ></textarea>
          </FormField>
        </fieldset>

        <div class="grid gap-4 border-t border-border-subtle pt-4 sm:grid-cols-2">
          <FormField label="Fecha servicio" :for-id="`order-${order.id}-date`">
            <input :id="`order-${order.id}-date`" type="date" name="fecha_servicio" required :value="today()" :class="fieldClass" />
          </FormField>
          <div class="sm:col-span-2">
            <UsageReadingInput
              :model-value="formState"
              :equipment="order"
              :required="isCorrective"
              :names="{ kilometers: 'km_salida', hours: 'horas_salida' }"
              :labels="{ kilometers: 'Nueva lectura de kilometraje', hours: 'Nueva lectura de horómetro', current: 'Actual' }"
              :id-prefix="`order-${order.id}-reading`"
              @update:model-value="updateFormState"
            />
          </div>
        </div>

        <fieldset v-if="useCostConcepts" class="grid gap-4 rounded-2xl bg-surface-subtle p-4">
          <div>
            <legend class="text-base font-bold text-ink">Conceptos del servicio</legend>
            <p class="mt-1 text-sm text-ink-muted">Llegaron precargados los del tipo de servicio. Confirmá, ajustá el importe o quitá lo que no corresponda: el total se calcula solo.</p>
          </div>

          <div v-if="formState.costos?.length" class="grid gap-3">
            <article v-for="(line, index) in formState.costos" :key="index" class="grid gap-3 rounded-card bg-surface-raised p-3 sm:grid-cols-2 lg:grid-cols-4 shadow-card">
              <FormField label="Concepto *" :for-id="`order-${order.id}-cost-${index}-concept`" class="sm:col-span-2">
                <ConceptPicker
                  v-model="line.concepto_id"
                  :concepts="costConcepts"
                  :input-id="`order-${order.id}-cost-${index}-concept`"
                  :name="`costos[${index}][concepto_id]`"
                />
              </FormField>
              <FormField label="Cantidad" :for-id="`order-${order.id}-cost-${index}-quantity`">
                <input :id="`order-${order.id}-cost-${index}-quantity`" v-model="line.cantidad" type="number" min="0.001" step="0.001" :name="`costos[${index}][cantidad]`" :class="fieldClass" />
              </FormField>
              <FormField label="Importe unitario" :for-id="`order-${order.id}-cost-${index}-price`" :hint="lineEditable(line) ? '' : 'Este concepto no admite cambio de importe.'">
                <input :id="`order-${order.id}-cost-${index}-price`" v-model="line.importe_unitario" type="number" min="0" step="0.01" :name="`costos[${index}][importe_unitario]`" :disabled="!lineEditable(line)" :class="fieldClass" />
              </FormField>
              <div class="flex flex-wrap items-center justify-between gap-2 sm:col-span-2 lg:col-span-4">
                <p class="text-sm text-ink-muted">Importe: <strong class="text-ink">$ {{ lineAmount(line).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</strong> · {{ originLabel(line) }}</p>
                <button type="button" class="text-sm font-semibold text-danger-strong hover:text-danger" @click="removeCost(index)">Quitar concepto</button>
              </div>
            </article>
          </div>
          <p v-else class="text-sm text-ink-muted">Esta orden se cierra sin conceptos de costo.</p>

          <div class="flex flex-wrap items-center justify-between gap-3">
            <button type="button" :class="secondaryButton" @click="addCost">Agregar concepto</button>
            <div class="rounded-lg border border-primary/20 bg-primary-subtle px-4 py-3" data-testid="work-order-cost-total">
              <p class="text-xs font-bold uppercase tracking-wide text-primary">Total</p>
              <p class="mt-1 text-xl font-bold text-ink">$ {{ formattedCostTotal }}</p>
            </div>
          </div>

          <FormField v-if="requiresReason" label="Motivo por el que se cierra sin costo *" :for-id="`order-${order.id}-cost-reason`" hint="Mínimo 5 caracteres. Queda asentado en la orden.">
            <input :id="`order-${order.id}-cost-reason`" v-model="formState.costo_sin_monto_motivo" type="text" name="costo_sin_monto_motivo" minlength="5" maxlength="255" required :class="fieldClass" placeholder="Ej.: trabajo cubierto por garantía" />
          </FormField>
          <p class="text-xs text-ink-muted">El total definitivo se recalcula en el servidor a partir de los conceptos.</p>
        </fieldset>

        <fieldset v-else class="grid gap-4 rounded-2xl bg-surface-subtle p-4">
          <div>
            <legend class="text-base font-bold text-ink">Costos del servicio</legend>
            <p class="mt-1 text-sm text-ink-muted">Informá los montos del cierre. Si un concepto no tuvo costo, dejalo en 0.</p>
          </div>
          <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <FormField label="Mano de obra" :for-id="`order-${order.id}-labor-cost`">
              <input :id="`order-${order.id}-labor-cost`" v-model="formState.costo_mano_obra" type="number" name="costo_mano_obra" min="0" step="0.01" inputmode="decimal" placeholder="0,00" :class="fieldClass" />
            </FormField>
            <FormField label="Repuestos / insumos" :for-id="`order-${order.id}-parts-cost`">
              <input :id="`order-${order.id}-parts-cost`" v-model="formState.costo_repuestos" type="number" name="costo_repuestos" min="0" step="0.01" inputmode="decimal" placeholder="0,00" :class="fieldClass" />
            </FormField>
            <FormField label="Otros costos" :for-id="`order-${order.id}-other-costs`">
              <input :id="`order-${order.id}-other-costs`" v-model="formState.otros_costos" type="number" name="otros_costos" min="0" step="0.01" inputmode="decimal" placeholder="0,00" :class="fieldClass" />
            </FormField>
            <div class="rounded-lg border border-primary/20 bg-primary-subtle px-4 py-3" data-testid="work-order-cost-total">
              <p class="text-xs font-bold uppercase tracking-wide text-primary">Total</p>
              <p class="mt-1 text-xl font-bold text-ink">$ {{ formattedCostTotal }}</p>
            </div>
          </div>
          <p class="text-xs text-ink-muted">El total definitivo se recalcula en el servidor a partir de los tres importes.</p>
        </fieldset>

        <fieldset class="grid gap-4 rounded-2xl bg-surface-subtle p-4">
          <div class="flex flex-wrap items-start justify-between gap-3"><div><legend class="text-base font-bold text-ink">Repuestos e insumos</legend><p class="mt-1 text-sm text-ink-muted">Registrá lo colocado para conservar trazabilidad y, si corresponde, sus límites de garantía.</p></div><button type="button" :class="secondaryButton" @click="addPart">Agregar repuesto</button></div>
          <div v-if="formState.repuestos?.length" class="grid gap-3">
            <article v-for="(part, index) in formState.repuestos" :key="index" class="grid gap-3 rounded-card bg-surface-raised p-3 sm:grid-cols-2 lg:grid-cols-4 shadow-card">
              <FormField label="Descripción *" :for-id="`order-${order.id}-part-${index}-description`" class="sm:col-span-2"><input :id="`order-${order.id}-part-${index}-description`" v-model="part.descripcion" :name="`repuestos[${index}][descripcion]`" required maxlength="255" placeholder="Ej.: Filtro de aceite" :class="fieldClass" /></FormField>
              <FormField label="Código" :for-id="`order-${order.id}-part-${index}-code`"><input :id="`order-${order.id}-part-${index}-code`" v-model="part.codigo" :name="`repuestos[${index}][codigo]`" maxlength="100" :class="fieldClass" /></FormField>
              <FormField label="Cantidad" :for-id="`order-${order.id}-part-${index}-quantity`"><input :id="`order-${order.id}-part-${index}-quantity`" v-model="part.cantidad" :name="`repuestos[${index}][cantidad]`" type="number" min="0.001" step="0.001" required :class="fieldClass" /></FormField>
              <FormField label="Precio unitario" :for-id="`order-${order.id}-part-${index}-price`"><input :id="`order-${order.id}-part-${index}-price`" v-model="part.precio_unitario" :name="`repuestos[${index}][precio_unitario]`" type="number" min="0" step="0.01" :class="fieldClass" /></FormField>
              <FormField label="Marca" :for-id="`order-${order.id}-part-${index}-brand`"><input :id="`order-${order.id}-part-${index}-brand`" v-model="part.marca" :name="`repuestos[${index}][marca]`" maxlength="100" :class="fieldClass" /></FormField>
              <FormField label="Garantía hasta" :for-id="`order-${order.id}-part-${index}-warranty-date`"><input :id="`order-${order.id}-part-${index}-warranty-date`" v-model="part.garantia_fecha" :name="`repuestos[${index}][garantia_fecha]`" type="date" :class="fieldClass" /></FormField>
              <FormField label="Garantía en km" :for-id="`order-${order.id}-part-${index}-warranty-km`"><input :id="`order-${order.id}-part-${index}-warranty-km`" v-model="part.garantia_km" :name="`repuestos[${index}][garantia_km]`" type="number" min="0" :class="fieldClass" /></FormField>
              <div class="flex items-end justify-end sm:col-span-2 lg:col-span-4"><button type="button" class="text-sm font-semibold text-danger-strong hover:text-danger" @click="removePart(index)">Quitar repuesto</button></div>
            </article>
          </div>
          <p v-else class="text-sm text-ink-muted">No se registraron repuestos en esta orden.</p>
        </fieldset>

        <p class="rounded-lg bg-info-subtle px-3 py-2 text-xs text-info-strong">
          {{ isCorrective ? 'Al confirmar, la lectura es obligatoria y quedará registrada junto con el trabajo realizado y los costos.' : 'Al confirmar, se guardará el resultado de cada tarea, se actualizarán las lecturas, los costos informados y se recalculará el próximo mantenimiento.' }}
        </p>

        <div class="flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4">
          <button type="button" :class="secondaryButton" @click="emit('close')">Cancelar</button>
          <button type="submit" :class="primaryButton">Confirmar cierre de orden</button>
        </div>
      </form>
    </div>
  </BaseDialog>
</template>
