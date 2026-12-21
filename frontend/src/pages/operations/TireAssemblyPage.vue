<script setup>
import { computed, reactive, ref } from 'vue'
import { ArrowTopRightOnSquareIcon, WrenchScrewdriverIcon } from '@heroicons/vue/20/solid'
import AutocompleteSelect from './components/AutocompleteSelect.vue'
import CsrfInput from './components/CsrfInput.vue'
import FormField from './components/FormField.vue'
import PageHeading from './components/PageHeading.vue'
import { fieldClass, formatKilometers, primaryButton, secondaryButton } from './helpers.js'
import { tireStatusTone } from './tireStatus.js'

const props = defineProps({ data: { type: Object, required: true } })

const old = computed(() => props.data.oldInput ?? {})
const camiones = computed(() => props.data.camiones ?? [])
const unidades = computed(() => props.data.unidades ?? [])
const disponibles = computed(() => props.data.disponibles ?? [])
const selectedId = computed(() => props.data.selectedTractorId ?? null)
const canOperate = computed(() => Boolean(props.data.canOperate))
const hasTrailer = computed(() => unidades.value.some((unit) => Boolean(unit.isTrailer)))
const axleCounts = Array.from({ length: 10 }, (_, index) => index + 1)

const tireOptions = computed(() => disponibles.value.map((tire) => ({
  value: tire.id,
  label: `${tire.number} · ${tire.statusLabel} · ${tire.branchName}`,
})))

const defaultType = (unit, axle) => {
  if (unit.isTrailer) return 'DOBLE'
  return axle === 1 ? 'SIMPLE' : 'DOBLE'
}

const newEditor = (unit) => {
  const layout = unit.layout ?? {}
  const count = Math.max(1, Math.min(10, Object.keys(layout).length || 3))
  const types = {}
  for (let axle = 1; axle <= count; axle++) {
    types[axle] = layout[axle] ?? defaultType(unit, axle)
  }
  return { count, types }
}

const unitKm = reactive({})
const configOpen = reactive({})
const configEditors = reactive({})

for (const unit of unidades.value) {
  const hasOldKm = String(old.value.equipo_id ?? '') === String(unit.id)
    && old.value.km !== undefined && old.value.km !== ''
  const preloadKm = unit.readingFromTractor
    ? unit.readingKm
    : (unit.readingKm ?? unit.kmActual)
  unitKm[unit.id] = hasOldKm
    ? String(old.value.km)
    : (preloadKm !== null && preloadKm !== undefined ? String(preloadKm) : '')
  configEditors[unit.id] = newEditor(unit)
  configOpen[unit.id] = false
}

const assignTarget = ref(null)
const assignTire = ref('')
const assignKm = ref('')

const reopenRejectedForm = () => {
  const source = old.value
  if (!source.equipo_id) return
  const unit = unidades.value.find((item) => String(item.id) === String(source.equipo_id))
  if (!unit) return

  if (source.neumatico_id && source.eje && source.lado && source.lugar) {
    const position = (unit.positions ?? []).find((item) => String(item.eje) === String(source.eje)
      && String(item.lado) === String(source.lado)
      && String(item.lugar) === String(source.lugar))
    if (position) {
      assignTarget.value = { unit, position }
      assignTire.value = String(source.neumatico_id)
      assignKm.value = source.km ?? unitKm[unit.id] ?? ''
      return
    }
  }

  if (source.cantidad_ejes) {
    const count = Math.max(1, Math.min(10, Number(source.cantidad_ejes) || 1))
    const types = {}
    for (let axle = 1; axle <= count; axle++) {
      types[axle] = source[`tipo_eje_${axle}`] ?? configEditors[unit.id]?.types[axle] ?? defaultType(unit, axle)
    }
    configEditors[unit.id] = { count, types }
    configOpen[unit.id] = true
  }
}
reopenRejectedForm()

const layoutEntries = (layout) => Object.entries(layout ?? {}).map(([axle, type]) => ({
  axle: Number(axle),
  type,
  label: type === 'SIMPLE' ? 'Simple' : 'Doble',
}))

const openConfigEditor = (unit) => {
  if (!configEditors[unit.id]) configEditors[unit.id] = newEditor(unit)
  configOpen[unit.id] = true
}

const closeConfigEditor = (unit) => {
  configOpen[unit.id] = false
}

const setAxleCount = (unit, editor, value) => {
  const count = Number(value)
  editor.count = count
  for (let axle = 1; axle <= 10; axle++) {
    if (axle > count) delete editor.types[axle]
    else if (!editor.types[axle]) editor.types[axle] = defaultType(unit, axle)
  }
}

const openAssign = (unit, position) => {
  assignTarget.value = { unit, position }
  assignTire.value = ''
  const fallbackKm = unit.readingFromTractor
    ? unit.readingKm
    : (unit.readingKm ?? unit.kmActual)
  assignKm.value = unitKm[unit.id] !== undefined && unitKm[unit.id] !== ''
    ? String(unitKm[unit.id])
    : (fallbackKm !== null && fallbackKm !== undefined ? String(fallbackKm) : '')
}

const closeAssign = () => {
  assignTarget.value = null
}

const canAssign = (unit, position) => canOperate.value
  && Boolean(unit.canRegisterReading)
  && position.withinLayout
  && !position.occupied
</script>

<template>
  <div class="space-y-6">
    <PageHeading
      eyebrow="Neumáticos"
      title="Armado del camión"
      description="Asigná neumáticos a las posiciones libres del camión y de sus semis vigentes."
    >
      <template #actions>
        <a :href="data.urls.registry" :class="secondaryButton">Padrón</a>
      </template>
    </PageHeading>

    <p v-if="camiones.length === 0" class="rounded-card bg-surface-raised p-5 text-sm text-ink-muted shadow-card">
      No hay camiones activos en tus sucursales para armar.
    </p>

    <form
      v-else
      method="get"
      :action="data.urls.index"
      class="grid gap-3 rounded-card bg-surface-raised p-4 shadow-card sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end sm:p-5"
      aria-label="Elegir camión"
    >
      <label>
        <span class="mb-1.5 block text-sm font-semibold text-ink">Camión</span>
        <select name="camion" required :class="fieldClass">
          <option value="" disabled :selected="selectedId === null">Elegí un camión</option>
          <option
            v-for="camion in camiones"
            :key="camion.id"
            :value="camion.id"
            :selected="String(camion.id) === String(selectedId)"
          >
            {{ camion.label }}
          </option>
        </select>
      </label>
      <button type="submit" :class="primaryButton">Ver armado</button>
    </form>

    <p v-if="camiones.length > 0 && selectedId === null" class="text-sm text-ink-muted">
      Elegí un camión y presioná «Ver armado» para ver sus posiciones.
    </p>

    <template v-if="selectedId !== null && unidades.length > 0">
      <p
        v-if="!hasTrailer"
        class="rounded-card bg-surface-raised px-4 py-3 text-sm text-ink-muted shadow-card"
      >
        Sin semirremolque enganchado.
      </p>

      <p
        v-if="canOperate && disponibles.length === 0"
        class="rounded-card bg-surface-raised px-4 py-3 text-sm text-ink-muted shadow-card"
      >
        No hay neumáticos disponibles para asignar en tus sucursales.
      </p>

      <section
        v-for="unit in unidades"
        :key="unit.id"
        class="rounded-card bg-surface-raised p-4 shadow-card sm:p-5"
        :aria-labelledby="`tire-unit-${unit.id}`"
      >
        <header class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="text-xs font-semibold uppercase tracking-wide text-primary">{{ unit.isTrailer ? 'Semi' : 'Camión' }}</p>
            <h2 :id="`tire-unit-${unit.id}`" class="break-words text-lg font-bold text-ink">{{ unit.label }}</h2>
            <p class="mt-1 text-sm text-ink-muted">
              <template v-if="unit.branchName">{{ unit.branchName }} · </template>
              Km actual: {{ formatKilometers(unit.kmActual) }}
            </p>
          </div>
          <span
            :class="unit.configured ? 'bg-success-soft text-success-strong' : 'bg-warning-subtle text-warning-strong'"
            class="rounded-full px-2.5 py-1 text-xs font-semibold"
          >
            {{ unit.configured ? 'Configuración guardada' : 'Configuración sugerida (sin guardar)' }}
          </span>
        </header>

        <div class="mt-3 flex flex-wrap gap-2 text-xs text-ink-muted">
          <span
            v-for="entry in layoutEntries(unit.layout)"
            :key="entry.axle"
            class="rounded-md bg-surface-muted px-2 py-1"
          >
            Eje {{ entry.axle }}: {{ entry.label }}
          </span>
        </div>

        <div class="mt-4 grid gap-4 sm:grid-cols-[minmax(0,16rem)_auto] sm:items-end">
          <FormField
            :label="unit.readingFromTractor ? 'Km del camión' : 'Km de la unidad'"
            :for-id="`tire-unit-km-${unit.id}`"
            :hint="unit.readingFromTractor ? 'El semi no tiene odómetro propio: la lectura se registra en el camión al asignar.' : 'Se usa al asignar en esta unidad.'"
          >
            <input
              :id="`tire-unit-km-${unit.id}`"
              v-model="unitKm[unit.id]"
              type="number"
              inputmode="numeric"
              min="0"
              step="1"
              :disabled="!unit.canRegisterReading"
              :class="fieldClass"
            />
          </FormField>
          <button
            v-if="canOperate"
            type="button"
            :class="secondaryButton"
            @click="openConfigEditor(unit)"
          >
            <WrenchScrewdriverIcon class="mr-1.5 size-4" aria-hidden="true" />
            Configurar ejes
          </button>
        </div>

        <p v-if="!unit.canRegisterReading" class="mt-3 rounded-md bg-warning-subtle px-3 py-2 text-sm text-warning-strong">
          Esta unidad no controla km y no hay un camión donde registrar la lectura: no se puede asignar.
        </p>

        <form
          v-if="configOpen[unit.id] && canOperate && configEditors[unit.id]"
          method="post"
          :action="data.urls.configure"
          class="mt-4 grid gap-4 rounded-card border border-border-subtle p-4"
          :aria-label="`Configurar ejes de ${unit.label}`"
        >
          <CsrfInput :csrf="data.csrf" />
          <input type="hidden" name="camion_id" :value="selectedId ?? ''" />
          <input type="hidden" name="equipo_id" :value="unit.id" />
          <FormField label="Cantidad de ejes" :for-id="`tire-config-count-${unit.id}`">
            <select
              :id="`tire-config-count-${unit.id}`"
              name="cantidad_ejes"
              :value="configEditors[unit.id].count"
              :class="fieldClass"
              @change="setAxleCount(unit, configEditors[unit.id], $event.target.value)"
            >
              <option v-for="count in axleCounts" :key="count" :value="count">{{ count }}</option>
            </select>
          </FormField>
          <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <FormField
              v-for="axle in configEditors[unit.id].count"
              :key="axle"
              :label="`Eje ${axle}`"
              :for-id="`tire-config-axle-${unit.id}-${axle}`"
            >
              <select
                :id="`tire-config-axle-${unit.id}-${axle}`"
                :name="`tipo_eje_${axle}`"
                v-model="configEditors[unit.id].types[axle]"
                :class="fieldClass"
              >
                <option value="SIMPLE">Simple</option>
                <option value="DOBLE">Doble</option>
              </select>
            </FormField>
          </div>
          <div class="flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-3">
            <button type="button" :class="secondaryButton" @click="closeConfigEditor(unit)">Cancelar</button>
            <button type="submit" :class="primaryButton">Guardar ejes</button>
          </div>
        </form>

        <div class="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3" :aria-label="`Posiciones de ${unit.label}`">
          <article
            v-for="position in unit.positions"
            :key="`${position.eje}-${position.lado}-${position.lugar}`"
            class="rounded-card border border-border-subtle p-3"
            :class="position.outsideLayout ? 'bg-warning-subtle/40' : 'bg-surface-muted/40'"
          >
            <h3 class="text-sm font-semibold text-ink">{{ position.label }}</h3>
            <p v-if="position.outsideLayout" class="mt-1 text-xs font-semibold text-warning-strong">
              Fuera de la configuración de ejes
            </p>

            <template v-if="position.occupied && position.tire">
              <p class="mt-2 font-semibold text-ink">{{ position.tire.number }}</p>
              <div class="mt-1 flex flex-wrap items-center gap-2">
                <span :class="tireStatusTone(position.tire.status)" class="rounded-full px-2 py-0.5 text-xs font-semibold">
                  {{ position.tire.statusLabel }}
                </span>
                <a
                  v-if="position.tire.url"
                  :href="position.tire.url"
                  class="inline-flex min-h-9 items-center gap-1 text-sm font-semibold text-primary hover:text-primary-hover"
                >
                  Ver ficha
                  <ArrowTopRightOnSquareIcon class="size-4" aria-hidden="true" />
                </a>
              </div>
            </template>

            <template v-else>
              <p class="mt-2 text-xs text-ink-muted">Libre</p>
              <button
                v-if="canAssign(unit, position)"
                type="button"
                class="mt-2"
                :class="primaryButton"
                @click="openAssign(unit, position)"
              >
                Asignar
              </button>
              <p v-else-if="!unit.canRegisterReading" class="mt-1 text-xs text-ink-muted">
                Esta unidad no controla km y no hay un camión donde registrar la lectura: no se puede asignar.
              </p>
            </template>
          </article>
        </div>
      </section>
    </template>

    <Teleport to="body">
      <div
        v-if="assignTarget"
        class="fixed inset-0 z-[80] flex items-start justify-center overflow-y-auto bg-black/45 p-4 sm:items-center"
        role="presentation"
        @mousedown.self="closeAssign"
        @keydown.esc="closeAssign"
      >
        <section
          role="dialog"
          aria-modal="true"
          aria-labelledby="tire-assign-title"
          class="w-full max-w-xl rounded-xl bg-surface-raised shadow-2xl"
        >
          <header class="border-b border-border-subtle px-6 py-4">
            <h2 id="tire-assign-title" class="text-lg font-bold text-ink">
              Asignar en {{ assignTarget.unit.label }} · {{ assignTarget.position.label }}
            </h2>
          </header>

          <form method="post" :action="data.urls.assign" class="grid gap-4 p-6">
            <CsrfInput :csrf="data.csrf" />
            <input type="hidden" name="camion_id" :value="selectedId ?? ''" />
            <input type="hidden" name="equipo_id" :value="assignTarget.unit.id" />
            <input type="hidden" name="eje" :value="assignTarget.position.eje" />
            <input type="hidden" name="lado" :value="assignTarget.position.lado" />
            <input type="hidden" name="lugar" :value="assignTarget.position.lugar" />

            <p
              v-if="disponibles.length === 0"
              class="rounded-md bg-warning-subtle px-3 py-2 text-sm text-warning-strong"
            >
              No hay neumáticos disponibles para asignar en tus sucursales.
            </p>

            <template v-else>
              <div>
                <span class="mb-1.5 block text-sm font-semibold text-ink">Neumático</span>
                <AutocompleteSelect
                  v-model="assignTire"
                  name="neumatico_id"
                  :options="tireOptions"
                  required
                  placeholder="Buscá por número"
                  empty-label="Sin neumáticos coincidentes"
                />
              </div>

              <FormField
                :label="assignTarget.unit.readingFromTractor ? 'Km del camión' : 'Km de la unidad'"
                for-id="tire-assign-km"
                :hint="assignTarget.unit.readingFromTractor ? 'Se registra como lectura del camión al asignar.' : 'Se registra como lectura de la unidad al asignar.'"
              >
                <input
                  id="tire-assign-km"
                  v-model="assignKm"
                  name="km"
                  type="number"
                  inputmode="numeric"
                  min="0"
                  step="1"
                  required
                  :class="fieldClass"
                />
              </FormField>

              <p class="text-sm text-ink-muted">
                <template v-if="assignTarget.unit.readingFromTractor">
                  El semi no tiene odómetro propio: la lectura de km se registra en el camión al asignar.
                </template>
                <template v-else>
                  Al asignar se registra una lectura de km de la unidad.
                </template>
                Si el neumático está en un depósito, se registra su salida;
                si es de otra sucursal, pasa a la de la unidad. La fecha y hora las toma el sistema.
              </p>

              <div class="flex justify-end gap-2 border-t border-border-subtle pt-4">
                <button type="button" :class="secondaryButton" @click="closeAssign">Cancelar</button>
                <button type="submit" :class="primaryButton">Asignar</button>
              </div>
            </template>

            <div v-if="disponibles.length === 0" class="flex justify-end border-t border-border-subtle pt-4">
              <button type="button" :class="secondaryButton" @click="closeAssign">Volver</button>
            </div>
          </form>
        </section>
      </div>
    </Teleport>
  </div>
</template>
