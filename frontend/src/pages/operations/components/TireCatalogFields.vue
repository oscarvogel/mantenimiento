<script setup>
import { computed, ref } from 'vue'
import AutocompleteSelect from './AutocompleteSelect.vue'

/**
 * Marca, modelo, tipo de cubierta y medida del neumático, con alta rápida.
 *
 * Los cuatro campos envían los mismos nombres que el alta y la edición
 * (`marca_id`, `modelo_id`, `tipo_cubierta_id`, `medida`): el backend no
 * cambia. Marca, modelo y tipo se crean por POST JSON desde el propio combo;
 * la medida es texto libre y solo se sugiere con las que la empresa ya usa.
 */
const props = defineProps({
  idPrefix: { type: String, default: 'tire' },
  brands: { type: Array, default: () => [] },
  models: { type: Array, default: () => [] },
  coverTypes: { type: Array, default: () => [] },
  sizes: { type: Array, default: () => [] },
  brand: { type: [String, Number, null], default: '' },
  model: { type: [String, Number, null], default: '' },
  cover: { type: [String, Number, null], default: '' },
  size: { type: String, default: '' },
  canCreate: { type: Boolean, default: false },
  quickCreateUrl: { type: String, default: '' },
  csrf: { type: Object, default: () => ({ name: 'csrf_test_name', hash: '' }) },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:brand', 'update:model', 'update:cover', 'update:size'])

const SIZE_MAX_LENGTH = 30

const createdBrands = ref([])
const createdModels = ref([])
const createdCoverTypes = ref([])
const createdSizes = ref([])
const creating = ref(false)
const errors = ref({ brand: '', model: '', cover: '', size: '' })
const csrfHash = ref(props.csrf.hash)

const mergeById = (base, extra) => {
  const seen = new Set(base.map((item) => String(item.id)))
  return [...base, ...extra.filter((item) => !seen.has(String(item.id)))]
}
const toOptions = (items) => items.map((item) => ({ value: String(item.id), label: item.name }))

const brandOptions = computed(() => toOptions(mergeById(props.brands, createdBrands.value)))
const allModels = computed(() => mergeById(props.models, createdModels.value))
const allCoverTypes = computed(() => mergeById(props.coverTypes, createdCoverTypes.value))
const modelsOf = (brand) => allModels.value.filter((model) => String(model.brandId) === String(brand))
const modelOptions = computed(() => toOptions(modelsOf(props.brand)))
const coverOptions = computed(() => toOptions(allCoverTypes.value))
const sizeOptions = computed(() => [...new Set([...props.sizes, ...createdSizes.value])]
  .filter((size) => String(size).trim() !== '')
  .map((size) => ({ value: size, label: size })))

const clearError = (field) => { errors.value[field] = '' }
const asValue = (value) => (value === null || value === undefined ? '' : String(value))

const onBrand = (value) => {
  clearError('brand')
  clearError('model')
  const brand = asValue(value)
  emit('update:brand', brand)
  // Cambiar de marca limpia el modelo si no pertenece a la nueva.
  const keepsModel = modelsOf(brand).some((model) => String(model.id) === String(props.model))
  if (!keepsModel) emit('update:model', '')
}
const onModel = (value) => { clearError('model'); emit('update:model', asValue(value)) }
const onCover = (value) => { clearError('cover'); emit('update:cover', asValue(value)) }
const onSize = (value) => { clearError('size'); emit('update:size', asValue(value)) }

const requestCreate = async (catalog, term, extra = {}) => {
  const body = new URLSearchParams({ [props.csrf.name]: csrfHash.value, catalogo: catalog, nombre: term })
  Object.entries(extra).forEach(([key, value]) => body.set(key, String(value)))
  const response = await fetch(props.quickCreateUrl, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
    },
    body: body.toString(),
  })
  const result = await response.json().catch(() => ({}))
  if (result.csrf?.hash) csrfHash.value = result.csrf.hash
  if (!response.ok || !result.item) throw new Error(result.error || 'No se pudo crear el registro.')

  return result.item
}

const createBrand = async (term) => {
  if (!props.canCreate || props.disabled) return
  creating.value = true
  errors.value.brand = ''
  try {
    const item = await requestCreate('marcas', term)
    createdBrands.value = mergeById(createdBrands.value, [item])
    emit('update:brand', String(item.id))
    emit('update:model', '')
  } catch (exception) {
    errors.value.brand = exception.message || 'No se pudo crear la marca.'
  } finally {
    creating.value = false
  }
}

const createModel = async (term) => {
  if (!props.canCreate || props.disabled) return
  if (!props.brand) {
    errors.value.model = 'Elegí primero la marca.'
    return
  }
  creating.value = true
  errors.value.model = ''
  try {
    const item = await requestCreate('modelos', term, { marca_id: props.brand })
    createdModels.value = mergeById(createdModels.value, [{ ...item, brandId: item.brandId ?? Number(props.brand) }])
    emit('update:model', String(item.id))
  } catch (exception) {
    errors.value.model = exception.message || 'No se pudo crear el modelo.'
  } finally {
    creating.value = false
  }
}

const createCoverType = async (term) => {
  if (!props.canCreate || props.disabled) return
  creating.value = true
  errors.value.cover = ''
  try {
    const item = await requestCreate('tipos-cubierta', term)
    createdCoverTypes.value = mergeById(createdCoverTypes.value, [item])
    emit('update:cover', String(item.id))
  } catch (exception) {
    errors.value.cover = exception.message || 'No se pudo crear el tipo de cubierta.'
  } finally {
    creating.value = false
  }
}

// La medida no es un maestro: se acepta el texto tal cual, sin POST.
const useSize = (term) => {
  errors.value.size = ''
  if (term.length > SIZE_MAX_LENGTH) {
    errors.value.size = `La medida no puede superar los ${SIZE_MAX_LENGTH} caracteres.`
    return
  }
  if (!createdSizes.value.includes(term)) createdSizes.value = [...createdSizes.value, term]
  emit('update:size', term)
}
</script>

<template>
  <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2">
    <div>
      <label :for="`${idPrefix}-brand`" class="mb-1.5 block text-sm font-semibold text-ink">Marca (opcional)</label>
      <AutocompleteSelect
        :id="`${idPrefix}-brand`"
        :model-value="brand"
        :options="brandOptions"
        name="marca_id"
        placeholder="Sin marca"
        empty-label="No hay marcas con ese nombre"
        :disabled="disabled || creating"
        :allow-create="canCreate && !creating"
        create-label="Crear “:term”"
        @update:model-value="onBrand"
        @create="createBrand"
      />
      <p v-if="errors.brand" class="mt-1.5 text-xs font-semibold text-danger-strong" role="alert">{{ errors.brand }}</p>
    </div>

    <div>
      <label :for="`${idPrefix}-model`" class="mb-1.5 block text-sm font-semibold text-ink">Modelo (opcional)</label>
      <AutocompleteSelect
        :id="`${idPrefix}-model`"
        :model-value="model"
        :options="modelOptions"
        name="modelo_id"
        :placeholder="brand ? 'Sin modelo' : 'Elegí primero la marca.'"
        empty-label="No hay modelos con ese nombre"
        :disabled="disabled || creating || !brand"
        :allow-create="Boolean(brand) && canCreate && !creating"
        create-label="Crear “:term”"
        @update:model-value="onModel"
        @create="createModel"
      />
      <p v-if="!brand" class="mt-1.5 text-xs text-ink-muted">Elegí primero la marca.</p>
      <p v-if="errors.model" class="mt-1.5 text-xs font-semibold text-danger-strong" role="alert">{{ errors.model }}</p>
    </div>

    <div>
      <label :for="`${idPrefix}-cover`" class="mb-1.5 block text-sm font-semibold text-ink">Tipo de cubierta (opcional)</label>
      <AutocompleteSelect
        :id="`${idPrefix}-cover`"
        :model-value="cover"
        :options="coverOptions"
        name="tipo_cubierta_id"
        placeholder="Sin tipo"
        empty-label="No hay tipos de cubierta con ese nombre"
        :disabled="disabled || creating"
        :allow-create="canCreate && !creating"
        create-label="Crear “:term”"
        @update:model-value="onCover"
        @create="createCoverType"
      />
      <p v-if="errors.cover" class="mt-1.5 text-xs font-semibold text-danger-strong" role="alert">{{ errors.cover }}</p>
    </div>

    <div>
      <label :for="`${idPrefix}-size`" class="mb-1.5 block text-sm font-semibold text-ink">Medida (opcional)</label>
      <AutocompleteSelect
        :id="`${idPrefix}-size`"
        :model-value="size"
        :options="sizeOptions"
        name="medida"
        placeholder="Ej.: 295/80 R22.5"
        empty-label="Escribí la medida que falta"
        :disabled="disabled || creating"
        :allow-create="!disabled && !creating"
        create-label="Usar “:term”"
        @update:model-value="onSize"
        @create="useSize"
      />
      <p v-if="errors.size" class="mt-1.5 text-xs font-semibold text-danger-strong" role="alert">{{ errors.size }}</p>
      <p v-else class="mt-1.5 text-xs text-ink-muted">Sugiere las medidas que ya usa la empresa. Podés escribir una nueva de hasta {{ SIZE_MAX_LENGTH }} caracteres.</p>
    </div>
  </div>
</template>
