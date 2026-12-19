<script setup>
import { computed, ref } from 'vue'
import {
  ArrowTopRightOnSquareIcon,
  CalendarDaysIcon,
  ExclamationTriangleIcon,
  MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'
import EmptyState from './components/EmptyState.vue'
import FormField from './components/FormField.vue'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import StatusBadge from './components/StatusBadge.vue'
import EditExpirationModal from './components/EditExpirationModal.vue'
import FilterChip from '../../components/ui/FilterChip.vue'
import RenewExpirationModal from './components/RenewExpirationModal.vue'
import CsrfInput from './components/CsrfInput.vue'
import { fieldClass, formatDateDmy, primaryButton, secondaryButton } from './helpers.js'

const props = defineProps({ data: { type: Object, required: true } })
const data = computed(() => ({
  ...props.data,
  items: props.data.items ?? [],
  regularizations: props.data.regularizations ?? [],
  branches: props.data.branches ?? [],
  expirationTypes: props.data.expirationTypes ?? [],
  summary: props.data.summary ?? { total: 0, overdue: 0, next7: 0, next30: 0 },
  filters: props.data.filters ?? { subject: 'TODOS', status: 'todos', branchId: '', expirationTypeId: '', q: '' },
}))

// Píldoras por estado: conservan sujeto, documentación, sucursal y búsqueda.
const statusChips = computed(() => {
  const { filters, summary, routes } = data.value
  const href = (status) => {
    const query = new URLSearchParams()
    if (filters.q) query.set('q', filters.q)
    if (filters.subject && filters.subject !== 'TODOS') query.set('tipo', filters.subject)
    if (filters.expirationTypeId) query.set('tipo_vencimiento_id', filters.expirationTypeId)
    if (filters.branchId) query.set('sucursal_id', filters.branchId)
    if (status !== 'todos') query.set('estado', status)
    const text = query.toString()
    return text ? `${routes.index}?${text}` : routes.index
  }
  return [
    ['Todos', 'todos', summary.total], ['Vencidos', 'vencidos', summary.overdue],
    ['Próximos 7 días', '7', summary.next7], ['Próximos 30 días', '30', summary.next30],
  ].map(([label, status, count]) => ({ label, count, href: href(status), active: (filters.status || 'todos') === status }))
})

const daysLabel = (days) => {
  const value = Number(days)
  if (value < 0) return `Venció hace ${Math.abs(value)} día${Math.abs(value) === 1 ? '' : 's'}`
  if (value === 0) return 'Vence hoy'
  return `Vence en ${value} día${value === 1 ? '' : 's'}`
}

const statusFor = (item) => item.status || (Number(item.daysUntil) < 0 ? 'VENCIDO' : 'AL_DIA')

const renewingExpiration = ref(null)
const editingExpiration = ref(null)
const returnTo = `${window.location.pathname}${window.location.search}`
const canRenew = (item) => item.subjectType === 'EQUIPO'
  ? Boolean(data.value.canEditEquipment)
  : Boolean(data.value.canEditEmployees)

const canEdit = canRenew

const openRenew = (item) => {
  renewingExpiration.value = item
}

const closeRenew = () => {
  renewingExpiration.value = null
}

const openEdit = (item) => {
  editingExpiration.value = item
}

const closeEdit = () => {
  editingExpiration.value = null
}
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Gestión"
      title="Próximos vencimientos"
      description="Controlá en una sola pantalla la documentación y vencimientos de equipos, camiones, empleados y choferes."
    >
      <template #actions>
        <a v-if="data.canManageTypes" :href="data.routes.types" :class="secondaryButton">
          <CalendarDaysIcon class="mr-2 size-5" aria-hidden="true" />
          Tipos de vencimiento
        </a>
      </template>
    </PageHeading>

    <nav aria-label="Vencimientos por estado" class="-mx-1 mb-4 flex gap-2 overflow-x-auto px-1 pb-2 pt-1 [scrollbar-width:none]">
      <FilterChip v-for="chip in statusChips" :key="chip.label" :label="chip.label" :count="chip.count" :href="chip.href" :active="chip.active" />
    </nav>

    <PanelCard title="Filtrar vencimientos" class="mb-6">
      <form method="get" :action="data.routes.index" class="grid gap-3 lg:grid-cols-[minmax(15rem,1fr)_10rem_13rem_11rem_13rem_auto] lg:items-end">
        <FormField label="Equipo, patente, empleado o tipo" for-id="expiration-search">
          <div class="relative">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ink-muted" aria-hidden="true" />
            <input
              id="expiration-search"
              name="q"
              :value="data.filters.q"
              placeholder="Ej.: BEN4G47, seguro o Ariel"
              :class="`${fieldClass} pl-9`"
            />
          </div>
        </FormField>

        <FormField label="Sujeto" for-id="expiration-subject">
          <select id="expiration-subject" name="tipo" :class="fieldClass">
            <option v-if="data.canSeeEquipment && data.canSeeEmployees" value="TODOS" :selected="data.filters.subject === 'TODOS'">Todos</option>
            <option v-if="data.canSeeEquipment" value="EQUIPO" :selected="data.filters.subject === 'EQUIPO'">Equipos</option>
            <option v-if="data.canSeeEmployees" value="EMPLEADO" :selected="data.filters.subject === 'EMPLEADO'">Empleados</option>
          </select>
        </FormField>

        <FormField label="Documentación" for-id="expiration-document-type">
          <select id="expiration-document-type" name="tipo_vencimiento_id" :class="fieldClass">
            <option value="">Todos los documentos</option>
            <option
              v-for="type in data.expirationTypes"
              :key="type.id"
              :value="type.id"
              :selected="String(data.filters.expirationTypeId) === String(type.id)"
            >
              {{ type.name }}
            </option>
          </select>
        </FormField>

        <FormField label="Estado" for-id="expiration-status">
          <select id="expiration-status" name="estado" :class="fieldClass">
            <option value="todos" :selected="data.filters.status === 'todos'">Todos</option>
            <option value="vencidos" :selected="data.filters.status === 'vencidos'">Vencidos</option>
            <option value="7" :selected="data.filters.status === '7'">Próximos 7 días</option>
            <option value="15" :selected="data.filters.status === '15'">Próximos 15 días</option>
            <option value="30" :selected="data.filters.status === '30'">Próximos 30 días</option>
            <option value="vigentes" :selected="data.filters.status === 'vigentes'">Más de 30 días</option>
          </select>
        </FormField>

        <FormField label="Sucursal" for-id="expiration-branch">
          <select id="expiration-branch" name="sucursal_id" :class="fieldClass">
            <option value="">Todas</option>
            <option
              v-for="branch in data.branches"
              :key="branch.id"
              :value="branch.id"
              :selected="String(data.filters.branchId) === String(branch.id)"
            >
              {{ branch.name }}
            </option>
          </select>
        </FormField>

        <button type="submit" :class="primaryButton">Buscar</button>
      </form>
    </PanelCard>

    <PanelCard
      v-if="data.canEditEquipment && data.regularizations.length > 0"
      title="Regularizaciones pendientes"
      :count="data.regularizations.length"
      class="mb-6"
    >
      <p class="mb-4 text-sm text-ink-muted">
        Propuestas enviadas por choferes desde el WhatsApp de vencimientos. Al aprobar se aplica la nueva
        vigencia (la anterior queda en el historial); al rechazar, el vencimiento vuelve a avisarse.
      </p>
      <div class="divide-y divide-border-subtle">
        <article v-for="regularization in data.regularizations" :key="regularization.id" class="space-y-3 py-4 first:pt-0 last:pb-0">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <p class="font-semibold text-ink">{{ regularization.equipment }} <span class="font-normal text-ink-muted">· {{ regularization.typeName }}</span></p>
              <p class="mt-1 text-sm text-ink">
                Vigente: <strong>{{ formatDateDmy(regularization.currentExpiresAt) }}</strong>
                → Propuesto: <strong>{{ formatDateDmy(regularization.proposedExpiresAt) }}</strong>
              </p>
            </div>
            <span class="rounded-pill bg-warning-subtle px-3 py-1 text-xs font-semibold text-warning-foreground">Pendiente de revisión</span>
          </div>

          <div class="grid gap-1 text-sm text-ink-muted sm:grid-cols-2">
            <p>Emisión propuesta: {{ regularization.issuedAt ? formatDateDmy(regularization.issuedAt) : '—' }}</p>
            <p>N.º de documento: {{ regularization.documentNumber || '—' }}</p>
            <p>Chofer: {{ regularization.driverName || '—' }}</p>
            <p>Fecha de propuesta: {{ regularization.proposedOn ? formatDateDmy(regularization.proposedOn) : '—' }}</p>
          </div>

          <ul v-if="regularization.warnings && regularization.warnings.length > 0" class="space-y-1 rounded-2xl bg-warning-subtle px-4 py-3 text-sm text-warning-foreground">
            <li v-for="(warning, index) in regularization.warnings" :key="index">⚠️ {{ warning }}</li>
          </ul>
          <p v-if="regularization.conditionalDeadline" class="text-sm text-warning-foreground">
            Plazo condicional leído en el documento: {{ formatDateDmy(regularization.conditionalDeadline) }}
          </p>

          <div class="flex flex-wrap items-center gap-2">
            <a
              v-if="regularization.hasAttachment && regularization.attachmentUrl"
              :href="regularization.attachmentUrl"
              target="_blank"
              rel="noopener"
              :class="secondaryButton"
            >
              Ver foto del comprobante
            </a>
            <span v-else class="text-sm text-ink-muted">Sin foto adjunta</span>
          </div>

          <div class="grid gap-3 lg:grid-cols-[auto_1fr_auto] lg:items-end">
            <form method="post" :action="regularization.approveUrl">
              <CsrfInput :csrf="data.csrf" />
              <input type="hidden" name="return_to" :value="returnTo" />
              <button type="submit" :class="primaryButton">Aprobar y aplicar</button>
            </form>
            <form method="post" :action="regularization.rejectUrl" class="flex flex-wrap items-end gap-2">
              <CsrfInput :csrf="data.csrf" />
              <input type="hidden" name="return_to" :value="returnTo" />
              <label class="min-w-56 flex-1 text-sm font-semibold text-ink">
                Motivo del rechazo
                <input name="motivo" required maxlength="500" placeholder="Motivo obligatorio" :class="`${fieldClass} mt-1 font-normal`" />
              </label>
              <button type="submit" :class="secondaryButton">Rechazar</button>
            </form>
          </div>
        </article>
      </div>
    </PanelCard>

    <PanelCard title="Vencimientos" :count="data.items.length" flush>
      <EmptyState
        v-if="data.items.length === 0"
        title="No hay vencimientos para estos filtros"
        description="Probá cambiando el período, el sujeto, la documentación o la sucursal."
      />

      <template v-else>
        <div class="hidden overflow-x-auto md:block">
          <table class="ui-table w-full min-w-[64rem] text-left text-sm">
            <thead class="text-xs font-semibold text-ink-subtle">
              <tr>
                <th class="px-5 py-3">Sujeto</th>
                <th class="px-5 py-3">Vencimiento</th>
                <th class="px-5 py-3">Fecha</th>
                <th class="px-5 py-3">Situación</th>
                <th class="px-5 py-3">Sucursal</th>
                <th class="px-5 py-3">Documento</th>
                <th class="px-5 py-3 text-right">Acción</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="item in data.items" :key="item.id" class="hover:bg-secondary-100/50">
                <td class="px-5 py-4">
                  <div class="font-semibold text-ink">{{ item.subjectName }}</div>
                  <div class="mt-1 text-xs text-ink-muted">{{ item.subjectType === 'EQUIPO' ? 'Equipo / móvil' : 'Empleado / chofer' }}</div>
                </td>
                <td class="px-5 py-4">
                  <div class="font-medium text-ink">{{ item.typeName }}</div>
                  <div v-if="item.notes" class="mt-1 max-w-xs truncate text-xs text-ink-muted">{{ item.notes }}</div>
                </td>
                <td class="px-5 py-4 font-medium text-ink">{{ formatDateDmy(item.expiresAt) }}</td>
                <td class="px-5 py-4">
                  <div class="flex flex-col items-start gap-1.5">
                    <StatusBadge :status="statusFor(item)" />
                    <span
                      class="text-xs font-medium"
                      :class="Number(item.daysUntil) < 0 ? 'text-danger-strong' : Number(item.daysUntil) <= 7 ? 'text-warning-foreground' : 'text-ink-muted'"
                    >
                      {{ daysLabel(item.daysUntil) }}
                    </span>
                  </div>
                </td>
                <td class="px-5 py-4 text-ink-muted">{{ item.branchName || '—' }}</td>
                <td class="px-5 py-4 text-ink-muted">{{ item.documentNumber || '—' }}</td>
                <td class="px-5 py-4 text-right">
                  <div class="flex flex-wrap justify-end gap-2">
                    <button
                      v-if="canEdit(item)"
                      type="button"
                      :class="secondaryButton"
                      class="whitespace-nowrap"
                      @click="openEdit(item)"
                    >
                      Editar
                    </button>
                    <button
                      v-if="canRenew(item)"
                      type="button"
                      :class="primaryButton"
                      class="whitespace-nowrap"
                      @click="openRenew(item)"
                    >
                      Renovar
                    </button>
                    <a :href="item.subjectUrl" :class="secondaryButton" class="whitespace-nowrap">
                      Ver ficha
                      <ArrowTopRightOnSquareIcon class="ml-2 size-4" aria-hidden="true" />
                    </a>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="divide-y divide-border-subtle md:hidden">
          <article v-for="item in data.items" :key="item.id" class="space-y-3 p-4">
            <div class="flex items-start justify-between gap-3">
              <div>
                <p class="font-semibold text-ink">{{ item.subjectName }}</p>
                <p class="mt-1 text-sm text-ink-muted">{{ item.typeName }}</p>
              </div>
              <StatusBadge :status="statusFor(item)" />
            </div>
            <div class="flex items-center gap-2 text-sm">
              <ExclamationTriangleIcon v-if="Number(item.daysUntil) < 0" class="size-4 text-danger" aria-hidden="true" />
              <CalendarDaysIcon v-else class="size-4 text-ink-muted" aria-hidden="true" />
              <span :class="Number(item.daysUntil) < 0 ? 'font-semibold text-danger-strong' : 'text-ink-muted'">
                {{ formatDateDmy(item.expiresAt) }} · {{ daysLabel(item.daysUntil) }}
              </span>
            </div>
            <p v-if="item.branchName" class="text-xs text-ink-muted">Sucursal: {{ item.branchName }}</p>
            <div class="grid gap-2 sm:grid-cols-3">
              <button
                v-if="canEdit(item)"
                type="button"
                :class="secondaryButton"
                class="w-full justify-center"
                @click="openEdit(item)"
              >
                Editar
              </button>
              <button
                v-if="canRenew(item)"
                type="button"
                :class="primaryButton"
                class="w-full justify-center"
                @click="openRenew(item)"
              >
                Renovar
              </button>
              <a :href="item.subjectUrl" :class="secondaryButton" class="w-full justify-center">
                Ver ficha
                <ArrowTopRightOnSquareIcon class="ml-2 size-4" aria-hidden="true" />
              </a>
            </div>
          </article>
        </div>
      </template>
    </PanelCard>

    <RenewExpirationModal
      v-if="renewingExpiration"
      :expiration="renewingExpiration"
      :csrf="data.csrf"
      :return-to="returnTo"
      @close="closeRenew"
    />

    <EditExpirationModal
      v-if="editingExpiration"
      :expiration="editingExpiration"
      :csrf="data.csrf"
      :return-to="returnTo"
      @close="closeEdit"
    />
  </div>
</template>
