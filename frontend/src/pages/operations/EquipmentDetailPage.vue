<script setup>
import * as uiLabels from '../../ui/labels.js'
import * as format from '../../ui/format.js'
import { ArrowDownTrayIcon, QrCodeIcon } from '@heroicons/vue/24/outline'
import { computed, ref } from 'vue'
import CsrfInput from './components/CsrfInput.vue'
import CountUp from '../../components/CountUp.vue'
import EmptyState from './components/EmptyState.vue'
import FormField from './components/FormField.vue'
import PageHeading from './components/PageHeading.vue'
import PaginationBar from './components/PaginationBar.vue'
import PanelCard from './components/PanelCard.vue'
import StatusBadge from './components/StatusBadge.vue'
import TelemetryBoard from './components/TelemetryBoard.vue'
import EquipmentThumbnail from './components/EquipmentThumbnail.vue'
import { equipmentDetailTabs } from './equipmentDetailTabs.js'
import { dangerButton, fieldClass, formatDateDmy, formatHours, formatKilometers, formatReadingOrigin, nowLocal, primaryButton, secondaryButton, today } from './helpers.js'

const editingExpiration = ref(null)
const closeExpirationModal = () => { editingExpiration.value = null }
const readingEvidence = ref(null)
const closeReadingEvidence = () => { readingEvidence.value = null }
const readingEvidenceLabel = (reading) => {
  if (!reading?.evidenceMethod) return 'Sin foto'
  if (reading.evidenceMethod === 'FOTO_IA_CONFIRMADA') return 'Foto · IA confirmada'
  if (reading.evidenceMethod === 'FOTO_IA_CORREGIDA') return 'Foto · IA corregida'
  if (reading.evidenceMethod === 'FOTO_MANUAL') return 'Foto · carga manual'
  if (reading.evidenceMethod === 'FOTO_EVIDENCIA_DUDOSA') return 'Foto · IA sin odómetro, revisar'
  return 'Foto'
}
const reviewReasons = [
  { value: 'FALSO_POSITIVO_IA', label: 'Falso positivo de la IA' },
  { value: 'LECTURA_CORREGIDA', label: 'Lectura corregida' },
  { value: 'REVISAR_MODELO', label: 'Revisar modelo de IA' },
  { value: 'OTRO', label: 'Otro motivo' },
]

const props = defineProps({ data: { type: Object, required: true } })

// Acciones de chofer: mismo tamaño para el primario y el danger outline.
// Se conserva el estilo danger existente y se igualan las dimensiones del primario.
const dangerButtonLarge = 'ui-interactive inline-flex min-h-11 items-center justify-center rounded-lg border border-danger/30 bg-surface-raised px-4 py-2.5 text-sm font-semibold text-danger-strong hover:bg-danger-subtle disabled:cursor-not-allowed disabled:opacity-50'
const unassignDetails = ref(null)
const unassignOpen = ref(false)
const toggleUnassign = () => {
  const details = unassignDetails.value
  if (!details) return
  details.open = !details.open
  unassignOpen.value = details.open
}
const syncUnassignOpen = () => {
  unassignOpen.value = Boolean(unassignDetails.value?.open)
}
const data = computed(() => {
  const readings = props.data.readings
  const workOrderHistory = props.data.workOrderHistory
  return {
    ...props.data,
    expirations: props.data.expirations ?? [],
    expirationTypes: props.data.expirationTypes ?? [],
    expirationRoutes: props.data.expirationRoutes ?? { create: '#' },
    readings: readings === null ? null : readings === undefined ? undefined : {
      ...readings,
      items: readings.items.map((reading) => ({
        ...reading,
        kilometersLabel: reading.kilometers === null ? '—' : formatKilometers(reading.kilometers),
        hoursLabel: reading.hours === null ? '—' : formatHours(reading.hours),
        origin: formatReadingOrigin(reading.origin),
        branchId: reading.branchName || 'actual',
      })),
    },
    workOrderHistory: !workOrderHistory ? null : {
      ...workOrderHistory,
      items: workOrderHistory.items.map((order) => ({
        ...order,
        readingLabel: [
          order.kilometers === null ? null : formatKilometers(order.kilometers),
          order.hours === null ? null : formatHours(order.hours),
        ].filter(Boolean).join(' · ') || 'Sin lectura histórica',
      })),
    },
  }
})

const tabs = computed(() => equipmentDetailTabs())
const initialQuery = new URLSearchParams(window.location.search)
const requestedTab = initialQuery.get('tab')
const activeTab = ref(
  tabs.value.some((tab) => tab.id === requestedTab)
    ? requestedTab
    : initialQuery.get('history_active') === '1' ? 'historial' : 'resumen',
)
const correctiveOrderUrl = computed(() => `${props.data.routes.maintenance}?ot_correctiva=1&equipo_id=${props.data.equipment.id}`)
const historyResetUrl = computed(() => `${window.location.pathname}?history_active=1#equipment-panel-historial`)
const formatKmValue = (value) => Number(value).toLocaleString('es-AR', { maximumFractionDigits: 0 })
const formatHoursValue = (value) => Number(value).toLocaleString('es-AR', { maximumFractionDigits: 1 })
const equipmentSummary = computed(() => {
  const equipment = data.value.equipment
  return [
    { label: 'Kilometraje actual', value: equipment.currentKm ?? 'Sin datos', suffix: ' km', formatter: formatKmValue, numeric: equipment.currentKm !== null && equipment.currentKm !== undefined },
    { label: 'Horómetro actual', value: equipment.currentHours ?? 'Sin datos', suffix: ' h', formatter: formatHoursValue, numeric: equipment.currentHours !== null && equipment.currentHours !== undefined },
    { label: 'Patente', value: equipment.plate || 'Sin informar', numeric: false },
    { label: 'Alta', value: equipment.startDate, numeric: false },
  ]
})
</script>

<template>
  <div>
    <PageHeading eyebrow="Ficha del equipo" :title="data.equipment.code" :description="`${data.equipment.typeName} · ${data.equipment.branchCode} · ${data.equipment.branchName}`" :back="{ label: 'Volver al listado', href: data.routes.index }">
      <template #meta><StatusBadge :status="data.equipment.status" /><p v-if="data.equipment.endDate" class="text-sm font-medium text-danger-strong">Baja: {{ format.formatDateTime(data.equipment.endDate) }}</p></template>
      <template #actions><div class="flex flex-wrap gap-2"><a v-if="data.equipment.status === 'ACTIVO'" :href="correctiveOrderUrl" :class="primaryButton">Nueva OT correctiva</a><a :href="data.routes.qr" target="_blank" rel="noopener" :class="secondaryButton"><QrCodeIcon class="mr-2 size-5" aria-hidden="true" />Ver QR</a><a v-if="data.can.edit" :href="data.routes.addPlansFromTemplate" :class="secondaryButton">Agregar planes desde plantilla</a><a :href="data.routes.maintenance" :class="secondaryButton">Circuito preventivo</a></div></template>
    </PageHeading>

    <nav class="mb-6" aria-label="Secciones de la ficha">
      <div class="ui-tabs" role="tablist" aria-label="Información del equipo">
        <button
          v-for="tab in tabs"
          :id="`equipment-tab-${tab.id}`"
          :key="tab.id"
          type="button"
          role="tab"
          :aria-selected="activeTab === tab.id"
          :aria-controls="`equipment-panel-${tab.id}`"
          class="border-b-2 px-4 py-3 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-primary"
          :class="activeTab === tab.id ? 'border-primary text-primary' : 'border-transparent text-ink-muted hover:border-border-strong hover:text-ink'"
          @click="activeTab = tab.id"
        >
          {{ tab.label }}
        </button>
      </div>
    </nav>

    <div id="equipment-panel-resumen" v-show="activeTab === 'resumen'" role="tabpanel" aria-labelledby="equipment-tab-resumen">

    <section aria-label="Resumen del equipo" class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
      <article v-for="metric in equipmentSummary" :key="metric.label" class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs text-ink-muted">{{ metric.label }}</p>
        <p class="mt-2 font-bold text-ink">
          <CountUp v-if="metric.numeric" :value="Number(metric.value)" :suffix="metric.suffix" :formatter="metric.formatter" />
          <template v-else>{{ metric.value }}</template>
        </p>
      </article>
    </section>

    <PanelCard title="Foto principal" class="mb-6">
      <div class="grid gap-6 md:grid-cols-[minmax(0,22rem)_1fr]">
        <EquipmentThumbnail :url="data.primaryPhoto?.thumbnailUrl" :code="data.equipment.code" :alt="`Foto principal de ${data.equipment.code}`" size="hero" />
        <div>
          <p class="text-sm leading-6 text-ink-muted">JPG, PNG o WEBP, hasta {{ data.maxPrimaryPhotoMb }} MB. La imagen se guarda en almacenamiento privado. Si GD no está disponible, las vistas usan el original de forma segura, sin afirmar que fue normalizado.</p>
          <p v-if="data.primaryPhoto" class="mt-2 text-sm font-semibold text-ink">{{ data.primaryPhoto.originalName }}</p>
          <form v-if="data.can.edit && data.equipment.status === 'ACTIVO'" method="post" enctype="multipart/form-data" :action="data.routes.uploadPrimaryPhoto" class="mt-4 grid gap-3">
            <CsrfInput :csrf="data.csrf" />
            <FormField :label="data.primaryPhoto ? 'Reemplazar foto' : 'Cargar foto'" for-id="detail-primary-photo"><input id="detail-primary-photo" type="file" name="foto" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required :class="fieldClass" /></FormField>
            <FormField label="Descripción opcional" for-id="detail-primary-photo-description"><input id="detail-primary-photo-description" name="descripcion" maxlength="1000" :class="fieldClass" /></FormField>
            <button type="submit" :class="`${primaryButton} justify-self-start`">{{ data.primaryPhoto ? 'Reemplazar foto' : 'Guardar foto' }}</button>
          </form>
          <details v-if="data.can.edit && data.primaryPhoto" class="ui-details-animated mt-4"><summary :class="dangerButton">Retirar foto</summary><form method="post" :action="data.routes.retirePrimaryPhoto" data-confirm data-confirm-title="¿Retirar la foto principal?" data-confirm-text="La imagen dejará de mostrarse en la ficha del equipo." data-confirm-button="Retirar" data-confirm-danger="true" class="mt-3 max-w-sm rounded-card bg-surface-raised p-4 shadow-card"><CsrfInput :csrf="data.csrf" /><FormField label="Motivo" for-id="primary-photo-retire-reason"><textarea id="primary-photo-retire-reason" name="motivo" minlength="5" maxlength="255" required :class="fieldClass"></textarea></FormField><button type="submit" :class="`${dangerButton} mt-3`">Confirmar retiro</button></form></details>
        </div>
      </div>
    </PanelCard>

    <PanelCard v-if="data.driverAssignment" title="Chofer asignado" class="mb-6">
      <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(20rem,0.9fr)]">
        <div>
          <p class="text-xs uppercase tracking-wide text-ink-muted">Chofer actual</p>
          <p class="mt-2 text-lg font-semibold text-ink">{{ data.driverAssignment.current?.name || 'Sin chofer asignado' }}</p>
          <p v-if="data.driverAssignment.current" class="mt-1 text-sm text-ink-muted">
            Desde {{ data.driverAssignment.current.from }}
            <span v-if="data.driverAssignment.current.notes"> · {{ data.driverAssignment.current.notes }}</span>
          </p>

          <form id="equipment-driver-form" v-if="data.driverAssignment.canEdit && data.equipment.status === 'ACTIVO'" method="post" :action="data.driverAssignment.assignUrl" class="mt-5 space-y-4">
            <CsrfInput :csrf="data.csrf" />
            <div class="grid gap-4 sm:grid-cols-2">
              <FormField label="Empleado / chofer" for-id="equipment-driver">
                <select id="equipment-driver" name="empleado_id" required :class="fieldClass">
                  <option value="">Seleccionar chofer</option>
                  <option v-for="employee in data.driverAssignment.employees" :key="employee.id" :value="employee.id" :selected="String(employee.id) === String(data.driverAssignment.current?.employeeId || '')">
                    {{ employee.name }}
                  </option>
                </select>
              </FormField>
              <FormField label="Desde" for-id="equipment-driver-from">
                <input id="equipment-driver-from" type="date" name="fecha_desde" required :value="today()" :max="today()" :class="fieldClass" />
              </FormField>
              <FormField label="Observaciones" for-id="equipment-driver-notes" class="sm:col-span-2">
                <input id="equipment-driver-notes" name="observaciones" maxlength="1000" placeholder="Ej.: cambio de unidad" :class="fieldClass" />
              </FormField>
            </div>
            <div class="grid max-w-md grid-cols-1 gap-3 sm:grid-cols-2">
              <button type="submit" :class="`${primaryButton} w-full`">
                {{ data.driverAssignment.current ? 'Cambiar chofer' : 'Asignar chofer' }}
              </button>
              <button
                v-if="data.driverAssignment.current"
                type="button"
                :class="`${dangerButtonLarge} w-full`"
                :aria-expanded="unassignOpen ? 'true' : 'false'"
                aria-controls="equipment-driver-unassign"
                @click="toggleUnassign"
              >
                Desvincular chofer
              </button>
            </div>
          </form>

          <details
            id="equipment-driver-unassign"
            ref="unassignDetails"
            v-if="data.driverAssignment.canEdit && data.driverAssignment.current && data.equipment.status === 'ACTIVO'"
            class="ui-details-animated"
            @toggle="syncUnassignOpen"
          >
            <summary class="sr-only" tabindex="-1" aria-hidden="true">Desvincular chofer</summary>
            <form
              method="post"
              :action="data.driverAssignment.unassignUrl"
              data-confirm
              data-confirm-title="¿Desvincular al chofer de esta unidad?"
              data-confirm-text="El empleado seguirá activo. La unidad quedará sin chofer y se cancelarán los mensajes pendientes de esta asignación. El historial se conserva."
              data-confirm-button="Desvincular"
              data-confirm-danger="true"
              class="mt-3 grid gap-4 rounded-xl border border-border bg-white p-4 sm:grid-cols-2"
            >
              <CsrfInput :csrf="data.csrf" />
              <FormField label="Fecha efectiva" for-id="equipment-driver-unassign-date">
                <input id="equipment-driver-unassign-date" type="date" name="fecha_hasta" required :value="today()" :max="today()" :class="fieldClass" />
              </FormField>
              <FormField label="Motivo" for-id="equipment-driver-unassign-reason">
                <input id="equipment-driver-unassign-reason" name="motivo" required minlength="5" maxlength="255" placeholder="Ej.: unidad siniestrada, en taller" :class="fieldClass" />
              </FormField>
              <FormField label="Observaciones" for-id="equipment-driver-unassign-notes" class="sm:col-span-2">
                <textarea id="equipment-driver-unassign-notes" name="observaciones" maxlength="1000" rows="3" placeholder="Contexto adicional para el historial (opcional)" :class="fieldClass"></textarea>
              </FormField>
              <p class="text-sm leading-6 text-ink-muted sm:col-span-2">
                El empleado no se da de baja. La unidad queda sin chofer y los mensajes pendientes de esta asignación se cancelan con el motivo registrado.
              </p>
              <button type="submit" :class="`${dangerButton} sm:justify-self-start`">Desvincular chofer</button>
            </form>
          </details>
        </div>

        <div>
          <p class="mb-3 text-xs uppercase tracking-wide text-ink-muted">Historial reciente</p>
          <EmptyState v-if="data.driverAssignment.history.length === 0" title="Sin historial de choferes" />
          <ul v-else class="divide-y divide-border-subtle rounded-xl border border-border">
            <li v-for="item in data.driverAssignment.history" :key="item.id" class="px-4 py-3">
              <p class="font-semibold text-ink">{{ item.name }}</p>
              <p class="mt-1 text-xs text-ink-muted">{{ item.from }} → {{ item.to || 'Actual' }}</p>
              <p v-if="item.notes" class="mt-1 text-xs text-ink-muted">{{ item.notes }}</p>
              <p v-if="item.closureReason" class="mt-1 text-xs text-ink-muted">Motivo de cierre: {{ item.closureReason }}</p>
              <p v-if="item.closureNotes" class="mt-1 text-xs text-ink-muted">{{ item.closureNotes }}</p>
            </li>
          </ul>
        </div>
      </div>
    </PanelCard>

    <PanelCard title="Vencimientos" :count="data.expirations?.length ?? 0" class="mb-6">
      <form v-if="data.can.edit && data.equipment.status === 'ACTIVO'" method="post" :action="data.expirationRoutes.create" class="mb-6 grid gap-4 border-b border-border-subtle pb-6 md:grid-cols-2 xl:grid-cols-5">
        <CsrfInput :csrf="data.csrf" />
        <input type="hidden" name="sujeto_tipo" value="EQUIPO" />
        <input type="hidden" name="sujeto_id" :value="data.equipment.id" />
        <input type="hidden" name="return_to" :value="`/mantenimiento/equipos/${data.equipment.id}`" />
        <FormField label="Tipo" for-id="equipment-expiration-type">
          <select id="equipment-expiration-type" name="tipo_vencimiento_id" required :class="fieldClass">
            <option value="">Seleccionar</option>
            <option v-for="type in data.expirationTypes" :key="type.id" :value="type.id">{{ type.name }}</option>
          </select>
        </FormField>
        <FormField label="Fecha de emisión (DD/MM/AAAA)" for-id="equipment-expiration-issued"><input id="equipment-expiration-issued" type="text" inputmode="numeric" autocomplete="off" name="fecha_emision" placeholder="DD/MM/AAAA" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" :class="fieldClass" /></FormField>
        <FormField label="Fecha de vencimiento (DD/MM/AAAA)" for-id="equipment-expiration-date"><input id="equipment-expiration-date" type="text" inputmode="numeric" autocomplete="off" name="fecha_vencimiento" required placeholder="DD/MM/AAAA" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" :class="fieldClass" /></FormField>
        <FormField label="Documento" for-id="equipment-expiration-document"><input id="equipment-expiration-document" name="numero_documento" maxlength="100" :class="fieldClass" /></FormField>
        <div class="flex items-end"><button type="submit" :class="primaryButton">Registrar vencimiento</button></div>
        <FormField label="Observaciones" for-id="equipment-expiration-notes" class="md:col-span-2 xl:col-span-5"><textarea id="equipment-expiration-notes" name="observaciones" maxlength="2000" rows="2" :class="fieldClass"></textarea></FormField>
      </form>
      <EmptyState v-if="!data.expirations || data.expirations.length === 0" title="No hay vencimientos registrados" description="Los vencimientos importados o cargados para este móvil aparecerán acá." />
      <div v-else class="overflow-x-auto">
        <table class="ui-table w-full min-w-[44rem] text-left text-sm">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr><th class="px-4 py-3">Tipo</th><th class="px-4 py-3">Vence</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3">Documento</th><th class="px-4 py-3">Origen</th></tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="expiration in data.expirations" :key="expiration.id">
              <td class="px-4 py-4 font-semibold text-ink">{{ expiration.typeName }}</td>
              <td class="px-4 py-4">{{ formatDateDmy(expiration.expiresAt) }}<div class="text-xs text-ink-muted">{{ expiration.daysUntil >= 0 ? `faltan ${expiration.daysUntil} días` : `${Math.abs(expiration.daysUntil)} días vencido` }}</div></td>
              <td class="px-4 py-4"><StatusBadge :status="expiration.status" /></td>
              <td class="px-4 py-4 text-ink-muted">{{ expiration.documentNumber || '—' }}</td>
              <td class="px-4 py-4 text-ink-muted">
                {{ uiLabels.humanizeCode(expiration.origin) }}
                <button v-if="data.can.edit" type="button" class="mt-2 text-xs font-semibold text-secondary-700 hover:underline" @click="editingExpiration = expiration">
                  Editar vencimiento
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelCard>

    <Teleport to="body">
      <div v-if="editingExpiration" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/55 p-4" @click.self="closeExpirationModal">
        <div class="w-full max-w-lg rounded-card bg-surface-raised p-6 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="expiration-edit-title">
          <div class="mb-5 flex items-start justify-between gap-4">
            <div>
              <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Vencimiento</p>
              <h2 id="expiration-edit-title" class="mt-1 text-xl font-bold text-ink">Editar {{ editingExpiration.typeName }}</h2>
            </div>
            <button type="button" class="rounded-lg px-3 py-2 text-xl text-ink-muted hover:bg-surface-subtle" aria-label="Cerrar" @click="closeExpirationModal">×</button>
          </div>
          <form method="post" :action="editingExpiration.updateUrl" class="grid gap-4">
            <CsrfInput :csrf="data.csrf" />
            <input type="hidden" name="return_to" :value="`/mantenimiento/equipos/${data.equipment.id}`" />
            <FormField label="Fecha de emisión (DD/MM/AAAA)" for-id="edit-equipment-expiration-issued"><input id="edit-equipment-expiration-issued" type="text" inputmode="numeric" autocomplete="off" name="fecha_emision" :value="formatDateDmy(editingExpiration.issuedAt)" placeholder="DD/MM/AAAA" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" :class="fieldClass" /></FormField>
            <FormField label="Fecha de vencimiento (DD/MM/AAAA)" for-id="edit-equipment-expiration-date"><input id="edit-equipment-expiration-date" type="text" inputmode="numeric" autocomplete="off" name="fecha_vencimiento" required :value="formatDateDmy(editingExpiration.expiresAt)" placeholder="DD/MM/AAAA" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" :class="fieldClass" /></FormField>
            <FormField label="Documento"><input name="numero_documento" maxlength="100" :value="editingExpiration.documentNumber" placeholder="Documento" :class="fieldClass" /></FormField>
            <FormField label="Observaciones"><textarea name="observaciones" maxlength="2000" rows="3" :value="editingExpiration.notes" :class="fieldClass"></textarea></FormField>
            <div class="mt-2 flex flex-wrap justify-between gap-3 border-t border-border-subtle pt-4">
              <button type="submit" :formaction="editingExpiration.deactivateUrl" :class="dangerButton">Retirar vencimiento</button>
              <div class="flex gap-2">
                <button type="button" :class="secondaryButton" @click="closeExpirationModal">Cancelar</button>
                <button type="submit" :class="primaryButton">Guardar cambios</button>
              </div>
            </div>
          </form>
        </div>
      </div>
    </Teleport>

    <section v-if="data.can.edit" class="mb-6 grid gap-6 xl:grid-cols-2">
      <PanelCard title="Datos del equipo">
        <details v-if="data.equipment.status === 'ACTIVO'" class="ui-details-animated group">
          <summary class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-lg border border-border px-4 py-3 font-semibold text-ink hover:bg-surface-subtle">
            Editar ficha técnica
            <span class="text-sm font-normal text-ink-muted group-open:hidden">Mostrar formulario</span>
            <span class="hidden text-sm font-normal text-ink-muted group-open:inline">Ocultar formulario</span>
          </summary>
        <form method="post" :action="data.routes.update" class="mt-5 grid gap-4 sm:grid-cols-2">
          <CsrfInput :csrf="data.csrf" /><FormField label="Código" for-id="detail-equipment-code"><input id="detail-equipment-code" name="codigo" maxlength="50" required :value="data.equipment.code" class="uppercase" :class="fieldClass" /></FormField><FormField label="Patente" for-id="detail-equipment-plate"><input id="detail-equipment-plate" name="patente" maxlength="20" :value="data.equipment.plate" class="uppercase" :class="fieldClass" /></FormField>
          <FormField label="Tipo de equipo" for-id="detail-equipment-type"><select id="detail-equipment-type" name="tipo_equipo_id" required :class="fieldClass"><option v-for="type in data.catalogs.types" :key="type.id" :value="type.id" :selected="String(data.equipment.typeId) === String(type.id)">{{ type.name }}</option></select></FormField><FormField label="Fecha de alta" for-id="detail-equipment-start-date"><input id="detail-equipment-start-date" type="date" name="fecha_alta" required :value="data.equipment.startDate" :max="today()" :class="fieldClass" /></FormField>
          <FormField label="Marca" for-id="detail-equipment-brand"><select id="detail-equipment-brand" name="marca_id" :class="fieldClass"><option value="">Sin informar</option><option v-for="brand in data.catalogs.brands" :key="brand.id" :value="brand.id" :selected="String(data.equipment.brandId) === String(brand.id)">{{ brand.name }}</option></select></FormField><FormField label="Modelo" for-id="detail-equipment-model"><select id="detail-equipment-model" name="modelo_id" :class="fieldClass"><option value="">Sin informar</option><option v-for="model in data.catalogs.models" :key="model.id" :value="model.id" :selected="String(data.equipment.modelId) === String(model.id)">{{ model.brandName }} · {{ model.name }} · {{ model.typeName }}</option></select></FormField>
          <FormField label="Año" for-id="detail-equipment-year"><input id="detail-equipment-year" type="number" min="1900" max="2100" name="anio" :value="data.equipment.year" :class="fieldClass" /></FormField><FormField label="Chasis" for-id="detail-equipment-chassis"><input id="detail-equipment-chassis" name="chasis" maxlength="100" :value="data.equipment.chassis" :class="fieldClass" /></FormField><FormField label="Motor" for-id="detail-equipment-engine"><input id="detail-equipment-engine" name="motor" maxlength="100" :value="data.equipment.engine" :class="fieldClass" /></FormField><FormField label="Capacidad total de tanques (L)" for-id="detail-equipment-tank-capacity" hint="Sumá todos los tanques; Wialon informa el combustible total."><input id="detail-equipment-tank-capacity" type="number" min="1" max="99999999" step="1" name="capacidad_tanque_litros" :value="data.equipment.tankCapacityLiters" :class="fieldClass" /></FormField><FormField label="Observaciones" for-id="detail-equipment-notes" class="sm:col-span-2"><textarea id="detail-equipment-notes" name="observaciones" rows="3" :class="fieldClass" :value="data.equipment.notes"></textarea></FormField><button type="submit" :class="`${primaryButton} sm:justify-self-start`">Guardar cambios</button>
        </form>
        </details>
        <p v-else class="text-sm text-ink-muted">La ficha queda en modo de consulta porque el equipo está dado de baja.</p>
      </PanelCard>

      <PanelCard title="Ubicación y estado">
        <template v-if="data.equipment.status === 'ACTIVO'">
          <form v-if="data.availableBranches.length" method="post" :action="data.routes.transfer" data-confirm data-confirm-title="¿Trasladar este equipo?" data-confirm-text="El equipo cambiará de sucursal. El historial se conservará." data-confirm-button="Trasladar" class="grid gap-4 border-b border-border-subtle pb-6 sm:grid-cols-2">
            <CsrfInput :csrf="data.csrf" /><FormField label="Nueva sucursal" for-id="detail-destination"><select id="detail-destination" name="sucursal_destino_id" required :class="fieldClass"><option v-for="branch in data.availableBranches" :key="branch.id" :value="branch.id">{{ branch.code }} · {{ branch.name }}</option></select></FormField><FormField label="Fecha" for-id="detail-transfer-date"><input id="detail-transfer-date" name="fecha_traslado" type="date" required :value="today()" :class="fieldClass" /></FormField><FormField label="Motivo" for-id="detail-transfer-reason" class="sm:col-span-2"><textarea id="detail-transfer-reason" name="motivo" minlength="5" maxlength="255" rows="2" required :class="fieldClass"></textarea></FormField><button type="submit" :class="`${secondaryButton} sm:justify-self-start`">Registrar traslado</button>
          </form>
          <p v-else class="border-b border-border-subtle pb-5 text-sm text-ink-muted">No hay otra sucursal activa y autorizada disponible para trasladar este equipo.</p>
          <form method="post" :action="data.routes.decommission" data-confirm data-confirm-title="¿Dar de baja este equipo?" data-confirm-text="El equipo dejará de estar disponible para las operaciones normales y quedará en modo de consulta." data-confirm-button="Dar de baja" data-confirm-danger="true" class="mt-6 grid gap-4 sm:grid-cols-[1fr_auto] sm:items-end"><CsrfInput :csrf="data.csrf" /><FormField label="Fecha de baja" for-id="detail-decommission-date"><input id="detail-decommission-date" name="fecha_baja" type="date" required :value="today()" :class="fieldClass" /></FormField><button type="submit" :class="dangerButton">Dar de baja</button><p class="text-xs text-ink-muted sm:col-span-2">Se rechazará si el equipo tiene una orden de trabajo abierta.</p></form>
        </template>
        <p v-else class="text-sm text-ink-muted">El equipo permanece disponible para consulta y auditoría.</p>
      </PanelCard>
    </section>

    <PanelCard title="Relaciones entre equipos" :count="data.relations.total">
      <form v-if="data.can.edit && data.equipment.status === 'ACTIVO' && data.relatedCandidates.length" method="post" :action="data.routes.createRelation" class="mb-6 grid gap-4 border-b border-border-subtle pb-6 md:grid-cols-4">
        <CsrfInput :csrf="data.csrf" /><FormField label="Equipo relacionado" for-id="detail-related-equipment"><select id="detail-related-equipment" name="equipo_relacionado_id" required :class="fieldClass"><option v-for="candidate in data.relatedCandidates" :key="candidate.id" :value="candidate.id">{{ candidate.code }} · {{ candidate.typeName }}</option></select></FormField><FormField label="Tipo" for-id="detail-relation-type"><select id="detail-relation-type" name="tipo_relacion" :class="fieldClass"><option value="TRACTOR_ACOPLADO">Tractor-acoplado</option><option value="OTRO">Otro</option></select></FormField><FormField label="Desde" for-id="detail-relation-start"><input id="detail-relation-start" type="datetime-local" name="desde" required :value="nowLocal()" :class="fieldClass" /></FormField><button type="submit" :class="`${primaryButton} self-end`">Relacionar</button><FormField label="Observaciones" for-id="detail-relation-notes" class="md:col-span-4"><input id="detail-relation-notes" name="observaciones" maxlength="500" :class="fieldClass" /></FormField>
      </form>
      <EmptyState v-if="data.relations.items.length === 0" title="No hay relaciones registradas" />
      <div v-else class="overflow-x-auto"><table class="ui-table ui-table-hover w-full min-w-[52rem] text-left text-sm"><thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-4 py-3">Equipos</th><th class="px-4 py-3">Tipo</th><th class="px-4 py-3">Vigencia</th><th class="px-4 py-3">Registro</th><th class="px-4 py-3">Acción</th></tr></thead><tbody class="divide-y divide-border-subtle"><tr v-for="relation in data.relations.items" :key="relation.id"><td class="px-4 py-4 font-semibold text-ink">{{ relation.principalCode }} ↔ {{ relation.relatedCode }}</td><td class="px-4 py-4 text-ink-muted">{{ uiLabels.humanizeCode(relation.type) }}</td><td class="px-4 py-4">{{ relation.from }}<br><span class="text-xs text-ink-muted">{{ relation.to ? `Hasta ${relation.to}` : 'Activa' }}</span></td><td class="px-4 py-4">{{ relation.userName }}<br><span v-if="relation.notes" class="text-xs text-ink-muted">{{ relation.notes }}</span></td><td class="px-4 py-4"><details v-if="data.can.edit && !relation.to" class="ui-details-animated"><summary :class="secondaryButton">Finalizar</summary><form method="post" :action="relation.finishUrl" data-confirm data-confirm-title="¿Finalizar esta relación?" data-confirm-text="La relación dejará de estar activa. El historial se conservará." data-confirm-button="Finalizar relación" class="mt-3 w-72 rounded-card bg-surface-raised p-4 shadow-card"><CsrfInput :csrf="data.csrf" /><FormField label="Hasta" :for-id="`relation-end-${relation.id}`"><input :id="`relation-end-${relation.id}`" type="datetime-local" name="hasta" required :value="nowLocal()" :class="fieldClass" /></FormField><FormField label="Observaciones de cierre" :for-id="`relation-end-notes-${relation.id}`" class="mt-3"><textarea :id="`relation-end-notes-${relation.id}`" name="observaciones_fin" maxlength="500" :class="fieldClass"></textarea></FormField><button type="submit" :class="`${primaryButton} mt-3`">Finalizar relación</button></form></details></td></tr></tbody></table></div>
      <template #footer><PaginationBar :pagination="data.relations.pagination" /></template>
    </PanelCard>
    </div>

    <div id="equipment-panel-mantenimiento" v-show="activeTab === 'mantenimiento'" role="tabpanel" aria-labelledby="equipment-tab-mantenimiento">
    <div class="mb-6 flex flex-col gap-4 rounded-xl border border-secondary-200 bg-secondary-100 p-5 sm:flex-row sm:items-center sm:justify-between">
      <div><h2 class="font-bold text-ink">Gestión preventiva</h2><p class="mt-1 text-sm text-ink-muted">Consultá el circuito del equipo o asignale planes desde una plantilla.</p></div>
      <div class="flex flex-wrap gap-2"><a v-if="data.can.edit" :href="data.routes.addPlansFromTemplate" :class="primaryButton">Agregar planes</a><a :href="data.routes.maintenance" :class="secondaryButton">Ver mantenimiento</a></div>
    </div>
    </div>

    <div id="equipment-panel-archivos" v-show="activeTab === 'archivos'" role="tabpanel" aria-labelledby="equipment-tab-archivos">
    <PanelCard title="Adjuntos privados" :count="data.attachments.total">
      <form v-if="data.can.edit && data.equipment.status === 'ACTIVO'" method="post" enctype="multipart/form-data" :action="data.routes.uploadAttachment" class="mb-6 grid gap-4 border-b border-border-subtle pb-6 sm:grid-cols-3">
        <CsrfInput :csrf="data.csrf" /><FormField label="Archivo" for-id="detail-attachment-file" :hint="`PDF o imagen, hasta ${data.maxUploadMb} MB.`"><input id="detail-attachment-file" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png,.webp" required :class="fieldClass" /></FormField><FormField label="Tipo" for-id="detail-attachment-type"><select id="detail-attachment-type" name="tipo" required :class="fieldClass"><option v-for="type in ['DOCUMENTO','FOTO','MANUAL','COMPROBANTE','OTRO']" :key="type" :value="type">{{ type }}</option></select></FormField><FormField label="Descripción" for-id="detail-attachment-description"><input id="detail-attachment-description" name="descripcion" maxlength="500" :class="fieldClass" /></FormField><button type="submit" :class="`${primaryButton} sm:justify-self-start`">Subir adjunto</button>
      </form>
      <EmptyState v-if="data.attachments.items.length === 0" title="No hay adjuntos para este equipo" />
      <div v-else class="overflow-x-auto"><table class="ui-table w-full min-w-[52rem] text-left text-sm"><thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-4 py-3">Archivo</th><th class="px-4 py-3">Tipo</th><th class="px-4 py-3">Registro</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3">Acción</th></tr></thead><tbody class="divide-y divide-border-subtle"><tr v-for="attachment in data.attachments.items" :key="attachment.id" :class="attachment.retiredAt ? 'bg-surface-subtle text-ink-muted' : ''"><td class="px-4 py-4"><span class="font-semibold">{{ attachment.originalName }}</span><br><span class="text-xs text-ink-muted">{{ uiLabels.fileTypeLabel(attachment.mimeType) }} · {{ attachment.sizeKb }} KB</span></td><td class="px-4 py-4">{{ uiLabels.humanizeCode(attachment.type) }}<br><span v-if="attachment.description" class="text-xs text-ink-muted">{{ attachment.description }}</span></td><td class="px-4 py-4">{{ format.formatDateTime(attachment.createdAt) }}<br><span class="text-xs text-ink-muted">{{ attachment.createdByName }}</span></td><td class="px-4 py-4"><StatusBadge :status="attachment.retiredAt ? 'RETIRADO' : 'ACTIVO'" /><p v-if="attachment.retirementReason" class="mt-1 text-xs">{{ attachment.retirementReason }}</p></td><td class="px-4 py-4"><div v-if="!attachment.retiredAt" class="flex gap-2"><a :href="attachment.downloadUrl" :class="secondaryButton"><ArrowDownTrayIcon class="mr-1.5 size-4" aria-hidden="true" />Descargar</a><details v-if="data.can.edit" class="ui-details-animated"><summary :class="dangerButton">Retirar</summary><form method="post" :action="attachment.retireUrl" data-confirm data-confirm-title="¿Retirar este adjunto?" data-confirm-text="El archivo dejará de estar disponible para descarga." data-confirm-button="Retirar" data-confirm-danger="true" class="mt-3 w-72 rounded-card bg-surface-raised p-4 shadow-card"><CsrfInput :csrf="data.csrf" /><FormField label="Motivo" :for-id="`attachment-reason-${attachment.id}`"><textarea :id="`attachment-reason-${attachment.id}`" name="motivo" minlength="5" maxlength="255" required :class="fieldClass"></textarea></FormField><button type="submit" :class="`${dangerButton} mt-3`">Confirmar retiro</button></form></details></div></td></tr></tbody></table></div>
      <template #footer><PaginationBar :pagination="data.attachments.pagination" /></template>
    </PanelCard>
    </div>

    <div
      id="equipment-panel-telemetria"
      v-show="activeTab === 'telemetria'"
      role="tabpanel"
      aria-labelledby="equipment-tab-telemetria"
    >
      <TelemetryBoard :telemetry="data.telemetry" :equipment="data.equipment" />
    </div>

    <div id="equipment-panel-lecturas" v-show="activeTab === 'lecturas'" role="tabpanel" aria-labelledby="equipment-tab-lecturas">
    <PanelCard title="Historial de lecturas" :count="data.readings?.total ?? null">
      <p v-if="data.readings === null" class="text-sm text-ink-muted">No tenés permiso para consultar lecturas.</p>
      <EmptyState v-else-if="data.readings.items.length === 0" title="No hay lecturas registradas" />
      <div v-else class="overflow-x-auto"><table class="ui-table w-full min-w-[66rem] text-left text-sm"><thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-4 py-3">Fecha</th><th class="px-4 py-3">Valores</th><th class="px-4 py-3">Origen y autor</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3">Evidencia</th><th class="px-4 py-3">Acción</th></tr></thead><tbody class="divide-y divide-border-subtle"><tr v-for="reading in data.readings.items" :key="reading.id" :class="reading.annulled ? 'bg-surface-subtle text-ink-muted' : ''"><td class="px-4 py-4">{{ format.formatDateTime(reading.recordedAt) }}</td><td class="px-4 py-4">{{ reading.kilometersLabel }}<br>{{ reading.hoursLabel }}</td><td class="px-4 py-4">{{ formatReadingOrigin(reading.origin) }}<br><span class="text-xs text-ink-muted">{{ reading.userName }} · {{ reading.branchId }}</span></td><td class="px-4 py-4"><StatusBadge :status="reading.annulled ? 'ANULADA' : reading.correctedReadingId ? 'CORRECCION' : 'VALIDA'" /><p v-if="reading.annulmentReason || reading.correctionReason" class="mt-1 text-xs">{{ reading.annulmentReason || reading.correctionReason }}</p><p v-if="reading.replacementReadingId" class="text-xs">Reemplazada por #{{ reading.replacementReadingId }}</p></td><td class="px-4 py-4"><button v-if="reading.evidenceUrl" type="button" class="font-semibold text-primary hover:underline" @click="readingEvidence = reading">{{ readingEvidenceLabel(reading) }}</button><span v-else class="text-xs text-ink-muted">Sin foto histórica</span></td><td class="px-4 py-4"><details v-if="data.can.correctReadings && !reading.annulled" class="ui-details-animated"><summary :class="secondaryButton">Corregir</summary><form method="post" :action="reading.correctUrl" data-confirm data-confirm-title="¿Guardar la corrección de esta lectura?" data-confirm-text="Se registrará como corrección auditada del historial del equipo." data-confirm-button="Guardar corrección" class="mt-3 w-80 rounded-card bg-surface-raised p-4 shadow-card"><CsrfInput :csrf="data.csrf" /><FormField label="Kilómetros" :for-id="`correct-km-${reading.id}`"><input :id="`correct-km-${reading.id}`" type="number" min="0" name="kilometraje" :value="reading.kilometers" :disabled="!data.equipment.controlsKm" :class="fieldClass" /></FormField><FormField label="Horómetro total actual" :for-id="`correct-hours-${reading.id}`" class="mt-3"><input :id="`correct-hours-${reading.id}`" type="text" inputmode="decimal" autocomplete="off" name="horometro" :value="reading.hours" :disabled="!data.equipment.controlsHours" :class="fieldClass" /></FormField><FormField label="Motivo obligatorio" :for-id="`correct-reason-${reading.id}`" class="mt-3"><textarea :id="`correct-reason-${reading.id}`" name="motivo" minlength="5" maxlength="255" rows="2" required :class="fieldClass"></textarea></FormField><FormField label="Observaciones" :for-id="`correct-notes-${reading.id}`" class="mt-3"><textarea :id="`correct-notes-${reading.id}`" name="observaciones" rows="2" :class="fieldClass"></textarea></FormField><button type="submit" :class="`${primaryButton} mt-3`">Guardar corrección auditada</button></form></details></td></tr></tbody></table></div>
      <template v-if="data.readings" #footer><PaginationBar :pagination="data.readings.pagination" /></template>
    </PanelCard>
    </div>

    <Teleport to="body">
      <div
        v-if="readingEvidence"
        class="fixed inset-0 z-50 flex items-center justify-center bg-ink/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="equipment-reading-evidence-title"
        @click.self="closeReadingEvidence"
      >
        <div class="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-card bg-surface-raised p-5 shadow-xl">
          <div class="flex items-start justify-between gap-4">
            <div>
              <h2 id="equipment-reading-evidence-title" class="text-lg font-semibold text-ink">Evidencia de lectura</h2>
              <p class="mt-1 text-sm text-ink-muted">{{ data.equipment.code }} · {{ format.formatDateTime(readingEvidence.recordedAt) }}</p>
            </div>
            <button type="button" :class="secondaryButton" @click="closeReadingEvidence">Cerrar</button>
          </div>
          <img :src="readingEvidence.evidenceUrl" :alt="`Evidencia de lectura de ${data.equipment.code}`" class="mt-5 max-h-[60vh] w-full rounded-xl bg-surface-subtle object-contain" />
          <dl class="mt-4 grid gap-3 rounded-lg bg-surface-subtle p-4 text-sm sm:grid-cols-2">
            <div><dt class="text-ink-muted">Método</dt><dd class="font-semibold text-ink">{{ readingEvidenceLabel(readingEvidence) }}</dd></div>
            <div><dt class="text-ink-muted">Kilometraje confirmado</dt><dd class="font-semibold text-ink">{{ readingEvidence.kilometersLabel }}</dd></div>
            <div v-if="readingEvidence.aiDetectedKm !== null && readingEvidence.aiDetectedKm !== undefined"><dt class="text-ink-muted">IA detectó</dt><dd class="font-semibold text-ink">{{ formatKilometers(readingEvidence.aiDetectedKm) }}<span v-if="readingEvidence.evidenceMethod === 'FOTO_IA_CORREGIDA'" class="ml-1 text-xs font-semibold text-danger-strong">(descartado)</span></dd></div>
            <div v-if="readingEvidence.aiConfidence !== null && readingEvidence.aiConfidence !== undefined"><dt class="text-ink-muted">Confianza IA</dt><dd class="font-semibold text-ink">{{ Math.round(Number(readingEvidence.aiConfidence) * 100) }}%</dd></div>
            <div v-if="readingEvidence.aiObservation" class="sm:col-span-2"><dt class="text-ink-muted">Observación IA</dt><dd class="font-medium text-ink">{{ readingEvidence.aiObservation }}</dd></div>
          </dl>
          <div v-if="readingEvidence.canReview" class="mt-4 rounded-2xl bg-surface-subtle p-4">
            <h3 class="text-sm font-semibold text-ink">Revisar detección de IA</h3>
            <form :action="readingEvidence.reviewUrl" method="post" class="mt-3 grid gap-3 sm:grid-cols-2">
              <input type="hidden" :name="data.csrf.name" :value="data.csrf.hash">
              <label class="block text-sm">
                <span class="mb-1 block font-semibold text-ink">Motivo</span>
                <select name="motivo" required :class="fieldClass">
                  <option v-for="reason in reviewReasons" :key="reason.value" :value="reason.value">{{ reason.label }}</option>
                </select>
              </label>
              <label class="block text-sm">
                <span class="mb-1 block font-semibold text-ink">Observación</span>
                <input name="observacion" maxlength="255" :class="fieldClass" placeholder="Opcional, salvo Otro motivo">
              </label>
              <button type="submit" :class="primaryButton" class="sm:col-span-2">Marcar como revisada</button>
            </form>
          </div>
          <div v-else-if="readingEvidence.evidenceReviewedAt" class="mt-4 rounded-2xl bg-surface-subtle p-4 text-sm">
            <p class="font-semibold text-ink">Revisada por {{ readingEvidence.evidenceReviewedByName || 'un usuario' }} el {{ format.formatDateTime(readingEvidence.evidenceReviewedAt) }}</p>
            <p class="mt-1 text-ink-muted">Motivo: {{ readingEvidence.evidenceReviewReason || '-' }}</p>
            <p v-if="readingEvidence.evidenceReviewObservation" class="mt-1 text-ink-muted">{{ readingEvidence.evidenceReviewObservation }}</p>
          </div>
        </div>
      </div>
    </Teleport>

    <div id="equipment-panel-historial" v-show="activeTab === 'historial'" role="tabpanel" aria-labelledby="equipment-tab-historial">
      <PanelCard title="Historial de mantenimiento / Órdenes de trabajo" :count="data.workOrderHistory?.total ?? null">
        <p v-if="!data.workOrderHistory" class="text-sm text-ink-muted">No tenés permiso para consultar órdenes de trabajo.</p>
        <div v-else>
          <form method="get" class="mb-5 grid gap-3 border-b border-border-subtle pb-5 md:grid-cols-2 xl:grid-cols-[minmax(16rem,1.6fr)_minmax(10rem,0.7fr)_minmax(9rem,0.7fr)_minmax(9rem,0.7fr)_auto] xl:items-end">
            <input type="hidden" name="history_active" value="1" />
            <input type="hidden" name="history_per_page" :value="data.workOrderHistory.pagination.perPage" />
            <FormField label="Buscar tarea o trabajo" for-id="history-search" hint="Ej.: bomba de agua, correa, aceite"><input id="history-search" name="history_q" :value="data.workOrderHistory.filters.q" placeholder="Buscar en tareas y trabajos realizados" :class="fieldClass" /></FormField>
            <FormField label="Tipo de OT" for-id="history-type"><select id="history-type" name="history_type" :value="data.workOrderHistory.filters.type" :class="fieldClass"><option value="">Todas</option><option value="CORRECTIVO">Correctivas</option><option value="PREVENTIVO">Preventivas</option></select></FormField>
            <FormField label="Desde" for-id="history-from"><input id="history-from" type="date" name="history_from" :value="data.workOrderHistory.filters.from" :class="fieldClass" /></FormField>
            <FormField label="Hasta" for-id="history-to"><input id="history-to" type="date" name="history_to" :value="data.workOrderHistory.filters.to" :class="fieldClass" /></FormField>
            <div class="flex flex-wrap gap-2"><button type="submit" :class="primaryButton">Buscar</button><a :href="historyResetUrl" :class="secondaryButton">Limpiar</a></div>
          </form>

          <EmptyState v-if="data.workOrderHistory.items.length === 0" title="No hay órdenes para los filtros indicados" description="Las OT correctivas y preventivas del equipo aparecerán en este historial." />
          <div v-else class="overflow-x-auto">
            <table class="ui-table ui-table-hover w-full min-w-[76rem] text-left text-sm">
              <thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-4 py-3">OT / Fecha</th><th class="px-4 py-3">Tipo</th><th class="px-4 py-3">Tarea / trabajo realizado</th><th class="px-4 py-3">Km / horas</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3">Acciones</th></tr></thead>
              <tbody class="divide-y divide-border-subtle">
                <tr v-for="order in data.workOrderHistory.items" :key="order.id">
                  <td class="px-4 py-4"><strong class="text-ink">{{ order.number }}</strong><br><span class="text-xs text-ink-muted">{{ format.formatDateTime(order.date) }}</span></td>
                  <td class="px-4 py-4"><span class="font-semibold text-ink">{{ order.typeLabel }}</span><br><span class="text-xs text-ink-muted">{{ order.serviceName }}</span></td>
                  <td class="max-w-xl px-4 py-4"><p class="font-medium text-ink">{{ order.work }}</p></td>
                  <td class="whitespace-nowrap px-4 py-4 font-semibold text-ink">{{ order.readingLabel }}</td>
                  <td class="px-4 py-4"><StatusBadge :status="order.status" /></td>
                  <td class="px-4 py-4"><div class="flex flex-wrap gap-2"><a :href="order.viewUrl" :class="secondaryButton">Ver OT</a><a :href="order.printUrl" target="_blank" rel="noopener" :class="secondaryButton">Imprimir</a></div></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <template v-if="data.workOrderHistory" #footer><PaginationBar :pagination="data.workOrderHistory.pagination" /></template>
      </PanelCard>
    </div>
  </div>
</template>
