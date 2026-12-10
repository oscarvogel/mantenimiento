<script setup>
import ConceptPicker from './components/ConceptPicker.vue'
import CsrfInput from './components/CsrfInput.vue'
import EmptyState from './components/EmptyState.vue'
import FormField from './components/FormField.vue'
import PageHeading from './components/PageHeading.vue'
import { fieldClass, primaryButton, secondaryButton } from './helpers.js'
import { reactive, ref } from 'vue'

const props = defineProps({ data: { type: Object, required: true } })

const categoryLabels = {
  MANO_OBRA: 'Mano de obra',
  REPUESTO: 'Repuestos',
  OTRO: 'Otros costos',
}
const categoryLabel = (value) => categoryLabels[value] ?? value

const activeConcepts = () => props.data.concepts.filter((concept) => concept.active)

// Cada tipo de servicio tiene su plantilla editable: se agrega, se quita y se guarda
// completa, que es lo que espera el servidor.
const templates = reactive({})
for (const service of props.data.services ?? []) {
  templates[service.id] = (service.template ?? []).map((line) => ({
    concepto_id: String(line.conceptId),
    cantidad: String(line.quantity),
  }))
}
const addLine = (serviceId) => { templates[serviceId].push({ concepto_id: '', cantidad: '1' }) }
const removeLine = (serviceId, index) => { templates[serviceId].splice(index, 1) }

const editing = ref(null)
const startEdit = (concept) => { editing.value = concept.id }
const stopEdit = () => { editing.value = null }
</script>

<template>
  <div class="grid gap-6">
    <PageHeading
      eyebrow="Planificación"
      title="Conceptos de costo"
      description="El catálogo que permite cerrar una orden sin escribir importes a mano. Cada concepto declara a qué parte del costo aporta y cuánto vale; la orden congela lo aplicado."
    />

    <section v-if="data.canEdit" class="rounded-card bg-surface-raised p-5 shadow-card">
      <h2 class="text-base font-bold text-ink">Nuevo concepto</h2>
      <form method="post" :action="data.urls.create" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <CsrfInput :csrf="data.csrf" />
        <FormField label="Nombre *" for-id="concept-name" class="sm:col-span-2">
          <input id="concept-name" name="nombre" required maxlength="120" placeholder="Ej.: Mano de obra service 10.000 km" :class="fieldClass" />
        </FormField>
        <FormField label="Categoría *" for-id="concept-category">
          <select id="concept-category" name="categoria" required :class="fieldClass">
            <option v-for="category in data.categories" :key="category" :value="category">{{ categoryLabel(category) }}</option>
          </select>
        </FormField>
        <FormField label="Importe unitario *" for-id="concept-price">
          <input id="concept-price" name="importe_unitario" type="number" min="0" step="0.0001" required :class="fieldClass" />
        </FormField>
        <FormField label="Unidad" for-id="concept-unit">
          <input id="concept-unit" name="unidad" maxlength="20" value="UNIDAD" :class="fieldClass" />
        </FormField>
        <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2 lg:col-span-5">
          <input type="checkbox" name="permite_editar_importe" value="1" checked />
          Permitir que el operador ajuste el importe al cerrar la orden
        </label>
        <div class="sm:col-span-2 lg:col-span-5">
          <button type="submit" :class="primaryButton">Crear concepto</button>
        </div>
      </form>
    </section>

    <section class="rounded-card bg-surface-raised p-5 shadow-card">
      <h2 class="text-base font-bold text-ink">Conceptos de la empresa</h2>
      <EmptyState v-if="!data.concepts.length" compact title="Todavía no hay conceptos" description="Creá el primero para que las órdenes se cierren con conceptos precargados." />
      <div v-else class="mt-4 overflow-x-auto">
        <table class="ui-table w-full min-w-[42rem] text-left text-sm">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-4 py-3">Concepto</th>
              <th class="px-4 py-3">Categoría</th>
              <th class="px-4 py-3">Importe unitario</th>
              <th class="px-4 py-3">Editable</th>
              <th class="px-4 py-3">Estado</th>
              <th v-if="data.canEdit" class="px-4 py-3">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <template v-for="concept in data.concepts" :key="concept.id">
              <tr>
                <td class="px-4 py-3 font-semibold text-ink">{{ concept.name }}</td>
                <td class="px-4 py-3">{{ categoryLabel(concept.category) }}</td>
                <td class="px-4 py-3">$ {{ concept.unitPrice }}</td>
                <td class="px-4 py-3">{{ concept.editable ? 'Sí' : 'No' }}</td>
                <td class="px-4 py-3">{{ concept.active ? 'Activo' : 'Inactivo' }}</td>
                <td v-if="data.canEdit" class="px-4 py-3">
                  <div class="flex flex-wrap gap-2">
                    <button type="button" :class="secondaryButton" @click="editing === concept.id ? stopEdit() : startEdit(concept)">
                      {{ editing === concept.id ? 'Cerrar' : 'Editar' }}
                    </button>
                    <form method="post" :action="concept.statusUrl">
                      <CsrfInput :csrf="data.csrf" />
                      <input type="hidden" name="activo" :value="concept.active ? '0' : '1'" />
                      <button type="submit" :class="secondaryButton">{{ concept.active ? 'Inactivar' : 'Activar' }}</button>
                    </form>
                  </div>
                </td>
              </tr>
              <tr v-if="data.canEdit && editing === concept.id">
                <td colspan="6" class="bg-surface-subtle px-4 py-4">
                  <form method="post" :action="concept.updateUrl" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <CsrfInput :csrf="data.csrf" />
                    <FormField label="Nombre *" :for-id="`concept-${concept.id}-name`" class="sm:col-span-2">
                      <input :id="`concept-${concept.id}-name`" name="nombre" required maxlength="120" :value="concept.name" :class="fieldClass" />
                    </FormField>
                    <FormField label="Categoría *" :for-id="`concept-${concept.id}-category`">
                      <select :id="`concept-${concept.id}-category`" name="categoria" required :class="fieldClass">
                        <option v-for="category in data.categories" :key="category" :value="category" :selected="category === concept.category">{{ categoryLabel(category) }}</option>
                      </select>
                    </FormField>
                    <FormField label="Importe unitario *" :for-id="`concept-${concept.id}-price`">
                      <input :id="`concept-${concept.id}-price`" name="importe_unitario" type="number" min="0" step="0.0001" required :value="concept.unitPrice" :class="fieldClass" />
                    </FormField>
                    <FormField label="Unidad" :for-id="`concept-${concept.id}-unit`">
                      <input :id="`concept-${concept.id}-unit`" name="unidad" maxlength="20" :value="concept.unit" :class="fieldClass" />
                    </FormField>
                    <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2 lg:col-span-5">
                      <input type="checkbox" name="permite_editar_importe" value="1" :checked="concept.editable" />
                      Permitir que el operador ajuste el importe al cerrar la orden
                    </label>
                    <div class="sm:col-span-2 lg:col-span-5">
                      <button type="submit" :class="primaryButton">Guardar cambios</button>
                    </div>
                  </form>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
    </section>

    <section class="rounded-card bg-surface-raised p-5 shadow-card">
      <h2 class="text-base font-bold text-ink">Plantillas por tipo de servicio</h2>
      <p class="mt-1 text-sm text-ink-muted">Lo que se guarde acá llega precargado al cerrar una orden de ese servicio. Un concepto inactivo no puede integrar una plantilla nueva.</p>
      <EmptyState v-if="!data.services.length" compact title="No hay tipos de servicio" description="Los tipos de servicio se administran en Servicios de mantenimiento." />
      <div v-else class="mt-4 grid gap-4">
        <article v-for="service in data.services" :key="service.id" class="rounded-xl border border-border p-4">
          <h3 class="font-bold text-ink">{{ service.name }}<span v-if="!service.active" class="ml-2 text-xs font-normal text-ink-muted">(inactivo)</span></h3>
          <form method="post" :action="data.urls.template" class="mt-3 grid gap-3">
            <CsrfInput :csrf="data.csrf" />
            <input type="hidden" name="tipo_servicio_id" :value="service.id" />
            <div v-for="(line, index) in templates[service.id]" :key="index" class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] sm:items-end">
              <FormField label="Concepto" :for-id="`service-${service.id}-line-${index}`">
                <ConceptPicker
                  v-model="line.concepto_id"
                  :concepts="activeConcepts()"
                  :input-id="`service-${service.id}-line-${index}`"
                  :name="`conceptos[${index}][concepto_id]`"
                />
              </FormField>
              <FormField label="Cantidad" :for-id="`service-${service.id}-quantity-${index}`">
                <input :id="`service-${service.id}-quantity-${index}`" v-model="line.cantidad" type="number" min="0.001" step="0.001" :name="`conceptos[${index}][cantidad]`" :class="fieldClass" />
              </FormField>
              <button type="button" class="text-sm font-semibold text-danger-strong hover:text-danger" @click="removeLine(service.id, index)">Quitar</button>
            </div>
            <div class="flex flex-wrap gap-2">
              <button type="button" :class="secondaryButton" @click="addLine(service.id)">Agregar concepto</button>
              <button v-if="data.canEdit" type="submit" :class="primaryButton">Guardar plantilla</button>
            </div>
          </form>
        </article>
      </div>
    </section>
  </div>
</template>
