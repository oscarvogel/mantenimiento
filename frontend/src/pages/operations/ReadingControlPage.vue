<script setup>
import * as format from '../../ui/format.js'
import { computed, ref } from 'vue'
import {
  ArrowPathIcon,
  ArrowTopRightOnSquareIcon,
  ChatBubbleLeftEllipsisIcon,
  ClockIcon,
  ExclamationTriangleIcon,
  MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'
import EmptyState from './components/EmptyState.vue'
import FormField from './components/FormField.vue'
import PageHeading from './components/PageHeading.vue'
import PaginationBar from './components/PaginationBar.vue'
import PanelCard from './components/PanelCard.vue'
import { fieldClass, formatNumberEs, primaryButton, secondaryButton } from './helpers.js'

const props = defineProps({ data: { type: Object, required: true } })

const data = computed(() => ({
  ...props.data,
  results: props.data.results ?? [],
  catalogs: props.data.catalogs ?? {},
  routes: props.data.routes ?? {},
  summary: props.data.summary ?? { total: 0, sinLectura: 0, antiguos: 0, alDia: 0 },
  pagination: props.data.pagination ?? { page: 1, perPage: 25, total: 0, totalPages: 1 },
  filters: props.data.filters ?? { q: '', branchId: '', typeId: '', filter: 'all', sort: 'age_asc' },
  claim: props.data.claim ?? { enabled: false, reason: null },
  telemetry: props.data.telemetry ?? { enabled: false, reason: null },
}))

// --- Reclamo por WhatsApp -------------------------------------------------
// El envío es SIEMPRE una acción explícita del operador: abrir la pantalla
// nunca envía nada. Solo se manda `equipmentId`; el destinatario real lo
// resuelve el servidor, así que desde el navegador no se puede redirigir el
// mensaje a otro número.
const claimTarget = ref(null)
const claimPending = ref(false)
const claimBusy = ref(false)
const claimFeedback = ref(null)
const evidenceTarget = ref(null)
const telemetryTarget = ref(null)
const telemetryPending = ref(false)
const telemetryBusy = ref(false)
const telemetryFeedback = ref(null)
const telemetryAcceptedIds = ref([])

const openEvidence = (item) => {
  if (!item?.evidenceUrl) return
  evidenceTarget.value = item
}
const closeEvidence = () => { evidenceTarget.value = null }

const claimAvailable = computed(() => Boolean(data.value.claim?.enabled))
const claimReason = computed(() => data.value.claim?.reason ?? null)
const telemetryAvailable = computed(() => Boolean(data.value.telemetry?.enabled))
const telemetryReason = computed(() => data.value.telemetry?.reason ?? null)

const csrf = computed(() => props.data.csrf ?? null)

const canClaimRow = (item) => claimAvailable.value && Boolean(item.canClaim)
const canAcceptTelemetryRow = (item) =>
  telemetryAvailable.value
  && Boolean(item.canAcceptTelemetry)
  && !telemetryAcceptedIds.value.includes(item.equipmentId)

const telemetryStatusLabel = (item) => {
  const labels = {
    ACEPTABLE: 'Disponible para aceptar',
    SIN_TELEMETRIA: 'Sin telemetría',
    TELEMETRIA_AUSENTE: 'Telemetría ausente',
    SIN_CAMBIOS: 'Sin cambios',
    TELEMETRIA_MENOR: 'Telemetría menor',
    SALTO_IMPLAUSIBLE: 'Salto imposible',
    TELEMETRIA_ANTERIOR: 'Telemetría anterior',
  }
  return labels[item.telemetryStatus] ?? 'Sin telemetría'
}

const openTelemetry = (item) => {
  if (telemetryBusy.value) return
  telemetryFeedback.value = null
  telemetryTarget.value = item
}

const closeTelemetry = () => {
  if (telemetryBusy.value) return
  telemetryTarget.value = null
}

const telemetryDetails = (item) => {
  const rows = []
  rows.push({ label: 'Equipo', value: item.equipmentCode + (item.equipmentPlate ? ' · ' + item.equipmentPlate : '') })
  rows.push({
    label: 'Última lectura',
    value: item.hasReading ? `${kmLabel(item)} km · ${readingLabel(item)}` : 'Sin lectura registrada',
  })
  if (item.telemetryKm !== null && item.telemetryKm !== undefined) {
    rows.push({ label: 'Telemetría', value: `${formatNumberEs(item.telemetryKm, 0)} km` })
  }
  if (item.telemetryObservedAt) {
    rows.push({ label: 'Observada', value: String(item.telemetryObservedAt).replace('T', ' ').slice(0, 16) })
  }
  if (item.telemetryProvider) {
    rows.push({ label: 'Fuente', value: item.telemetryProvider + (item.telemetryUnit ? ' · ' + item.telemetryUnit : '') })
  }
  if (item.telemetryDifference !== null && item.telemetryDifference !== undefined) {
    const sign = Number(item.telemetryDifference) > 0 ? '+' : ''
    rows.push({ label: 'Diferencia', value: `${sign}${formatNumberEs(item.telemetryDifference, 0)} km` })
  }
  return rows
}

const sendTelemetry = async () => {
  const item = telemetryTarget.value
  if (!item || telemetryBusy.value) return

  telemetryBusy.value = true
  telemetryPending.value = true
  telemetryFeedback.value = null

  try {
    const body = new FormData()
    body.append('equipmentId', String(item.equipmentId))
    if (csrf.value?.name && csrf.value?.hash) {
      body.append(csrf.value.name, csrf.value.hash)
    }

    const response = await fetch(data.value.routes.telemetry, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })

    let payload = null
    try {
      payload = await response.json()
    } catch {
      payload = null
    }

    if (!response.ok || !payload?.ok) {
      telemetryFeedback.value = {
        type: 'error',
        message: payload?.error ?? 'No se pudo aceptar la lectura de telemetría.',
      }
      return
    }

    telemetryPending.value = false
    if (!telemetryAcceptedIds.value.includes(item.equipmentId)) {
      telemetryAcceptedIds.value = [...telemetryAcceptedIds.value, item.equipmentId]
    }
    telemetryFeedback.value = {
      type: 'success',
      message: payload.message ?? 'Lectura aceptada desde telemetría.',
      detail: 'La lectura quedó registrada y el odómetro actualizado.',
    }
    telemetryTarget.value = null
  } catch (error) {
    telemetryFeedback.value = {
      type: 'error',
      message: 'No se pudo completar la solicitud. Revisá la conexión e intentá de nuevo.',
    }
  } finally {
    telemetryBusy.value = false
    telemetryPending.value = false
  }
}

const openClaim = (item) => {
  if (claimBusy.value) return
  claimFeedback.value = null
  claimTarget.value = item
}

const closeClaim = () => {
  if (claimBusy.value) return
  claimTarget.value = null
}

const confirmLabel = (item) => {
  const name = item.driverName && item.driverName !== '(sin chofer)' ? item.driverName : 'el chofer'
  const label = item.equipmentCode || item.equipmentPlate || 'el equipo'
  return `Enviar recordatorio a ${name} por el equipo ${label}?`
}

const claimDetails = (item) => {
  const rows = []
  rows.push({ label: 'Equipo', value: item.equipmentCode + (item.equipmentPlate ? ' · ' + item.equipmentPlate : '') })
  rows.push({ label: 'Chofer', value: item.driverName })
  if (item.driverPhone) rows.push({ label: 'Teléfono', value: item.driverPhone })
  if (item.hasReading) {
    rows.push({ label: 'Último KM', value: kmLabel(item) })
    rows.push({ label: 'Última lectura', value: readingLabel(item) })
    rows.push({
      label: 'Días sin cargar',
      value: Number(item.daysSinceLastReading ?? 0) === 0
        ? 'Hoy'
        : `${item.daysSinceLastReading} días`,
    })
  } else {
    rows.push({ label: 'Última lectura', value: 'Nunca registrado' })
  }
  return rows
}

const sendClaim = async () => {
  const item = claimTarget.value
  if (!item || claimBusy.value) return

  claimBusy.value = true
  claimPending.value = true
  claimFeedback.value = null

  try {
    const body = new FormData()
    body.append('equipmentId', String(item.equipmentId))
    if (csrf.value?.name && csrf.value?.hash) {
      body.append(csrf.value.name, csrf.value.hash)
    }

    const response = await fetch(data.value.routes.claim, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })

    let payload = null
    try {
      payload = await response.json()
    } catch {
      payload = null
    }

    if (!response.ok || !payload?.ok) {
      claimFeedback.value = {
        type: 'error',
        message: payload?.error ?? 'No se pudo enviar el reclamo por WhatsApp.',
      }
      return
    }

    claimPending.value = false
    claimFeedback.value = {
      type: 'success',
      message: payload.message ?? 'Reclamo enviado por WhatsApp.',
      detail: payload.pilotMode === 'piloto'
        ? 'Se envió solo al teléfono piloto configurado, no al chofer real.'
        : null,
    }
    claimTarget.value = null
  } catch (error) {
    claimFeedback.value = {
      type: 'error',
      message: 'No se pudo completar la solicitud. Revisá la conexión e intentá de nuevo.',
    }
  } finally {
    claimBusy.value = false
  }
}

const statusOptions = computed(() => data.value.catalogs.statusOptions ?? [])
const sortOptions = computed(() => data.value.catalogs.sortOptions ?? [])
const branches = computed(() => data.value.catalogs.branches ?? [])
const types = computed(() => data.value.catalogs.types ?? [])

// Antigüedad: el peor caso (nunca leído) se distingue de "hace muchos días"
// porque para el operador son dos problemas distintos.
const statusFor = (item) => {
  if (!item.hasReading) return 'SIN_LECTURA'
  const days = Number(item.daysSinceLastReading ?? 0)
  if (days === 0) return 'HOY'
  if (days > 7) return 'ANTIGUO'
  if (days > 3) return 'REVISAR'
  return 'AL_DIA'
}

const antiquityClass = (item) => {
  const status = statusFor(item)
  if (status === 'SIN_LECTURA') return 'bg-danger-subtle text-danger-strong'
  if (status === 'ANTIGUO') return 'bg-danger-subtle text-danger-strong'
  if (status === 'REVISAR') return 'bg-warning-subtle text-warning-foreground'
  return 'bg-success-subtle text-success-strong'
}

const antiquityLabel = (item) => {
  if (!item.hasReading) return 'Sin lectura'
  const days = Number(item.daysSinceLastReading ?? 0)
  if (days === 0) return 'Hoy'
  return `hace ${days} ${days === 1 ? 'día' : 'días'}`
}

const kmLabel = (item) => (item.lastKm === null || item.lastKm === undefined ? '—' : formatNumberEs(item.lastKm, 0))

const readingLabel = (item) => {
  if (!item.lastReadingAt) return 'Nunca registrado'
  return String(item.lastReadingAt).replace('T', ' ').slice(0, 16)
}

const methodLabel = (item) => {
  if (!item.readingMethod) return 'Sin foto histórica'
  if (item.readingMethod === 'FOTO_IA_CONFIRMADA') return 'Foto · IA confirmada'
  if (item.readingMethod === 'FOTO_IA_CORREGIDA') return 'Foto · IA corregida'
  if (item.readingMethod === 'FOTO_MANUAL') return 'Foto · carga manual'
  if (item.readingMethod === 'FOTO_EVIDENCIA_DUDOSA') return 'Foto · IA sin odómetro, revisar'
  return 'Foto'
}
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Lecturas"
      title="Control de lecturas de kilometraje"
      description="Consultá la última lectura registrada de cada equipo y detectá cuáles tienen los registros más antiguos. Podés enviarle un recordatorio por WhatsApp al chofer cuando corresponda."
    >
      <template #actions>
        <a v-if="data.routes.quickReadings" :href="data.routes.quickReadings" :class="secondaryButton">
          Registrar lectura
        </a>
      </template>
    </PageHeading>

    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Resumen de lecturas">
      <div class="rounded-card bg-surface-raised p-5 shadow-card">
        <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Equipos</p>
        <p class="mt-2 text-3xl font-bold text-ink">{{ data.summary.total }}</p>
      </div>
      <div class="rounded-xl border border-danger/20 bg-danger-subtle p-5">
        <p class="text-xs font-semibold uppercase tracking-wide text-danger-strong">Sin lectura</p>
        <p class="mt-2 text-3xl font-bold text-danger-strong">{{ data.summary.sinLectura }}</p>
      </div>
      <div class="rounded-xl border border-warning/25 bg-warning-subtle p-5">
        <p class="text-xs font-semibold uppercase tracking-wide text-warning-foreground">Más de 7 días</p>
        <p class="mt-2 text-3xl font-bold text-warning-foreground">{{ data.summary.antiguos }}</p>
      </div>
      <div class="rounded-card bg-surface-raised p-5 shadow-card">
        <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">En esta página</p>
        <p class="mt-2 text-3xl font-bold text-ink">{{ data.results.length }}</p>
      </div>
    </section>

    <PanelCard v-if="data.aiQuality && data.aiQuality.total > 0" title="Calidad de lectura IA" class="mb-6">
      <div class="grid gap-4 sm:grid-cols-3">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Lecturas con foto</p>
          <p class="mt-2 text-2xl font-bold text-ink">{{ data.aiQuality.total }}</p>
        </div>
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Discrepancias IA</p>
          <p class="mt-2 text-2xl font-bold text-danger-strong">{{ data.aiQuality.discrepancies }}</p>
        </div>
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Tasa de discrepancia</p>
          <p class="mt-2 text-2xl font-bold text-ink">{{ data.aiQuality.rate }}%</p>
        </div>
      </div>
      <div v-if="data.aiQuality.byEquipment && data.aiQuality.byEquipment.length" class="mt-4">
        <p class="text-sm font-semibold text-ink">Equipos con más fallas (90 días)</p>
        <ul class="mt-2 space-y-1 text-sm text-ink-muted">
          <li v-for="item in data.aiQuality.byEquipment" :key="item.equipmentCode">
            <span class="font-semibold text-ink">{{ item.equipmentCode }}</span>
            · {{ item.discrepancies }} de {{ item.total }} lecturas ({{ item.rate }}%)
          </li>
        </ul>
      </div>
    </PanelCard>

    <PanelCard title="Buscar y filtrar" class="mb-6">
      <form method="get" :action="data.routes.index" class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-[minmax(15rem,1fr)_11rem_11rem_13rem_13rem_auto]">
        <FormField label="Equipo, patente, chasis o chofer" for-id="reading-control-search">
          <div class="relative">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ink-muted" aria-hidden="true" />
            <input
              id="reading-control-search"
              name="q"
              :value="data.filters.q"
              placeholder="Ej.: BEN4G47 o_PEREZ"
              :class="`${fieldClass} pl-9`"
            />
          </div>
        </FormField>

        <FormField label="Sucursal" for-id="reading-control-branch">
          <select id="reading-control-branch" name="sucursal_id" :class="fieldClass">
            <option value="">Todas</option>
            <option
              v-for="branch in branches"
              :key="branch.id"
              :value="branch.id"
              :selected="String(data.filters.branchId ?? '') === String(branch.id)"
            >
              {{ branch.name }}
            </option>
          </select>
        </FormField>

        <FormField label="Tipo de equipo" for-id="reading-control-type">
          <select id="reading-control-type" name="tipo_id" :class="fieldClass">
            <option value="">Todos</option>
            <option
              v-for="type in types"
              :key="type.id"
              :value="type.id"
              :selected="String(data.filters.typeId ?? '') === String(type.id)"
            >
              {{ type.name }}
            </option>
          </select>
        </FormField>

        <FormField label="Antigüedad" for-id="reading-control-filter">
          <select id="reading-control-filter" name="filter" :class="fieldClass">
            <option
              v-for="option in statusOptions"
              :key="option.key"
              :value="option.key"
              :selected="data.filters.filter === option.key"
            >
              {{ option.label }}
            </option>
          </select>
        </FormField>

        <FormField label="Orden" for-id="reading-control-sort">
          <select id="reading-control-sort" name="sort" :class="fieldClass">
            <option
              v-for="option in sortOptions"
              :key="option.key"
              :value="option.key"
              :selected="(data.filters.sort ?? 'age_asc') === option.key"
            >
              {{ option.label }}
            </option>
          </select>
        </FormField>

        <button type="submit" :class="primaryButton">Aplicar</button>
      </form>
    </PanelCard>

    <PanelCard title="Lecturas por equipo" :count="data.results.length" flush>
      <EmptyState
        v-if="data.results.length === 0"
        title="No hay equipos para estos filtros"
        description="Probá cambiando la antigüedad, la sucursal, el tipo o la búsqueda."
      />

      <template v-else>
        <div class="hidden overflow-x-auto md:block">
          <table class="ui-table w-full min-w-[64rem] text-left text-sm">
            <thead class="text-xs font-semibold text-ink-subtle">
              <tr>
                <th class="px-5 py-3">Equipo</th>
                <th class="px-5 py-3">Tipo</th>
                <th class="px-5 py-3">Sucursal</th>
                <th class="px-5 py-3">Chofer</th>
                <th class="px-5 py-3 text-right">Último KM</th>
                <th class="px-5 py-3">Última lectura</th>
                <th class="px-5 py-3">Antigüedad</th>
                <th class="px-5 py-3">Telemetría</th>
                <th class="px-5 py-3">Evidencia</th>
                <th class="px-5 py-3 text-right">Acción</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="item in data.results" :key="item.equipmentId" class="hover:bg-secondary-100/50">
                <td class="px-5 py-4">
                  <div class="font-semibold text-ink">{{ item.equipmentCode }}</div>
                  <div class="mt-1 text-xs text-ink-muted">{{ item.equipmentPlate || 'Sin patente' }}</div>
                </td>
                <td class="px-5 py-4 text-ink-muted">{{ item.typeName }}</td>
                <td class="px-5 py-4 text-ink-muted">{{ item.branchName || '—' }}</td>
                <td class="px-5 py-4">
                  <div class="font-medium text-ink">{{ item.driverName }}</div>
                  <div class="mt-1 text-xs text-ink-muted">{{ item.driverPhone || 'Sin teléfono' }}</div>
                </td>
                <td class="px-5 py-4 text-right font-medium text-ink">{{ kmLabel(item) }}</td>
                <td class="px-5 py-4 text-ink-muted">{{ readingLabel(item) }}</td>
                <td class="px-5 py-4">
                  <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="antiquityClass(item)">
                    {{ antiquityLabel(item) }}
                  </span>
                </td>
                <td class="px-5 py-4">
                  <template v-if="item.telemetryKm !== null && item.telemetryKm !== undefined">
                    <div class="font-medium text-ink">{{ formatNumberEs(item.telemetryKm, 0) }} km</div>
                    <div class="mt-1 text-xs text-ink-muted">
                      {{ item.telemetryObservedAt ? readingLabel({ lastReadingAt: item.telemetryObservedAt }) : 'Sin fecha' }}
                      <template v-if="item.telemetryProvider"> · {{ item.telemetryProvider }}</template>
                    </div>
                    <div class="mt-1 text-xs font-medium" :class="item.canAcceptTelemetry ? 'text-success-strong' : 'text-ink-muted'">
                      {{ telemetryStatusLabel(item) }}
                    </div>
                    <div v-if="item.telemetryMessage && !item.canAcceptTelemetry" class="mt-1 text-xs text-ink-muted">
                      {{ item.telemetryMessage }}
                    </div>
                  </template>
                  <span v-else class="text-xs text-ink-muted">{{ telemetryStatusLabel(item) }}</span>
                </td>
                <td class="px-5 py-4">
                  <button
                    v-if="item.evidenceUrl"
                    type="button"
                    class="font-semibold text-primary hover:underline"
                    @click="openEvidence(item)"
                  >
                    {{ methodLabel(item) }}
                  </button>
                  <span v-else class="text-xs text-ink-muted">{{ methodLabel(item) }}</span>
                </td>
                <td class="px-5 py-4 text-right">
                  <div class="flex flex-col items-end gap-2">
                    <button
                      v-if="canAcceptTelemetryRow(item)"
                      type="button"
                      :disabled="telemetryBusy"
                      :aria-label="`Aceptar kilometraje de telemetría para ${item.equipmentCode}`"
                      @click="openTelemetry(item)"
                      :class="secondaryButton">
                      Aceptar km telemetría
                    </button>
                    <button
                      v-if="canClaimRow(item)"
                      type="button"
                      :disabled="claimBusy"
                      :aria-label="`Reclamar por WhatsApp al chofer de ${item.equipmentCode}`"
                      @click="openClaim(item)"
                      :class="secondaryButton">
                      <ChatBubbleLeftEllipsisIcon class="size-4" aria-hidden="true" />
                      Reclamar por WhatsApp
                    </button>
                    <span v-else-if="claimAvailable" class="text-xs text-ink-muted">
                      {{ item.hasDriver ? (item.hasValidPhone ? 'Al día' : 'Sin teléfono') : 'Sin chofer' }}
                    </span>
                    <span v-else class="text-xs text-ink-muted">No disponible</span>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="divide-y divide-border-subtle md:hidden">
          <article v-for="item in data.results" :key="item.equipmentId" class="space-y-3 p-4">
            <div class="flex items-start justify-between gap-3">
              <div>
                <p class="font-semibold text-ink">{{ item.equipmentCode }}</p>
                <p class="mt-1 text-sm text-ink-muted">{{ item.equipmentPlate || 'Sin patente' }} · {{ item.typeName }}</p>
              </div>
              <span class="inline-flex shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold" :class="antiquityClass(item)">
                {{ antiquityLabel(item) }}
              </span>
            </div>
            <p class="text-sm text-ink-muted">Sucursal: {{ item.branchName || '—' }}</p>
            <p class="text-sm text-ink-muted">
              Chofer: {{ item.driverName }}<template v-if="item.driverPhone"> · {{ item.driverPhone }}</template>
            </p>
            <div class="flex flex-wrap items-center gap-2 text-sm">
              <ExclamationTriangleIcon v-if="!item.hasReading" class="size-4 text-danger" aria-hidden="true" />
              <ClockIcon v-else class="size-4 text-ink-muted" aria-hidden="true" />
              <span class="font-medium text-ink">{{ kmLabel(item) }} km</span>
              <span class="text-ink-muted">· {{ readingLabel(item) }}</span>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-surface-subtle px-3 py-2 text-sm">
              <span class="text-ink-muted">Telemetría</span>
              <span v-if="item.telemetryKm !== null && item.telemetryKm !== undefined" class="text-right">
                <span class="font-medium text-ink">{{ formatNumberEs(item.telemetryKm, 0) }} km</span>
                <span class="text-xs text-ink-muted"> · {{ telemetryStatusLabel(item) }}</span>
              </span>
              <span v-else class="text-xs text-ink-muted">{{ telemetryStatusLabel(item) }}</span>
            </div>
            <p v-if="item.telemetryMessage && !item.canAcceptTelemetry" class="text-xs text-ink-muted">
              {{ item.telemetryMessage }}
            </p>
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-surface-subtle px-3 py-2 text-sm">
              <span class="text-ink-muted">Evidencia</span>
              <button
                v-if="item.evidenceUrl"
                type="button"
                class="font-semibold text-primary hover:underline"
                @click="openEvidence(item)"
              >
                {{ methodLabel(item) }}
              </button>
              <span v-else class="text-xs text-ink-muted">{{ methodLabel(item) }}</span>
            </div>
            <a v-if="item.equipmentUrl" :href="item.equipmentUrl" :class="secondaryButton" class="w-full justify-center">
              Ver equipo
              <ArrowTopRightOnSquareIcon class="ml-2 size-4" aria-hidden="true" />
            </a>
            <button
              v-if="canAcceptTelemetryRow(item)"
              type="button"
              :disabled="telemetryBusy"
              @click="openTelemetry(item)"
              :class="[secondaryButton, 'w-full']">
              Aceptar km de telemetría
            </button>
            <button
              v-if="canClaimRow(item)"
              type="button"
              :disabled="claimBusy"
              @click="openClaim(item)"
              :class="[secondaryButton, 'w-full']">
              <ChatBubbleLeftEllipsisIcon class="size-4" aria-hidden="true" />
              Reclamar por WhatsApp
            </button>
            <p v-else-if="claimAvailable" class="text-center text-xs text-ink-muted">
              {{ item.hasDriver ? (item.hasValidPhone ? 'Al día' : 'Sin teléfono cargable') : 'Sin chofer asignado' }}
            </p>
          </article>
        </div>
      </template>

      <template v-if="data.pagination.totalPages > 1 || data.pagination.perPage" #footer>
        <PaginationBar :pagination="data.pagination" />
      </template>
    </PanelCard>

    <p class="mt-4 text-xs text-ink-subtle">
      <template v-if="claimAvailable || telemetryAvailable">
        Consultar lecturas no modifica datos. El reclamo por WhatsApp y la aceptación de telemetría solo se ejecutan cuando confirmás cada equipo.
      </template>
      <template v-else>
        Pantalla de consulta: no envía mensajes ni modifica datos. Las acciones no están disponibles en este momento.
      </template>
    </p>

    <p
      v-if="claimReason && !claimAvailable"
      class="mt-2 text-xs text-ink-muted"
    >
      {{ claimReason }}
    </p>

    <p
      v-if="telemetryAvailable"
      class="mt-2 text-xs text-ink-muted"
    >
      La aceptación de telemetría es manual: revisá el kilometraje y confirmá cada equipo. Se registra como lectura con origen TELEMETRÍA.
    </p>

    <p
      v-if="telemetryReason && !telemetryAvailable"
      class="mt-2 text-xs text-ink-muted"
    >
      {{ telemetryReason }}
    </p>

    <div
      v-if="claimFeedback"
      class="mt-4 flex items-start gap-3 rounded-lg border p-4 text-sm"
      :class="claimFeedback.type === 'success'
        ? 'border-success/30 bg-success-subtle text-success-strong'
        : 'border-danger/30 bg-danger-subtle text-danger-strong'"
      role="status"
      aria-live="polite"
    >
      <div class="flex-1">
        <p class="font-semibold">{{ claimFeedback.message }}</p>
        <p v-if="claimFeedback.detail" class="mt-1 text-xs">{{ claimFeedback.detail }}</p>
      </div>
      <button
        type="button"
        class="text-xs font-semibold underline"
        aria-label="Cerrar aviso"
        @click="claimFeedback = null"
      >
        Cerrar
      </button>
    </div>

    <div
      v-if="telemetryFeedback"
      class="mt-4 flex items-start gap-3 rounded-lg border p-4 text-sm"
      :class="telemetryFeedback.type === 'success'
        ? 'border-success/30 bg-success-subtle text-success-strong'
        : 'border-danger/30 bg-danger-subtle text-danger-strong'"
      role="status"
      aria-live="polite"
    >
      <div class="flex-1">
        <p class="font-semibold">{{ telemetryFeedback.message }}</p>
        <p v-if="telemetryFeedback.detail" class="mt-1 text-xs">{{ telemetryFeedback.detail }}</p>
      </div>
      <button
        type="button"
        class="text-xs font-semibold underline"
        aria-label="Cerrar aviso de telemetría"
        @click="telemetryFeedback = null"
      >
        Cerrar
      </button>
    </div>

    <Teleport to="body">
      <div
        v-if="evidenceTarget"
        class="fixed inset-0 z-50 flex items-center justify-center bg-ink/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reading-evidence-title"
        @click.self="closeEvidence"
      >
        <div class="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-card bg-surface-raised p-5 shadow-xl">
          <div class="flex items-start justify-between gap-4">
            <div>
              <h2 id="reading-evidence-title" class="text-lg font-semibold text-ink">Evidencia de lectura</h2>
              <p class="mt-1 text-sm text-ink-muted">{{ evidenceTarget.equipmentCode }} · {{ readingLabel(evidenceTarget) }}</p>
            </div>
            <button type="button" :class="secondaryButton" @click="closeEvidence">Cerrar</button>
          </div>
          <img
            :src="evidenceTarget.evidenceUrl"
            :alt="`Evidencia de lectura de ${evidenceTarget.equipmentCode}`"
            class="mt-5 max-h-[60vh] w-full rounded-xl bg-surface-subtle object-contain"
          />
          <dl class="mt-4 grid gap-3 rounded-lg bg-surface-subtle p-4 text-sm sm:grid-cols-2">
            <div><dt class="text-ink-muted">Método</dt><dd class="font-semibold text-ink">{{ methodLabel(evidenceTarget) }}</dd></div>
            <div><dt class="text-ink-muted">Kilometraje confirmado</dt><dd class="font-semibold text-ink">{{ kmLabel(evidenceTarget) }} km</dd></div>
            <div v-if="evidenceTarget.aiDetectedKm !== null && evidenceTarget.aiDetectedKm !== undefined"><dt class="text-ink-muted">IA detectó</dt><dd class="font-semibold text-ink">{{ formatNumberEs(evidenceTarget.aiDetectedKm, 0) }} km<span v-if="evidenceTarget.readingMethod === 'FOTO_IA_CORREGIDA'" class="ml-1 text-xs font-semibold text-danger-strong">(descartado)</span></dd></div>
            <div v-if="evidenceTarget.aiConfidence !== null && evidenceTarget.aiConfidence !== undefined"><dt class="text-ink-muted">Confianza IA</dt><dd class="font-semibold text-ink">{{ Math.round(Number(evidenceTarget.aiConfidence) * 100) }}%</dd></div>
          </dl>
          <div v-if="evidenceTarget.canReview" class="mt-4 rounded-2xl bg-surface-subtle p-4">
            <h3 class="text-sm font-semibold text-ink">Revisar detección de IA</h3>
            <form :action="evidenceTarget.reviewUrl" method="post" class="mt-3 grid gap-3 sm:grid-cols-2">
              <input type="hidden" :name="data.csrf.name" :value="data.csrf.hash">
              <label class="block text-sm">
                <span class="mb-1 block font-semibold text-ink">Motivo</span>
                <select name="motivo" required :class="fieldClass">
                  <option v-for="reason in data.catalogs.reviewReasons" :key="reason.value" :value="reason.value">{{ reason.label }}</option>
                </select>
              </label>
              <label class="block text-sm">
                <span class="mb-1 block font-semibold text-ink">Observación</span>
                <input name="observacion" maxlength="255" :class="fieldClass" placeholder="Opcional, salvo Otro motivo">
              </label>
              <button type="submit" :class="primaryButton" class="sm:col-span-2">Marcar como revisada</button>
            </form>
          </div>
          <div v-else-if="evidenceTarget.evidenceReviewedAt" class="mt-4 rounded-2xl bg-surface-subtle p-4 text-sm">
            <p class="font-semibold text-ink">Revisada por {{ evidenceTarget.evidenceReviewedByName || 'un usuario' }} el {{ format.formatDateTime(evidenceTarget.evidenceReviewedAt) }}</p>
            <p class="mt-1 text-ink-muted">Motivo: {{ evidenceTarget.evidenceReviewReason || '-' }}</p>
            <p v-if="evidenceTarget.evidenceReviewObservation" class="mt-1 text-ink-muted">{{ evidenceTarget.evidenceReviewObservation }}</p>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- El diálogo se teletransporta a <body>: el <main> del shell conserva
      `transform: translateY(0)` de la animación de entrada y eso lo convierte
      en containing block de `position: fixed`. Sin Teleport, el overlay se
      posiciona respecto de la página y no del viewport. -->
    <Teleport to="body">
      <div
        v-if="claimTarget"
        class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reading-control-claim-title"
        @click.self="closeClaim"
      >
        <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-card bg-surface-raised p-5 shadow-xl">
          <h2 id="reading-control-claim-title" class="text-lg font-semibold text-ink">
            {{ confirmLabel(claimTarget) }}
          </h2>
          <p class="mt-1 text-sm text-ink-muted">
            Se va a enviar un recordatorio por WhatsApp al chofer asignado con un enlace para cargar la lectura.
          </p>

          <dl class="mt-4 space-y-2 rounded-lg bg-surface-subtle p-4 text-sm">
            <div
              v-for="detail in claimDetails(claimTarget)"
              :key="detail.label"
              class="flex items-baseline justify-between gap-4"
            >
              <dt class="text-ink-muted">{{ detail.label }}</dt>
              <dd class="text-right font-medium text-ink">{{ detail.value }}</dd>
            </div>
          </dl>

          <p
            v-if="claimFeedback && claimFeedback.type === 'error'"
            class="mt-3 rounded-lg border border-danger/30 bg-danger-subtle p-3 text-sm text-danger-strong"
            role="alert"
          >
            {{ claimFeedback.message }}
          </p>

          <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" :class="secondaryButton" :disabled="claimBusy" @click="closeClaim">
              Cancelar
            </button>
            <button
              type="button"
              :class="primaryButton"
              :disabled="claimBusy"
              @click="sendClaim"
            >
              <span v-if="claimPending" class="inline-flex items-center gap-2">
                <span class="size-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true" />
                Enviando…
              </span>
              <span v-else>Enviar WhatsApp</span>
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <Teleport to="body">
      <div
        v-if="telemetryTarget"
        class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reading-control-telemetry-title"
        @click.self="closeTelemetry"
      >
        <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-card bg-surface-raised p-5 shadow-xl">
          <h2 id="reading-control-telemetry-title" class="text-lg font-semibold text-ink">
            Aceptar lectura desde telemetría
          </h2>
          <p class="mt-1 text-sm text-ink-muted">
            Se va a registrar una lectura nueva con el kilometraje de la telemetría, actualizar el odómetro y reevaluar el plan preventivo.
          </p>

          <dl class="mt-4 space-y-2 rounded-lg bg-surface-subtle p-4 text-sm">
            <div
              v-for="detail in telemetryDetails(telemetryTarget)"
              :key="detail.label"
              class="flex items-baseline justify-between gap-4"
            >
              <dt class="text-ink-muted">{{ detail.label }}</dt>
              <dd class="text-right font-medium text-ink">{{ detail.value }}</dd>
            </div>
          </dl>

          <p
            v-if="telemetryFeedback && telemetryFeedback.type === 'error'"
            class="mt-3 rounded-lg border border-danger/30 bg-danger-subtle p-3 text-sm text-danger-strong"
            role="alert"
          >
            {{ telemetryFeedback.message }}
          </p>

          <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" :class="secondaryButton" :disabled="telemetryBusy" @click="closeTelemetry">
              Cancelar
            </button>
            <button
              type="button"
              :class="primaryButton"
              :disabled="telemetryBusy"
              @click="sendTelemetry"
            >
              <span v-if="telemetryPending" class="inline-flex items-center gap-2">
                <span class="size-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true" />
                Aceptando…
              </span>
              <span v-else>Aceptar km de telemetría</span>
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
