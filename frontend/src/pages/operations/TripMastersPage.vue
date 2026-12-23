<script setup>
import { computed, ref } from 'vue'
import { fieldClass, primaryButton, secondaryButton } from '../../ui/buttons.js'
import PageHeading from './components/PageHeading.vue'

const props = defineProps({ data: { type: Object, required: true } })

const catalogs = computed(() => props.data.catalogs ?? {})
const catalogKeys = computed(() => Object.keys(catalogs.value).filter((key) => key !== 'domicilios'))
const initialCatalogKey = () => {
  const hash = window.location.hash.replace('#', '')
  if (hash && catalogs.value[hash]) return hash
  return catalogKeys.value.includes('clientes') ? 'clientes' : catalogKeys.value[0] ?? 'clientes'
}
const selected = ref(initialCatalogKey())
const selectedCustomerId = ref(props.data.catalogs?.clientes?.items?.[0]?.id ?? null)
const customerQuery = ref('')
const customerStatus = ref('all')
const catalogQuery = ref('')
const catalogStatus = ref('all')
const editorOpen = ref(false)
const editing = ref(null)
const formCatalog = ref('')
const form = ref({})

// Datos fiscales del cliente para facturar: las opciones vienen del payload
// (fuente única de Facturación); acá no se duplica la lista de códigos de ARCA.
const fiscalOptions = (origen) => {
  if (Array.isArray(origen)) {
    return origen.map((opcion) => ({
      value: String(opcion.value ?? opcion.id ?? ''),
      label: opcion.label ?? opcion.nombre ?? '',
    }))
  }

  return Object.entries(origen ?? {}).map(([value, label]) => ({ value: String(value), label: String(label) }))
}
const tiposDocumentoOptions = fiscalOptions(props.data.tiposDocumento)
const condicionesIvaOptions = fiscalOptions(props.data.condicionesIva)
const fiscalLabel = (options, value) => options.find((opcion) => String(opcion.value) === String(value ?? ''))?.label ?? null
const clienteFiscalCompleto = (item) => Boolean(item)
  && String(item.identificacion_fiscal_tipo ?? '') !== ''
  && String(item.identificacion_fiscal ?? '').trim() !== ''
  && String(item.condicion_iva_receptor_id ?? '') !== ''

const fieldsByCatalog = {
  clientes: [
    { key: 'nombre', label: 'Nombre o razón social', required: true },
    { key: 'identificacion_fiscal_tipo', label: 'Tipo de documento', type: 'select', emptyLabel: 'Sin definir', options: tiposDocumentoOptions },
    { key: 'identificacion_fiscal', label: 'Número de documento (CUIT/DNI)' },
    { key: 'condicion_iva_receptor_id', label: 'Condición de IVA', type: 'select', emptyLabel: 'Sin definir', options: condicionesIvaOptions },
    { key: 'pais_exportacion_codigo', label: 'Código de país de exportación', type: 'text', maxlength: 10, inputmode: 'numeric', exportacion: true },
    { key: 'pais_exportacion_nombre', label: 'País de exportación', type: 'text', maxlength: 100, exportacion: true },
    { key: 'domicilio_exportacion', label: 'Domicilio de exportación', type: 'text', maxlength: 300, exportacion: true },
    { key: 'cuit_pais_cliente', label: 'CUIT del país del cliente', type: 'text', maxlength: 11, inputmode: 'numeric', exportacion: true },
    { key: 'id_impositivo_extranjero', label: 'Identificador impositivo del exterior', type: 'text', maxlength: 50, exportacion: true },
    { key: 'telefono', label: 'Teléfono', type: 'tel' },
    { key: 'email', label: 'Correo electrónico', type: 'email' },
  ],
  domicilios: [
    { key: 'alias', label: 'Nombre del domicilio', required: true },
    { key: 'calle', label: 'Dirección', required: true },
    { key: 'localidad', label: 'Localidad', required: true },
    { key: 'provincia', label: 'Provincia / región' },
    { key: 'pais_id', label: 'País', type: 'country', required: true },
    { key: 'codigo_postal', label: 'Código postal' },
  ],
  'tipos-carga': [
    { key: 'nombre', label: 'Tipo de carga', required: true },
    { key: 'descripcion', label: 'Descripción' },
  ],
  'unidades-carga': [
    { key: 'nombre', label: 'Unidad de medida', required: true },
    { key: 'simbolo', label: 'Símbolo', required: true },
  ],
  'categorias-gasto': [
    { key: 'nombre', label: 'Categoría de gasto', required: true },
    { key: 'descripcion', label: 'Descripción' },
  ],
  conceptos: [
    { key: 'nombre', label: 'Nombre del concepto', required: true },
    {
      key: 'categoria',
      label: 'Aplica a',
      type: 'select',
      required: true,
      options: [
        { value: 'GASTO', label: 'Gastos' },
        { value: 'HABER', label: 'Haberes' },
        { value: 'AMBOS', label: 'Gastos y haberes' },
      ],
    },
    {
      key: 'unidad',
      label: 'Se mide por',
      type: 'select',
      required: true,
      options: [
        { value: 'DIA', label: 'Día' },
        { value: 'UNIDAD', label: 'Unidad' },
        { value: 'FIJO', label: 'Importe fijo' },
      ],
    },
    { key: 'importe_unitario', label: 'Importe unitario', type: 'number', min: 0, step: '0.01', required: true },
    { key: 'moneda', label: 'Moneda', type: 'currency' },
    { key: 'permite_editar_importe', label: 'Permitir editar el importe al cargarlo', type: 'checkbox' },
  ],
  'medios-pago': [
    { key: 'nombre', label: 'Medio de pago', required: true },
    { key: 'descripcion', label: 'Descripción' },
  ],
  'tipos-documento': [
    { key: 'nombre', label: 'Tipo de documento', required: true },
    { key: 'codigo', label: 'Código de referencia' },
    { key: 'descripcion', label: 'Descripción' },
  ],
  liquidaciones: [
    { key: 'empleado_id', label: 'Empleado', type: 'employee', required: true },
    { key: 'porcentaje', label: 'Porcentaje de liquidación', type: 'number', min: 0, max: 100, step: '0.01', required: true },
    { key: 'vigente_desde', label: 'Vigente desde', type: 'date', required: true },
    { key: 'vigente_hasta', label: 'Vigente hasta', type: 'date' },
  ],
}

const customerItems = computed(() => catalogs.value.clientes?.items ?? [])
const domicileItems = computed(() => catalogs.value.domicilios?.items ?? [])
const selectedCustomer = computed(() => customerItems.value.find((item) => String(item.id) === String(selectedCustomerId.value)) ?? null)
const customerDomiciles = computed(() => selectedCustomer.value
  ? domicileItems.value.filter((item) => String(item.cliente_id) === String(selectedCustomer.value.id))
  : [])
const visibleCustomers = computed(() => {
  const query = customerQuery.value.trim().toLocaleLowerCase('es')
  return customerItems.value.filter((item) => {
    const matchesStatus = customerStatus.value === 'all'
      || (customerStatus.value === 'active' ? Number(item.activo) === 1 : Number(item.activo) !== 1)
    const searchable = [item.nombre, item.identificacion_fiscal, item.telefono, item.email].join(' ').toLocaleLowerCase('es')
    return matchesStatus && (!query || searchable.includes(query))
  })
})
const selectedCatalog = computed(() => catalogs.value[selected.value] ?? { label: '', items: [] })
const conceptCategoryLabels = { GASTO: 'Gastos', HABER: 'Haberes', AMBOS: 'Gastos y haberes' }
const conceptUnitLabels = { DIA: 'por día', UNIDAD: 'por unidad', FIJO: 'importe fijo' }
const cotizacionItems = computed(() => catalogs.value.cotizaciones?.items ?? [])
const liquidationDefaultValue = computed(() => {
  const value = props.data.liquidationDefault
  return value === null || value === undefined || value === '' ? '' : Number(value)
})
const catalogFields = computed(() => fieldsByCatalog[formCatalog.value] ?? [])
const camposExportacionCliente = (fieldsByCatalog.clientes ?? []).filter((field) => field.exportacion)
const clienteConDatosExportacion = (item) => String(item?.condicion_iva_receptor_id ?? '') === '9'
  || camposExportacionCliente.some((field) => String(item?.[field.key] ?? '').trim() !== '')
const mostrarCamposExportacion = computed(() => formCatalog.value === 'clientes' && (
  String(form.value.condicion_iva_receptor_id ?? '') === '9'
  || camposExportacionCliente.some((field) => String(form.value[field.key] ?? '').trim() !== '')
))
const visibleCatalogFields = computed(() => catalogFields.value.filter((field) => !field.exportacion || mostrarCamposExportacion.value))
const formCatalogLabel = computed(() => catalogs.value[formCatalog.value]?.label ?? '')
const catalogItems = computed(() => {
  const query = catalogQuery.value.trim().toLocaleLowerCase('es')
  return (selectedCatalog.value.items ?? []).filter((item) => {
    const active = Number(item.activo) === 1
    const matchesStatus = catalogStatus.value === 'all'
      || (catalogStatus.value === 'active' ? active : !active)
    const text = catalogItemTitle(selected.value, item)
    const detail = catalogItemDetail(selected.value, item)
    return matchesStatus && (!query || `${text} ${detail}`.toLocaleLowerCase('es').includes(query))
  })
})
const actionForForm = computed(() => editing.value?.updateUrl ?? props.data.urls.create)

// Botones y campos compartidos (frontend/src/ui/buttons.js); antes esta pantalla tenía los suyos.
const inputClass = `mt-1 ${fieldClass}`

function catalogItemTitle(catalogKey, item) {
  if (catalogKey === 'liquidaciones') {
    return `${item.empleado_nombre} ${item.empleado_apellido} · ${item.porcentaje}%`
  }
  return [item.nombre, item.simbolo].filter(Boolean).join(' · ')
}

function catalogItemDetail(catalogKey, item) {
  if (catalogKey === 'liquidaciones') {
    return `Vigencia: ${item.vigente_desde}${item.vigente_hasta ? ` a ${item.vigente_hasta}` : ' en adelante'}`
  }
  if (catalogKey === 'conceptos') {
    const amount = Number(item.importe_unitario ?? 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 4 })
    const editable = Number(item.permite_editar_importe) === 1 ? 'importe editable' : 'importe fijo'
    return `${conceptCategoryLabels[item.categoria] ?? item.categoria} · ${conceptUnitLabels[item.unidad] ?? item.unidad} · ${item.moneda ?? 'ARS'} ${amount} · ${editable}`
  }
  return [item.identificacion_fiscal, item.telefono, item.email, item.codigo, item.descripcion].filter(Boolean).join(' · ')
}

function selectCatalog(key) {
  selected.value = key
  catalogQuery.value = ''
  catalogStatus.value = 'all'
  if (key === 'clientes' && !selectedCustomer.value && customerItems.value.length) {
    selectedCustomerId.value = customerItems.value[0].id
  }
}

function openCreate(catalogKey = selected.value, defaults = {}) {
  formCatalog.value = catalogKey
  editing.value = null
  form.value = { ...defaults }
  if (catalogKey === 'conceptos') {
    form.value.moneda = defaults.moneda ?? 'ARS'
    form.value.permite_editar_importe = defaults.permite_editar_importe ?? true
  }
  editorOpen.value = true
}

function openEdit(catalogKey, item) {
  formCatalog.value = catalogKey
  editing.value = item
  form.value = Object.fromEntries((fieldsByCatalog[catalogKey] ?? []).map(({ key }) => [key, item[key] ?? '']))
  if (catalogKey === 'domicilios') form.value.cliente_id = item.cliente_id
  if (catalogKey === 'conceptos') {
    form.value.moneda = item.moneda || 'ARS'
    form.value.permite_editar_importe = Number(item.permite_editar_importe) === 1
  }
  editorOpen.value = true
}

function closeEditor() {
  editorOpen.value = false
  editing.value = null
  form.value = {}
}

function statusMessage(item) {
  return Number(item.activo) === 1
    ? 'Dejará de aparecer en nuevos registros; el historial se conserva.'
    : 'Volverá a estar disponible para nuevos registros.'
}
</script>

<template>
  <div class="mx-auto w-full max-w-[90rem] space-y-6 p-4 sm:p-6 lg:p-8">
    <PageHeading eyebrow="Viajes · Configuración" title="Maestros de viajes" description="Administrá los datos que se reutilizan al planificar y cerrar viajes. Los registros inactivos se conservan en el historial." />

    <div v-if="props.data.flash?.success" class="rounded-2xl bg-success-subtle px-4 py-3 text-sm font-medium text-success-strong" role="status">{{ props.data.flash.success }}</div>
    <div v-if="props.data.flash?.error" class="rounded-2xl bg-danger-subtle px-4 py-3 text-sm font-medium text-danger-strong" role="alert">{{ props.data.flash.error }}</div>

    <nav class="space-y-3" aria-label="Catálogos de la empresa">
      <div>
        <h2 class="text-sm font-semibold text-ink">Catálogos de la empresa</h2>
        <p class="mt-1 text-sm text-ink-muted">Elegí qué información querés administrar.</p>
      </div>
      <div class="ui-tabs" role="tablist" aria-label="Maestros de viajes">
        <button
          v-for="key in catalogKeys"
          :key="key"
          type="button"
          role="tab"
          :aria-selected="selected === key"
          :class="selected === key ? primaryButton : secondaryButton"
          @click="selectCatalog(key)"
        >
          {{ catalogs[key].label }}
        </button>
      </div>
    </nav>

    <section v-if="selected === 'clientes'" class="grid min-w-0 gap-4 lg:grid-cols-[minmax(17rem,0.36fr)_minmax(0,0.64fr)]">
      <aside class="min-w-0 overflow-hidden rounded-card bg-surface-raised shadow-card">
        <div class="space-y-4 border-b border-border-subtle p-4 sm:p-5">
          <div class="flex items-start justify-between gap-3">
            <div>
              <h2 class="text-lg font-semibold text-ink">Clientes</h2>
              <p class="mt-1 text-sm text-ink-muted">{{ customerItems.length }} {{ customerItems.length === 1 ? 'registro' : 'registros' }}</p>
            </div>
            <button v-if="props.data.canEdit" type="button" :class="primaryButton" @click="openCreate('clientes')">Nuevo cliente</button>
          </div>
          <label class="block">
            <span class="sr-only">Buscar clientes</span>
            <input v-model="customerQuery" type="search" class="w-full rounded-pill border border-transparent bg-surface-muted px-3 py-2.5 text-sm text-ink placeholder:text-ink-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="Buscar por nombre, CUIT o contacto">
          </label>
          <label class="block">
            <span class="sr-only">Filtrar clientes por estado</span>
            <select v-model="customerStatus" class="w-full rounded-pill border border-transparent bg-surface-muted px-3 py-2.5 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20">
              <option value="all">Todos los estados</option>
              <option value="active">Activos</option>
              <option value="inactive">Inactivos</option>
            </select>
          </label>
        </div>

        <ul v-if="visibleCustomers.length" class="max-h-[42rem] divide-y divide-border-subtle overflow-y-auto" aria-label="Clientes">
          <li v-for="customer in visibleCustomers" :key="customer.id">
            <button
              type="button"
              class="flex min-h-[4.5rem] w-full items-center justify-between gap-3 border-l-2 px-4 py-3 text-left transition hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary sm:px-5"
              :class="String(selectedCustomerId) === String(customer.id) ? 'border-primary bg-primary-subtle' : 'border-transparent'"
              :aria-pressed="String(selectedCustomerId) === String(customer.id)"
              @click="selectedCustomerId = customer.id"
            >
              <span class="min-w-0">
                <span class="block truncate text-sm font-semibold text-ink">{{ customer.nombre }}</span>
                <span class="mt-1 block truncate text-xs text-ink-muted">{{ customer.identificacion_fiscal || 'Sin CUIT informado' }}</span>
              </span>
              <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold" :class="Number(customer.activo) === 1 ? 'bg-emerald-100 text-emerald-800' : 'bg-surface-muted text-ink'">
                {{ Number(customer.activo) === 1 ? 'Activo' : 'Inactivo' }}
              </span>
            </button>
          </li>
        </ul>
        <div v-else class="px-5 py-10 text-center">
          <h3 class="font-semibold text-ink">{{ customerItems.length ? 'No encontramos clientes' : 'Todavía no hay clientes' }}</h3>
          <p class="mt-1 text-sm text-ink-muted">{{ customerItems.length ? 'Probá con otro nombre, CUIT o estado.' : 'Cuando agregues un cliente, aparecerá acá.' }}</p>
        </div>
      </aside>

      <section v-if="selectedCustomer" class="min-w-0 space-y-5 rounded-card bg-surface-raised p-4 sm:p-6 shadow-card" aria-labelledby="customer-title">
        <header class="flex flex-col gap-4 pb-1 sm:flex-row sm:items-start sm:justify-between">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-3">
              <h2 id="customer-title" class="text-xl font-bold tracking-tight text-ink">{{ selectedCustomer.nombre }}</h2>
              <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="Number(selectedCustomer.activo) === 1 ? 'bg-emerald-100 text-emerald-800' : 'bg-surface-muted text-ink'">
                {{ Number(selectedCustomer.activo) === 1 ? 'Activo' : 'Inactivo' }}
              </span>
            </div>
            <p class="mt-1 text-sm text-ink-muted">{{ selectedCustomer.identificacion_fiscal || 'Sin CUIT informado' }}</p>
          </div>
          <div v-if="props.data.canEdit" class="flex shrink-0 flex-wrap gap-2">
            <button type="button" :class="secondaryButton" @click="openEdit('clientes', selectedCustomer)">Editar</button>
            <form method="post" :action="selectedCustomer.statusUrl" :data-confirm="Number(selectedCustomer.activo) === 1 ? '' : undefined" :data-confirm-title="Number(selectedCustomer.activo) === 1 ? '¿Inactivar este cliente?' : undefined" :data-confirm-text="Number(selectedCustomer.activo) === 1 ? statusMessage(selectedCustomer) : undefined" :data-confirm-button="Number(selectedCustomer.activo) === 1 ? 'Inactivar' : undefined" :data-confirm-danger="Number(selectedCustomer.activo) === 1 ? 'true' : undefined">
              <input type="hidden" :name="props.data.csrf.name" :value="props.data.csrf.hash">
              <input type="hidden" name="activo" :value="Number(selectedCustomer.activo) === 1 ? 0 : 1">
              <button type="submit" :class="secondaryButton">{{ Number(selectedCustomer.activo) === 1 ? 'Inactivar' : 'Reactivar' }}</button>
            </form>
          </div>
        </header>

        <section aria-labelledby="customer-data-title">
          <h3 id="customer-data-title" class="text-base font-semibold text-ink">Datos del cliente</h3>
          <dl class="mt-4 grid gap-x-8 gap-y-4 sm:grid-cols-2">
            <div>
              <dt class="text-sm text-ink-muted">Nombre o razón social</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.nombre }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Tipo de documento</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ fiscalLabel(tiposDocumentoOptions, selectedCustomer.identificacion_fiscal_tipo) || 'Sin definir' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">CUIT / identificación fiscal</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.identificacion_fiscal || 'Sin informar' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Condición de IVA</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ fiscalLabel(condicionesIvaOptions, selectedCustomer.condicion_iva_receptor_id) || 'Sin definir' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Estado para facturar</dt>
              <dd class="mt-1 text-sm font-medium" data-testid="cliente-fiscal-estado">
                <span v-if="clienteFiscalCompleto(selectedCustomer)" class="text-success-strong">Listo para facturar</span>
                <span v-else class="font-semibold text-warning-foreground">Incompleto para facturar</span>
              </dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Teléfono</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.telefono || 'Sin informar' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Correo electrónico</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.email || 'Sin informar' }}</dd>
            </div>
          </dl>
        </section>

        <section v-if="clienteConDatosExportacion(selectedCustomer)" class="border-t border-border-subtle pt-5" aria-labelledby="customer-export-title" data-testid="cliente-exportacion">
          <h3 id="customer-export-title" class="text-base font-semibold text-ink">Datos de exportación</h3>
          <p class="mt-1 text-sm text-ink-muted">Se usan al emitir una Factura E (exportación).</p>
          <dl class="mt-4 grid gap-x-8 gap-y-4 sm:grid-cols-2">
            <div>
              <dt class="text-sm text-ink-muted">País de exportación</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink" data-testid="cliente-exportacion-pais">{{ selectedCustomer.pais_exportacion_nombre || 'Sin informar' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Código de país de exportación</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.pais_exportacion_codigo || 'Sin informar' }}</dd>
            </div>
            <div class="sm:col-span-2">
              <dt class="text-sm text-ink-muted">Domicilio de exportación</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.domicilio_exportacion || 'Sin informar' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">CUIT del país del cliente</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.cuit_pais_cliente || 'Sin informar' }}</dd>
            </div>
            <div>
              <dt class="text-sm text-ink-muted">Identificador impositivo del exterior</dt>
              <dd class="mt-1 break-words text-sm font-medium text-ink">{{ selectedCustomer.id_impositivo_extranjero || 'Sin informar' }}</dd>
            </div>
          </dl>
        </section>

        <section class="border-t border-border-subtle pt-5" aria-labelledby="customer-domiciles-title">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <h3 id="customer-domiciles-title" class="text-base font-semibold text-ink">Domicilios del cliente</h3>
              <p class="mt-1 text-sm text-ink-muted">{{ customerDomiciles.length }} {{ customerDomiciles.length === 1 ? 'domicilio guardado' : 'domicilios guardados' }}</p>
            </div>
            <button v-if="props.data.canEdit" type="button" :class="primaryButton" :disabled="Number(selectedCustomer.activo) !== 1" @click="openCreate('domicilios', { cliente_id: selectedCustomer.id })">Agregar domicilio</button>
          </div>

          <div v-if="customerDomiciles.length" class="mt-4 overflow-x-auto">
            <table class="ui-table w-full min-w-[38rem] border-separate border-spacing-0 text-left text-sm">
              <thead>
                <tr class="bg-surface-muted text-xs font-semibold text-ink-muted">
                  <th class="rounded-l-lg px-3 py-3">Domicilio</th>
                  <th class="px-3 py-3">Localidad</th>
                  <th class="px-3 py-3">País</th>
                  <th class="px-3 py-3">Estado</th>
                  <th class="rounded-r-lg px-3 py-3 text-right">Acciones</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="domicile in customerDomiciles" :key="domicile.id" class="border-b border-border-subtle">
                  <td class="border-b border-border-subtle px-3 py-3">
                    <span class="block font-medium text-ink">{{ domicile.alias }}</span>
                    <span class="mt-1 block text-xs text-ink-muted">{{ domicile.calle }}<template v-if="domicile.codigo_postal"> · {{ domicile.codigo_postal }}</template></span>
                  </td>
                  <td class="border-b border-border-subtle px-3 py-3 text-ink">{{ domicile.localidad }}<template v-if="domicile.provincia">, {{ domicile.provincia }}</template></td>
                  <td class="border-b border-border-subtle px-3 py-3 text-ink">{{ domicile.pais_nombre }}</td>
                  <td class="border-b border-border-subtle px-3 py-3">
                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="Number(domicile.activo) === 1 ? 'bg-emerald-100 text-emerald-800' : 'bg-surface-muted text-ink'">
                      {{ Number(domicile.activo) === 1 ? 'Activo' : 'Inactivo' }}
                    </span>
                  </td>
                  <td class="border-b border-border-subtle px-3 py-3 text-right">
                    <div v-if="props.data.canEdit" class="inline-flex gap-2">
                      <button type="button" class="text-sm font-semibold text-primary hover:underline" @click="openEdit('domicilios', domicile)">Editar</button>
                      <form method="post" :action="domicile.statusUrl" :data-confirm="Number(domicile.activo) === 1 ? '' : undefined" :data-confirm-title="Number(domicile.activo) === 1 ? '¿Inactivar este domicilio?' : undefined" :data-confirm-text="Number(domicile.activo) === 1 ? statusMessage(domicile) : undefined" :data-confirm-button="Number(domicile.activo) === 1 ? 'Inactivar' : undefined" :data-confirm-danger="Number(domicile.activo) === 1 ? 'true' : undefined">
                        <input type="hidden" :name="props.data.csrf.name" :value="props.data.csrf.hash">
                        <input type="hidden" name="activo" :value="Number(domicile.activo) === 1 ? 0 : 1">
                        <button type="submit" class="text-sm font-semibold text-ink-muted hover:text-ink">{{ Number(domicile.activo) === 1 ? 'Inactivar' : 'Reactivar' }}</button>
                      </form>
                    </div>
                    <span v-else class="text-ink-muted">—</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="mt-4 rounded-xl border border-dashed border-border px-5 py-8 text-center">
            <h4 class="font-semibold text-ink">Este cliente todavía no tiene domicilios</h4>
            <p class="mt-1 text-sm text-ink-muted">Podés guardar sus direcciones para reutilizarlas al cargar viajes aprobados.</p>
          </div>
        </section>
      </section>

      <section v-else class="flex min-h-72 items-center justify-center rounded-card bg-surface-raised p-8 text-center shadow-card lg:col-start-2 lg:row-start-1">
        <div>
          <h2 class="font-semibold text-ink">Seleccioná un cliente</h2>
          <p class="mt-1 text-sm text-ink-muted">Sus datos y domicilios aparecerán acá.</p>
        </div>
      </section>
    </section>

    <section v-else-if="selected === 'cotizaciones'" class="overflow-hidden rounded-card bg-surface-raised shadow-card">
      <header class="p-4 sm:p-5">
        <h2 class="text-lg font-semibold text-ink">Cotizaciones</h2>
        <p class="mt-1 max-w-3xl text-sm text-ink-muted">Definí cuántos pesos vale cada moneda. Se usan como valor inicial al cargar viajes y gastos; cada movimiento conserva la cotización con la que se guardó.</p>
      </header>

      <form v-if="props.data.canEdit" method="post" :action="props.data.urls.exchangeRates">
        <input type="hidden" :name="props.data.csrf.name" :value="props.data.csrf.hash">
        <div class="divide-y divide-border-subtle">
          <div v-for="currency in cotizacionItems" :key="currency.moneda" class="grid gap-3 p-4 sm:grid-cols-[minmax(0,1fr)_14rem] sm:items-center sm:p-5">
            <div>
              <p class="font-semibold text-ink"><strong>{{ currency.moneda }}</strong> · {{ currency.nombre }}</p>
              <p class="mt-1 text-sm text-ink-muted">Cotización en pesos argentinos</p>
            </div>
            <div>
              <label class="block">
                <span class="sr-only">Cotización de {{ currency.moneda }} a ARS</span>
                <input v-if="currency.moneda === 'ARS'" value="1" type="text" disabled :class="inputClass">
                <input v-else :name="`cotizaciones[${currency.moneda}]`" :value="currency.cotizacion ?? ''" type="number" min="0.000001" step="0.000001" inputmode="decimal" placeholder="Ej. 1250,50" :class="inputClass">
              </label>
              <p v-if="currency.moneda === 'ARS'" class="mt-1 text-xs text-ink-muted">El peso argentino siempre vale 1.</p>
              <p v-else-if="currency.cotizacion === null" class="mt-1 text-xs text-ink-muted">Sin cotización configurada.</p>
            </div>
          </div>
        </div>
        <div class="flex justify-end border-t border-border-subtle p-4 sm:p-5">
          <button type="submit" :class="primaryButton">Guardar cotizaciones</button>
        </div>
      </form>

      <div v-else class="divide-y divide-border-subtle">
        <div v-for="currency in cotizacionItems" :key="currency.moneda" class="flex items-center justify-between gap-4 p-4 sm:p-5">
          <p class="font-semibold text-ink"><strong>{{ currency.moneda }}</strong> · {{ currency.nombre }}</p>
          <p class="text-sm text-ink-muted">{{ currency.cotizacion === null ? 'Sin cotización' : `1 ${currency.moneda} = $ ${currency.cotizacion}` }}</p>
        </div>
      </div>
    </section>

    <section v-else class="overflow-hidden rounded-card bg-surface-raised shadow-card">
      <header class="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
        <div>
          <h2 class="text-lg font-semibold text-ink">{{ selectedCatalog.label }}</h2>
          <p class="mt-1 text-sm text-ink-muted">Los registros inactivos se conservan para mantener la historia.</p>
        </div>
        <button v-if="props.data.canEdit" type="button" :class="primaryButton" @click="openCreate(selected)">Agregar {{ selectedCatalog.label.toLocaleLowerCase('es') }}</button>
      </header>

      <div v-if="selected === 'liquidaciones'" class="border-b border-border-subtle p-4 sm:p-5">
        <h3 class="text-sm font-semibold text-ink">Porcentaje por defecto de la empresa</h3>
        <p class="mt-1 max-w-3xl text-sm text-ink-muted">
          Se usa cuando el chofer no tiene un porcentaje propio vigente en el maestro: es el respaldo para los
          choferes que se dan de alta después de la última carga. Si lo dejás vacío, sus viajes quedan sin comisión.
        </p>
        <form v-if="props.data.canEdit" method="post" :action="props.data.urls.liquidationDefault" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
          <input type="hidden" :name="props.data.csrf.name" :value="props.data.csrf.hash">
          <label class="block">
            <span class="text-sm font-medium text-ink">Porcentaje</span>
            <input
              type="number"
              name="porcentaje_defecto"
              min="0"
              max="100"
              step="0.01"
              inputmode="decimal"
              :value="liquidationDefaultValue"
              placeholder="Ej. 14"
              :class="inputClass"
            >
          </label>
          <button type="submit" :class="primaryButton">Guardar porcentaje por defecto</button>
        </form>
        <p v-else class="mt-4 text-sm font-semibold text-ink">
          {{ liquidationDefaultValue === null ? 'Sin porcentaje por defecto: los choferes sin fila en el maestro quedan sin comisión.' : `${liquidationDefaultValue}%` }}
        </p>
      </div>
      <div v-if="selectedCatalog.items?.length" class="flex flex-col gap-3 border-b border-border-subtle p-4 sm:flex-row sm:items-center sm:p-5">
        <label class="block min-w-0 flex-1">
          <span class="sr-only">Buscar en {{ selectedCatalog.label }}</span>
          <input v-model="catalogQuery" type="search" class="w-full rounded-pill border border-transparent bg-surface-muted px-3 py-2.5 text-sm text-ink placeholder:text-ink-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="Buscar por nombre o descripción">
        </label>
        <label>
          <span class="sr-only">Filtrar por estado</span>
          <select v-model="catalogStatus" class="w-full rounded-pill border border-transparent bg-surface-muted px-3 py-2.5 text-sm text-ink sm:w-48">
            <option value="all">Todos los estados</option>
            <option value="active">Activos</option>
            <option value="inactive">Inactivos</option>
          </select>
        </label>
      </div>
      <ul v-if="catalogItems.length" class="divide-y divide-border-subtle">
        <li v-for="item in catalogItems" :key="item.id" class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
          <div class="min-w-0">
            <h3 class="font-semibold text-ink">{{ catalogItemTitle(selected, item) }}</h3>
            <p v-if="catalogItemDetail(selected, item)" class="mt-1 break-words text-sm text-ink-muted">{{ catalogItemDetail(selected, item) }}</p>
            <span class="mt-2 inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="Number(item.activo) === 1 ? 'bg-emerald-100 text-emerald-800' : 'bg-surface-muted text-ink'">{{ Number(item.activo) === 1 ? 'Activo' : 'Inactivo' }}</span>
          </div>
          <div v-if="props.data.canEdit" class="flex shrink-0 gap-2">
            <button type="button" :class="secondaryButton" @click="openEdit(selected, item)">Editar</button>
            <form method="post" :action="item.statusUrl" :data-confirm="Number(item.activo) === 1 ? '' : undefined" :data-confirm-title="Number(item.activo) === 1 ? '¿Inactivar este registro?' : undefined" :data-confirm-text="Number(item.activo) === 1 ? statusMessage(item) : undefined" :data-confirm-button="Number(item.activo) === 1 ? 'Inactivar' : undefined" :data-confirm-danger="Number(item.activo) === 1 ? 'true' : undefined">
              <input type="hidden" :name="props.data.csrf.name" :value="props.data.csrf.hash">
              <input type="hidden" name="activo" :value="Number(item.activo) === 1 ? 0 : 1">
              <button type="submit" :class="secondaryButton">{{ Number(item.activo) === 1 ? 'Inactivar' : 'Reactivar' }}</button>
            </form>
          </div>
        </li>
      </ul>
      <div v-else class="px-5 py-10 text-center">
        <h3 class="font-semibold text-ink">{{ selectedCatalog.items?.length ? 'No hay resultados para esta búsqueda' : 'Todavía no hay registros' }}</h3>
        <p class="mt-1 text-sm text-ink-muted">{{ selectedCatalog.items?.length ? 'Probá con otro término o estado.' : 'Agregá el primero para empezar a usarlo en los viajes.' }}</p>
      </div>
    </section>

    <details class="rounded-card bg-surface-raised shadow-card">
      <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-ink">Monedas y países disponibles · Solo consulta</summary>
      <div class="grid gap-5 border-t border-border-subtle p-4 sm:grid-cols-2">
        <section>
          <h2 class="text-sm font-semibold text-ink">Monedas</h2>
          <ul class="mt-3 flex flex-wrap gap-2">
            <li v-for="currency in props.data.currencies" :key="currency.id" class="rounded-lg bg-surface-muted px-3 py-2 text-sm text-ink"><strong>{{ currency.codigo }}</strong> · {{ currency.nombre }}</li>
          </ul>
        </section>
        <section>
          <h2 class="text-sm font-semibold text-ink">Países</h2>
          <ul class="mt-3 flex flex-wrap gap-2">
            <li v-for="country in props.data.countries" :key="country.id" class="rounded-lg bg-surface-muted px-3 py-2 text-sm text-ink">{{ country.nombre }} <span class="text-ink-muted">({{ country.codigo_iso }})</span></li>
          </ul>
        </section>
      </div>
    </details>

    <Teleport to="body">
      <div v-if="editorOpen" class="fixed inset-0 z-50 flex items-end justify-center bg-black/60 p-0 sm:items-center sm:p-6" @click.self="closeEditor" @keydown.esc.window="closeEditor">
        <section class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-t-2xl border border-border bg-surface-raised p-5 shadow-2xl sm:rounded-2xl sm:p-6" role="dialog" aria-modal="true" :aria-labelledby="'trip-master-editor-title'">
          <header class="flex items-start justify-between gap-4">
            <div>
              <p class="text-xs font-bold uppercase tracking-wide text-primary">{{ editing ? 'Editar registro' : 'Nuevo registro' }}</p>
              <h2 id="trip-master-editor-title" class="mt-1 text-xl font-semibold text-ink">{{ formCatalogLabel }}</h2>
              <p v-if="formCatalog === 'domicilios' && selectedCustomer" class="mt-1 text-sm text-ink-muted">Para {{ selectedCustomer.nombre }}</p>
            </div>
            <button type="button" :class="secondaryButton" aria-label="Cerrar formulario" @click="closeEditor">Cerrar</button>
          </header>

          <p v-if="formCatalog === 'liquidaciones' && props.data.employees.length === 0" class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Para configurar porcentajes necesitás permiso para consultar empleados activos de tu empresa.</p>
          <form class="mt-5 space-y-4" method="post" :action="actionForForm">
            <input type="hidden" :name="props.data.csrf.name" :value="props.data.csrf.hash">
            <input v-if="!editing" type="hidden" name="catalogo" :value="formCatalog">
            <input v-if="formCatalog === 'domicilios'" type="hidden" name="cliente_id" :value="form.cliente_id">
            <template v-if="formCatalog === 'clientes' && !mostrarCamposExportacion">
              <input v-for="field in camposExportacionCliente" :key="`hidden-${field.key}`" type="hidden" :name="field.key" :value="form[field.key] ?? ''">
            </template>
            <label v-for="field in visibleCatalogFields" :key="field.key" :class="field.type === 'checkbox' ? 'flex items-center gap-3 rounded-lg border border-border-subtle px-3 py-3 text-sm font-medium text-ink' : 'block text-sm font-medium text-ink'">
              <template v-if="field.type === 'checkbox'">
                <input type="hidden" :name="field.key" value="0">
                <input v-model="form[field.key]" type="checkbox" :name="field.key" value="1" class="size-4 rounded border-border text-primary focus:ring-primary">
                <span>{{ field.label }}</span>
              </template>
              <template v-else>
                {{ field.label }} <span v-if="field.required" class="text-red-700">*</span>
                <select v-if="field.type === 'country'" v-model="form[field.key]" :name="field.key" :required="field.required" :class="inputClass">
                  <option value="">Elegí un país</option><option v-for="country in props.data.countries.filter((row) => Number(row.activo))" :key="country.id" :value="country.id">{{ country.nombre }}</option>
                </select>
                <select v-else-if="field.type === 'employee'" v-model="form[field.key]" :name="field.key" :required="field.required" :disabled="props.data.employees.length === 0" :class="inputClass">
                  <option value="">Elegí un empleado</option><option v-for="employee in props.data.employees" :key="employee.id" :value="employee.id">{{ employee.name }}</option>
                </select>
                <select v-else-if="field.type === 'select'" v-model="form[field.key]" :name="field.key" :required="field.required" :class="inputClass">
                  <option value="">{{ field.emptyLabel ?? 'Elegí una opción' }}</option>
                  <option v-for="option in field.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <select v-else-if="field.type === 'currency'" v-model="form[field.key]" :name="field.key" :class="inputClass">
                  <option v-for="currency in props.data.currencies" :key="currency.id" :value="currency.codigo">{{ currency.codigo }} · {{ currency.nombre }}</option>
                </select>
                <textarea v-else-if="field.key === 'descripcion'" v-model="form[field.key]" :name="field.key" rows="3" :class="inputClass" />
                <input v-else v-model="form[field.key]" :name="field.key" :type="field.type ?? 'text'" :min="field.min" :max="field.max" :maxlength="field.maxlength" :inputmode="field.inputmode" :step="field.step" :required="field.required" :class="inputClass">
              </template>
            </label>
            <div class="flex flex-col-reverse gap-2 border-t border-border-subtle pt-4 sm:flex-row sm:justify-end">
              <button type="button" :class="secondaryButton" @click="closeEditor">Cancelar</button>
              <button type="submit" :disabled="formCatalog === 'liquidaciones' && props.data.employees.length === 0" :class="primaryButton">{{ editing ? 'Guardar cambios' : 'Guardar' }}</button>
            </div>
          </form>
        </section>
      </div>
    </Teleport>
  </div>
</template>
