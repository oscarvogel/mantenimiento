<script setup>
import { computed } from 'vue'
import { ArrowTopRightOnSquareIcon } from '@heroicons/vue/20/solid'
import { tireStatusTone } from '../tireStatus.js'

const props = defineProps({
  unit: { type: Object, required: true },
  canAssign: { type: Boolean, default: false },
})

const emit = defineEmits(['assign'])

const SIDE_LABELS = {
  I: { full: 'izquierdo' },
  D: { full: 'derecho' },
}

const PLACE_LABELS = {
  S: { full: 'simple', short: 'Simple' },
  E: { full: 'exterior', short: 'Ext.' },
  I: { full: 'interior', short: 'Int.' },
}

const layout = computed(() => props.unit?.layout ?? {})
const positions = computed(() => (Array.isArray(props.unit?.positions) ? props.unit.positions : []))

const positionKey = (eje, lado, lugar) => `${eje}-${lado}-${lugar}`

const positionIndex = computed(() => {
  const index = new Map()
  for (const position of positions.value) {
    if (!position || position.outsideLayout || position.withinLayout === false) continue
    index.set(positionKey(position.eje, position.lado, position.lugar), position)
  }
  return index
})

const axleType = (axle, axlePositions) => {
  const raw = layout.value[axle] ?? layout.value[String(axle)]
  if (raw === 'SIMPLE' || raw === 'DOBLE') return raw
  const hasDoubleWheel = axlePositions.some((position) => position.lugar === 'E' || position.lugar === 'I')
  return hasDoubleWheel ? 'DOBLE' : 'SIMPLE'
}

const placesFor = (side, type) => {
  if (type === 'SIMPLE') return ['S']
  // En el lado izquierdo el exterior queda más afuera (primero en el DOM);
  // en el derecho el interior queda pegado al chasis (primero en el DOM).
  return side === 'I' ? ['E', 'I'] : ['I', 'E']
}

const makeWheel = (axle, side, place) => ({
  key: positionKey(axle, side, place),
  axle,
  lado: side,
  lugar: place,
  sideLabel: SIDE_LABELS[side].full,
  placeLabel: PLACE_LABELS[place].full,
  placeShort: PLACE_LABELS[place].short,
  position: positionIndex.value.get(positionKey(axle, side, place)) ?? null,
})

const axleRows = computed(() => {
  const configured = Object.keys(layout.value)
    .map(Number)
    .filter((axle) => Number.isInteger(axle) && axle > 0)
    .sort((first, second) => first - second)

  const fromPositions = [...new Set(positions.value
    .filter((position) => position && !position.outsideLayout && position.withinLayout !== false)
    .map((position) => Number(position.eje))
    .filter((axle) => Number.isInteger(axle) && axle > 0))]
    .sort((first, second) => first - second)

  const axles = configured.length > 0 ? configured : fromPositions

  return axles.map((axle) => {
    const axlePositions = positions.value.filter((position) => Number(position?.eje) === axle && !position?.outsideLayout)
    const type = axleType(axle, axlePositions)
    return {
      axle,
      type,
      left: placesFor('I', type).map((place) => makeWheel(axle, 'I', place)),
      right: placesFor('D', type).map((place) => makeWheel(axle, 'D', place)),
    }
  })
})

const outsidePositions = computed(() => positions.value.filter((position) => Boolean(position?.outsideLayout)))

const isOccupied = (position) => Boolean(position?.occupied && position?.tire)

const isAssignable = (position) => Boolean(
  position
  && !position.outsideLayout
  && props.canAssign
  && !isOccupied(position),
)

const assignAriaLabel = (wheel) => (
  `Asignar neumático en Eje ${wheel.axle}, ${wheel.sideLabel}, ${wheel.placeLabel}`
)

const occupiedAriaLabel = (wheel, tire) => (
  `Eje ${wheel.axle}, ${wheel.sideLabel}, ${wheel.placeLabel}: neumático ${tire.number}${tire.url ? ', ver ficha' : ''}`
)

const assign = (position) => emit('assign', position)
</script>

<template>
  <div class="mx-auto w-full min-w-0 max-w-md space-y-3" role="group" :aria-label="`Esquema de ${unit.label ?? 'la unidad'}`">
    <div
      class="grid grid-cols-[minmax(0,1fr)_4.5rem_minmax(0,1fr)] items-end gap-1 text-xs font-semibold text-ink-muted sm:grid-cols-[minmax(0,1fr)_6rem_minmax(0,1fr)] sm:gap-3"
    >
      <span class="min-w-0 break-words text-center">Izquierdo</span>
      <span class="flex min-w-0 flex-col items-center gap-0.5 text-center text-ink">
        <span class="text-base leading-none text-primary" aria-hidden="true">↑</span>
        <span class="break-words">Frente</span>
        <span v-if="unit.isTrailer" class="break-words text-xs font-normal text-ink-muted">Enganche</span>
      </span>
      <span class="min-w-0 break-words text-center">Derecho</span>
    </div>

    <div class="relative min-w-0 max-w-full overflow-hidden rounded-xl border border-border-subtle bg-surface-muted/40 px-1.5 py-3 sm:px-4 sm:py-4">
      <div class="pointer-events-none absolute inset-y-0 left-1/2 w-2.5 -translate-x-1/2 bg-border-subtle" aria-hidden="true"></div>

      <div
        v-if="!unit.isTrailer"
        class="relative mb-3 grid grid-cols-[minmax(0,1fr)_4.5rem_minmax(0,1fr)] gap-1 sm:grid-cols-[minmax(0,1fr)_6rem_minmax(0,1fr)] sm:gap-3"
      >
        <div aria-hidden="true"></div>
        <div class="flex min-h-10 min-w-0 items-center justify-center rounded-t-lg border border-b-0 border-border-strong bg-surface-raised px-1 text-center text-xs font-semibold text-ink">
          <span class="break-words">Cabina</span>
        </div>
        <div aria-hidden="true"></div>
      </div>

      <div class="relative space-y-2">
        <div
          v-for="row in axleRows"
          :key="row.axle"
          class="grid grid-cols-[minmax(0,1fr)_4.5rem_minmax(0,1fr)] items-stretch gap-1 sm:grid-cols-[minmax(0,1fr)_6rem_minmax(0,1fr)] sm:gap-3"
          :data-axle="row.axle"
        >
          <div class="flex min-w-0 items-center justify-end gap-1 sm:gap-2" :data-axle="row.axle" data-side="I">
            <template v-for="wheel in row.left" :key="wheel.key">
              <button
                v-if="isAssignable(wheel.position)"
                type="button"
                :data-position="wheel.key"
                :aria-label="assignAriaLabel(wheel)"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-primary bg-primary-subtle px-1 py-1.5 text-center text-xs leading-tight text-primary transition hover:bg-primary hover:text-primary-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus focus-visible:ring-offset-2 focus-visible:ring-offset-surface-muted"
                @click="assign(wheel.position)"
              >
                <span class="text-xs opacity-80">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">Libre</span>
                <span class="break-words font-semibold">Asignar</span>
              </button>

              <a
                v-else-if="isOccupied(wheel.position) && wheel.position.tire.url"
                :href="wheel.position.tire.url"
                :data-position="wheel.key"
                :aria-label="occupiedAriaLabel(wheel, wheel.position.tire)"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-border-strong bg-surface-raised px-1 py-1.5 text-center text-xs leading-tight text-ink transition hover:border-primary hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus focus-visible:ring-offset-2 focus-visible:ring-offset-surface-muted"
              >
                <span class="text-xs text-ink-muted">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">{{ wheel.position.tire.number }}</span>
                <span
                  v-if="wheel.position.tire.statusLabel"
                  :class="tireStatusTone(wheel.position.tire.status)"
                  class="break-words rounded-full px-1.5 py-0.5 text-xs font-semibold leading-tight"
                >
                  {{ wheel.position.tire.statusLabel }}
                </span>
                <span class="inline-flex items-center gap-0.5 break-words font-semibold text-primary">
                  Ver ficha
                  <ArrowTopRightOnSquareIcon class="size-3.5 shrink-0" aria-hidden="true" />
                </span>
              </a>

              <div
                v-else-if="isOccupied(wheel.position)"
                :data-position="wheel.key"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-border-strong bg-surface-raised px-1 py-1.5 text-center text-xs leading-tight text-ink"
              >
                <span class="text-xs text-ink-muted">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">{{ wheel.position.tire.number }}</span>
                <span
                  v-if="wheel.position.tire.statusLabel"
                  :class="tireStatusTone(wheel.position.tire.status)"
                  class="break-words rounded-full px-1.5 py-0.5 text-xs font-semibold leading-tight"
                >
                  {{ wheel.position.tire.statusLabel }}
                </span>
              </div>

              <div
                v-else-if="wheel.position"
                :data-position="wheel.key"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-border-subtle bg-surface-muted px-1 py-1.5 text-center text-xs leading-tight text-ink-muted"
              >
                <span class="text-xs">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">Libre</span>
              </div>

              <div
                v-else
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center rounded-lg border border-dashed border-border-subtle px-1 py-1.5 text-center text-xs leading-tight text-ink-subtle"
              >
                <span class="text-xs">{{ wheel.placeShort }}</span>
                <span>—</span>
              </div>
            </template>
          </div>

          <div class="relative flex min-w-0 items-center justify-center">
            <span class="relative z-10 break-words rounded-md border border-border-strong bg-surface-raised px-1 py-1 text-center text-xs font-semibold text-ink">
              Eje {{ row.axle }}
            </span>
          </div>

          <div class="flex min-w-0 items-center justify-start gap-1 sm:gap-2" :data-axle="row.axle" data-side="D">
            <template v-for="wheel in row.right" :key="wheel.key">
              <button
                v-if="isAssignable(wheel.position)"
                type="button"
                :data-position="wheel.key"
                :aria-label="assignAriaLabel(wheel)"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-primary bg-primary-subtle px-1 py-1.5 text-center text-xs leading-tight text-primary transition hover:bg-primary hover:text-primary-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus focus-visible:ring-offset-2 focus-visible:ring-offset-surface-muted"
                @click="assign(wheel.position)"
              >
                <span class="text-xs opacity-80">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">Libre</span>
                <span class="break-words font-semibold">Asignar</span>
              </button>

              <a
                v-else-if="isOccupied(wheel.position) && wheel.position.tire.url"
                :href="wheel.position.tire.url"
                :data-position="wheel.key"
                :aria-label="occupiedAriaLabel(wheel, wheel.position.tire)"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-border-strong bg-surface-raised px-1 py-1.5 text-center text-xs leading-tight text-ink transition hover:border-primary hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus focus-visible:ring-offset-2 focus-visible:ring-offset-surface-muted"
              >
                <span class="text-xs text-ink-muted">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">{{ wheel.position.tire.number }}</span>
                <span
                  v-if="wheel.position.tire.statusLabel"
                  :class="tireStatusTone(wheel.position.tire.status)"
                  class="break-words rounded-full px-1.5 py-0.5 text-xs font-semibold leading-tight"
                >
                  {{ wheel.position.tire.statusLabel }}
                </span>
                <span class="inline-flex items-center gap-0.5 break-words font-semibold text-primary">
                  Ver ficha
                  <ArrowTopRightOnSquareIcon class="size-3.5 shrink-0" aria-hidden="true" />
                </span>
              </a>

              <div
                v-else-if="isOccupied(wheel.position)"
                :data-position="wheel.key"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-border-strong bg-surface-raised px-1 py-1.5 text-center text-xs leading-tight text-ink"
              >
                <span class="text-xs text-ink-muted">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">{{ wheel.position.tire.number }}</span>
                <span
                  v-if="wheel.position.tire.statusLabel"
                  :class="tireStatusTone(wheel.position.tire.status)"
                  class="break-words rounded-full px-1.5 py-0.5 text-xs font-semibold leading-tight"
                >
                  {{ wheel.position.tire.statusLabel }}
                </span>
              </div>

              <div
                v-else-if="wheel.position"
                :data-position="wheel.key"
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center gap-0.5 rounded-lg border border-border-subtle bg-surface-muted px-1 py-1.5 text-center text-xs leading-tight text-ink-muted"
              >
                <span class="text-xs">{{ wheel.placeShort }}</span>
                <span class="break-words font-semibold">Libre</span>
              </div>

              <div
                v-else
                class="flex min-h-11 w-full min-w-0 flex-col items-center justify-center rounded-lg border border-dashed border-border-subtle px-1 py-1.5 text-center text-xs leading-tight text-ink-subtle"
              >
                <span class="text-xs">{{ wheel.placeShort }}</span>
                <span>—</span>
              </div>
            </template>
          </div>
        </div>
      </div>
    </div>

    <section
      v-if="outsidePositions.length > 0"
      class="rounded-lg border border-warning/40 bg-warning-subtle/40 p-3"
      aria-label="Fuera de la configuración de ejes"
    >
      <h3 class="text-sm font-semibold text-warning-strong">Fuera de la configuración de ejes</h3>
      <ul class="mt-2 space-y-2">
        <li
          v-for="position in outsidePositions"
          :key="positionKey(position.eje, position.lado, position.lugar)"
          class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-sm text-ink"
        >
          <span class="min-w-0 break-words font-semibold">{{ position.label }}</span>
          <template v-if="isOccupied(position)">
            <span class="min-w-0 break-words text-ink-muted">{{ position.tire.number }}</span>
            <a
              v-if="position.tire.url"
              :href="position.tire.url"
              class="inline-flex min-h-9 items-center gap-1 font-semibold text-primary hover:text-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus focus-visible:ring-offset-2 focus-visible:ring-offset-surface-raised"
            >
              Ver ficha
              <ArrowTopRightOnSquareIcon class="size-4 shrink-0" aria-hidden="true" />
            </a>
          </template>
        </li>
      </ul>
    </section>

    <p class="text-xs text-ink-muted">
      Vista desde arriba · el frente está arriba · izquierdo y derecho son los del vehículo · Ext. = exterior · Int. = interior
    </p>
  </div>
</template>
