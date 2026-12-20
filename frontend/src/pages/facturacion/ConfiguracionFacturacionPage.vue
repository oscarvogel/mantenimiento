<script setup>
/**
 * Configuración de facturación (H4).
 *
 * Tres secciones en una página, con la empresa del actor como único alcance:
 * la conexión con el Portal Vogel (la clave se escribe una vez, viaja cifrada
 * y nunca se vuelve a mostrar), el emisor fiscal y las alícuotas de IVA. Todo
 * el control de permisos y la validación viven en el servidor; esta pantalla
 * solo reúne los datos y explica qué falta.
 */
import { computed, ref } from 'vue'
import PageHeading from '../operations/components/PageHeading.vue'
import PanelCard from '../operations/components/PanelCard.vue'
import { fieldClass, primaryButton, secondaryButton } from '../operations/helpers.js'

const props = defineProps({ data: { type: Object, required: true } })

const links = computed(() => props.data.links ?? props.data.urls ?? {})
const csrf = computed(() => props.data.csrf ?? {})
const conexion = computed(() => props.data.conexion ?? null)
const emisor = computed(() => props.data.emisor ?? null)
const alicuotas = computed(() => props.data.alicuotas ?? [])
const old = computed(() => props.data.old ?? {})
const oldConexion = computed(() => old.value.conexion ?? {})
const oldEmisor = computed(() => old.value.emisor ?? {})

const ambienteLabels = { homologacion: 'Homologación', produccion: 'Producción' }
const ambientes = computed(() => {
  const desdePayload = Array.isArray(props.data.ambientes) && props.data.ambientes.length > 0
    ? props.data.ambientes
    : ['homologacion', 'produccion']

  return desdePayload.map((valor) => ({ value: valor, label: ambienteLabels[valor] ?? valor }))
})

const valorConexion = (campo, porDefecto = '') => oldConexion.value[campo] ?? conexion.value?.[campo] ?? porDefecto
// La clave tipeada nunca se rellena: ni con el valor guardado ni con el viejo
// tras un error. El input arranca siempre vacío.
const ambienteConexion = ref(String(valorConexion('ambiente', 'homologacion')))
const esProduccion = computed(() => ambienteConexion.value === 'produccion')

const opcionesFiscales = (origen) => {
  if (Array.isArray(origen)) {
    return origen.map((opcion) => ({
      value: String(opcion.value ?? opcion.id ?? ''),
      label: opcion.label ?? opcion.nombre ?? '',
    }))
  }

  return Object.entries(origen ?? {}).map(([value, label]) => ({ value: String(value), label: String(label) }))
}
const condicionesIva = computed(() => opcionesFiscales(props.data.condicionesIva))

const valorEmisor = (campo) => oldEmisor.value[campo] ?? emisor.value?.[campo] ?? ''
const sinAlicuotas = computed(() => alicuotas.value.length === 0)
const porcentaje = (valor) => Number(valor ?? 0).toLocaleString('es-AR', { maximumFractionDigits: 3 })
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Facturación"
      title="Configuración de facturación"
      description="Conexión con el Portal Vogel, datos del emisor fiscal y alícuotas de IVA de tu empresa. Sin estos datos no se puede autorizar ningún comprobante."
      :back="{ href: links.portal ?? '/inicio', label: 'Volver al portal' }"
    />

    <div class="space-y-4">
      <PanelCard title="Conexión con el Portal Vogel">
        <p class="text-sm text-ink-muted">
          URL base y clave con las que este sistema autoriza comprobantes ante ARCA a través del portal.
          La clave se guarda cifrada: nunca se muestra ni se vuelve a pedir si no cambia.
        </p>

        <p v-if="conexion" class="mt-3 rounded-lg border border-success/30 bg-success-subtle px-3 py-2 text-sm text-success-strong" data-testid="conexion-estado">
          Conexión guardada{{ conexion.actualizado_en ? ` · actualizada el ${conexion.actualizado_en}` : '' }} ·
          {{ conexion.tiene_api_key ? 'clave configurada' : 'sin clave' }} ·
          {{ conexion.activo ? 'activa' : 'inactiva' }}
        </p>
        <p v-else class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-semibold text-warning-foreground" data-testid="conexion-sin-datos">
          Todavía no hay conexión configurada: es obligatoria para emitir.
        </p>

        <form method="post" :action="links.conexion" class="mt-4 grid gap-4 sm:grid-cols-2" data-testid="conexion-form">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <label class="block sm:col-span-2">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">URL base del portal</span>
            <input :value="valorConexion('base_url')" type="url" name="base_url" placeholder="https://portal.example.test" required :class="fieldClass" data-testid="conexion-url" />
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Ambiente</span>
            <select v-model="ambienteConexion" name="ambiente" :class="fieldClass" required data-testid="conexion-ambiente">
              <option v-for="ambiente in ambientes" :key="ambiente.value" :value="ambiente.value">{{ ambiente.label }}</option>
            </select>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Timeout (segundos)</span>
            <input :value="valorConexion('timeout_segundos', 60)" type="number" name="timeout_segundos" min="1" step="1" :class="fieldClass" data-testid="conexion-timeout" />
            <span class="mt-1 block text-xs text-ink-muted">Si lo dejás vacío se usa 60.</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">CUIT del certificado emisor</span>
            <input :value="valorConexion('cuit_emisor')" type="text" inputmode="numeric" autocomplete="off" name="cuit_emisor" placeholder="30123456789" :class="fieldClass" data-testid="conexion-cuit" />
            <span class="mt-1 block text-xs text-ink-muted">Es el que usa el QR fiscal. Si lo dejás vacío se quita el valor actual.</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Clave de API</span>
            <input type="password" name="api_key" autocomplete="new-password" value="" :required="!conexion?.tiene_api_key" :class="fieldClass" data-testid="conexion-api-key" />
            <span v-if="conexion?.tiene_api_key" class="mt-1 block text-xs text-ink-muted">Clave configurada — dejala vacía para conservar la actual.</span>
            <span v-else class="mt-1 block text-xs text-ink-muted">Es obligatoria la primera vez.</span>
          </label>

          <p v-if="esProduccion" class="rounded-lg border border-danger/30 bg-danger-subtle px-3 py-2 text-sm font-semibold text-danger-strong sm:col-span-2" data-testid="conexion-produccion-aviso">
            Estás configurando el ambiente de producción: las emisiones van contra ARCA real.
          </p>

          <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
            <button type="submit" :class="primaryButton" data-testid="conexion-guardar">Guardar conexión</button>
          </div>
        </form>
      </PanelCard>

      <PanelCard title="Emisor fiscal">
        <p v-if="!emisor" class="rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-semibold text-warning-foreground" data-testid="emisor-sin-datos">
          Sin datos del emisor: el PDF y el QR fiscal quedan incompletos.
        </p>
        <p v-else class="text-sm text-ink-muted">
          Datos fiscales de tu empresa que se congelan en cada comprobante al autorizarlo.
        </p>

        <form method="post" :action="links.emisor" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="emisor-form">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">CUIT</span>
            <input :value="valorEmisor('cuit')" type="text" inputmode="numeric" name="cuit" required maxlength="14" placeholder="20123456789" :class="fieldClass" data-testid="emisor-cuit" />
          </label>
          <label class="block lg:col-span-2">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Razón social</span>
            <input :value="valorEmisor('razon_social')" type="text" name="razon_social" required maxlength="180" :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Nombre de fantasía</span>
            <input :value="valorEmisor('nombre_fantasia')" type="text" name="nombre_fantasia" maxlength="180" :class="fieldClass" />
          </label>
          <label class="block lg:col-span-2">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Domicilio fiscal</span>
            <input :value="valorEmisor('domicilio')" type="text" name="domicilio" required maxlength="240" :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Localidad</span>
            <input :value="valorEmisor('localidad')" type="text" name="localidad" required maxlength="120" :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Provincia</span>
            <input :value="valorEmisor('provincia')" type="text" name="provincia" required maxlength="120" :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Código postal</span>
            <input :value="valorEmisor('codigo_postal')" type="text" name="codigo_postal" required maxlength="20" :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Condición de IVA</span>
            <select :value="valorEmisor('condicion_iva_id')" name="condicion_iva_id" required :class="fieldClass" data-testid="emisor-condicion-iva">
              <option value="" disabled>Elegí una condición</option>
              <option v-for="condicion in condicionesIva" :key="condicion.value" :value="condicion.value">{{ condicion.label }}</option>
            </select>
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Ingresos brutos</span>
            <input :value="valorEmisor('ingresos_brutos')" type="text" name="ingresos_brutos" maxlength="40" :class="fieldClass" />
          </label>
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Inicio de actividades</span>
            <input :value="valorEmisor('inicio_actividades')" type="date" name="inicio_actividades" :class="fieldClass" />
          </label>

          <div class="flex flex-wrap justify-end gap-2 sm:col-span-2 lg:col-span-3">
            <button type="submit" :class="primaryButton" data-testid="emisor-guardar">Guardar emisor</button>
          </div>
        </form>
      </PanelCard>

      <PanelCard title="Alícuotas de IVA">
        <p v-if="sinAlicuotas" class="rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-semibold text-warning-foreground" data-testid="alicuotas-sin-datos">
          Todavía no hay alícuotas cargadas: no se puede emitir sin alícuotas.
        </p>

        <div v-else class="overflow-x-auto">
          <table class="ui-table w-full min-w-[28rem] text-left text-sm">
            <thead class="text-xs font-semibold text-ink-subtle">
              <tr>
                <th class="px-4 py-3">Alícuota</th>
                <th class="px-4 py-3">Código ARCA</th>
                <th class="px-4 py-3">Porcentaje</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="alicuota in alicuotas" :key="alicuota.id">
                <td class="px-4 py-3 font-semibold text-ink">{{ alicuota.nombre }}</td>
                <td class="px-4 py-3">{{ alicuota.codigo_arca }}</td>
                <td class="px-4 py-3">{{ porcentaje(alicuota.porcentaje) }} %</td>
              </tr>
            </tbody>
          </table>
        </div>

        <form method="post" :action="links.alicuotas" class="mt-4 flex flex-wrap items-center justify-between gap-3" data-testid="alicuotas-form">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <p class="max-w-prose text-sm text-ink-muted">
            Carga las estándar de ARCA que falten (0 %, 2,5 %, 5 %, 10,5 %, 21 % y 27 %). Es idempotente: no duplica ni pisa las que ya existan.
          </p>
          <button type="submit" :class="secondaryButton" data-testid="alicuotas-cargar">Cargar alícuotas estándar de ARCA</button>
        </form>
      </PanelCard>
    </div>
  </div>
</template>
