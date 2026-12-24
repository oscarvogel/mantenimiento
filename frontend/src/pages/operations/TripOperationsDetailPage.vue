<script setup>
import * as uiLabels from '../../ui/labels.js'
import * as format from '../../ui/format.js'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { ArrowDownTrayIcon, ArrowUpTrayIcon, BanknotesIcon, BeakerIcon, BookOpenIcon, ChartBarIcon, CheckCircleIcon, CurrencyDollarIcon, PencilSquareIcon, ReceiptPercentIcon, XCircleIcon } from '@heroicons/vue/24/outline'
import PageHeading from './components/PageHeading.vue'
import PanelCard from './components/PanelCard.vue'
import AutocompleteSelect from './components/AutocompleteSelect.vue'
import DateTimeDmyInput from './components/DateTimeDmyInput.vue'
import LocalityCreateModal from './components/LocalityCreateModal.vue'
import TripConceptCreateModal from './components/TripConceptCreateModal.vue'
import TripExpenseCategoryCreateModal from './components/TripExpenseCategoryCreateModal.vue'
import TripSettlementPaymentModal from './components/TripSettlementPaymentModal.vue'
import TripLegLiquidationBasisFields from './components/TripLegLiquidationBasisFields.vue'
import { fieldClass, primaryButton, secondaryButton, dangerButton, nowLocal } from './helpers.js'
import { billingStateLabel, billingStateTone, puedeSeleccionarAhora, puedeSeleccionarTramo, facturaDeViajeUrl, comprobanteUrl } from './facturacionViaje.js'
import { legAmountDisplay } from './legAmountDisplay.js'
import { useAlerts } from '../../composables/useAlerts.js'
import {
  effectiveLiquidationRate,
  emptyLiquidationBasis,
  legMoneyFromServer,
  liquidationBasisFromServer,
  liquidationCurrency,
  liquidationRateDisabled,
  onInvoiceCurrencyChange,
  onLiquidationCurrencyChange,
  onLiquidationInPesos,
} from '../../composables/useTripLegMoney.js'

const props = defineProps({ data: { type: Object, required: true } })

const trip = computed(() => props.data.trip ?? {})
const assignments = computed(() => props.data.assignments ?? [])
const stops = computed(() => props.data.stops ?? [])
const fuel = computed(() => props.data.fuel ?? [])
// La vista previa de importación llega en un render posterior al POST del
// archivo: la pantalla sigue siendo el viaje, con una sección de revisión.
const fuelImport = computed(() => props.data.fuelImport ?? null)
const fuelImportRows = computed(() => fuelImport.value?.rows ?? [])
const fuelImportSummary = computed(() => fuelImport.value?.summary ?? {})
const fuelImportStatusTone = {
  IMPORTABLE: 'bg-success-subtle text-success-strong',
  DUPLICATE: 'bg-warning-subtle text-warning-strong',
  EXCLUDED: 'bg-surface-muted text-ink-muted',
  INVALID: 'bg-danger-subtle text-danger-strong',
}
const fuelImportStatusLabel = {
  IMPORTABLE: 'Importar',
  DUPLICATE: 'Ya cargada',
  EXCLUDED: 'No entra',
  INVALID: 'Revisar',
}
const fuelImportDialog = ref(null)
const openFuelImport = () => fuelImportDialog.value?.showModal()
const tripPlate = computed(() => assignments.value.find((assignment) => assignment.rol === 'TRACTOR')?.patente ?? '')
const expenses = computed(() => props.data.expenses ?? [])
const cashMovements = computed(() => props.data.cashMovements ?? [])
const otherEarnings = computed(() => props.data.otherEarnings ?? [])
const logbook = computed(() => props.data.logbook ?? [])
const settlement = computed(() => props.data.settlement ?? null)
const settlementPayment = computed(() => props.data.settlement_payment ?? null)
const canMarkSettlementPaid = computed(() => Boolean(props.data.canMarkSettlementPaid))
const canVoidSettlementPayment = computed(() => Boolean(props.data.canVoidSettlementPayment))
const settlementDialog = ref(null)
const openSettlementPayment = () => { settlementDialog.value = 'pay' }
const openSettlementVoid = () => { settlementDialog.value = 'void' }
const totals = computed(() => props.data.totals ?? {})
const legs = computed(() => props.data.legs ?? [])
// Facturación desde el viaje (H3c): el backend dice qué tramo es facturable,
// con qué comprobante y el estado agregado. La selección se limita a un
// cliente por factura, igual que la regla del servidor.
const facturacion = computed(() => props.data.facturacion ?? null)
const canInvoice = computed(() => Boolean(facturacion.value?.puede_emitir && props.data.links?.billingCreate))
const seleccion = reactive({})
const tramosSeleccionados = computed(() => legs.value.filter((leg) => Boolean(seleccion[leg.id])))
const facturarSeleccionadosUrl = computed(() => facturaDeViajeUrl(
  props.data.links?.billingCreate,
  trip.value.id,
  tramosSeleccionados.value.map((leg) => leg.id),
))
const puedeSeleccionarLeg = (leg) => puedeSeleccionarAhora(leg, tramosSeleccionados.value)
const facturarUnoUrl = (leg) => facturaDeViajeUrl(props.data.links?.billingCreate, trip.value.id, [leg.id])
const facturaLink = (leg) => comprobanteUrl(props.data.links?.billingBase, leg.facturacion?.comprobante_id)
const consumption = computed(() => props.data.consumption ?? {})
const options = computed(() => props.data.options ?? { expenseCategories: [], paymentMethods: [], currencies: [] })
// El listado de viajes envía su propia URL en «volver» para que este regreso
// recupere la misma página, el tamaño y los filtros (#532). Solo se acepta una
// ruta interna: nunca un destino externo.
const backHref = computed(() => {
  const fallback = props.data.backUrl ?? '/viajes/operativos'
  const volver = new URLSearchParams(window.location.search).get('volver')
  if (!volver || !volver.startsWith('/') || volver.startsWith('//')) return fallback
  return volver
})
// Los conceptos creados en esta pantalla se suman a los que ya venían del
// catálogo: el operador no tiene que salir del viaje ni recargar la página.
const createdConcepts = ref([])
const createdExpenseCategories = ref([])
const canCreateConcepts = computed(() => Boolean(props.data.canCreateConcepts))
const canCreateExpenseCategories = computed(() => Boolean(props.data.canCreateExpenseCategories))
const expenseConcepts = computed(() => [
  ...(options.value.expenseConcepts ?? []),
  ...createdConcepts.value.filter((concept) => ['GASTO', 'AMBOS'].includes(concept.categoria)),
])
const earningConcepts = computed(() => [
  ...(options.value.earningConcepts ?? []),
  ...createdConcepts.value.filter((concept) => ['HABER', 'AMBOS'].includes(concept.categoria)),
])
const csrf = computed(() => props.data.csrf ?? { name: 'csrf_test_name', hash: '' })
const canRegisterCosts = computed(() => Boolean(props.data.canRegisterCosts))
const canCompleteFuelPrices = computed(() => Boolean(props.data.canCompleteFuelPrices))
const fuelWithoutPrice = computed(() => Number(props.data.totals?.fuel_without_price ?? 0))
const canAddLegs = computed(() => Boolean(props.data.canAddLegs))
const canEdit = computed(() => Boolean(props.data.canEdit))
const canCancelTrip = computed(() => Boolean(props.data.canCancel))
const canCancelLegs = computed(() => Boolean(props.data.canCancelLegs))
const canCorrectLegs = computed(() => Boolean(props.data.canCorrectLegs))
const cancelledLegs = computed(() => props.data.cancelled_legs ?? [])
// Un único diálogo de anulación para el viaje y para cada tramo: motivo
// obligatorio y una confirmación clara de que no se puede deshacer.
const cancelDialog = ref(null)
const cancelTarget = ref(null)
const openTripCancel = () => {
  if (tripDialog.value?.open) tripDialog.value.close()
  cancelTarget.value = {
    kind: 'trip',
    action: `${props.data.links?.detail ?? ''}/cancelar`,
    field: 'motivo_cancelacion',
    title: `Anular el viaje #${props.data.trip?.numero ?? ''}`,
    description: 'El viaje queda Cancelado: no suma en fletes, márgenes, liquidación ni cuenta corriente, y libera el equipo y el chofer. Conserva todo su historial y el motivo queda registrado. No se puede deshacer.',
    button: 'Anular viaje',
  }
  nextTick(() => cancelDialog.value?.showModal())
}
const openLegCancel = (leg) => {
  if (legDialog.value?.open) legDialog.value.close()
  cancelTarget.value = {
    kind: 'leg',
    action: `${props.data.links?.legs ?? ''}/${leg.id}/anular`,
    field: 'motivo_anulacion',
    title: `Anular el tramo ${leg.orden}: ${leg.origen} → ${leg.destino}`,
    description: leg.tiene_cargas
      ? 'Este tramo tiene combustible o gastos imputados. Antes de anularlo, pasalos a otro tramo o dejalos sin tramo.'
      : 'El tramo deja de contar en fletes, comisión, liquidación y cuenta corriente. Conserva sus datos y el motivo queda registrado. No se puede deshacer.',
    button: 'Anular tramo',
  }
  nextTick(() => cancelDialog.value?.showModal())
}
const closeCancelDialog = () => { cancelTarget.value = null }
const editOptions = computed(() => props.data.editOptions ?? { branches: [], tractors: [], trailers: [], drivers: [] })
const canClose = computed(() => Boolean(props.data.canClose))
// El recorrido puede estar terminado aunque el viaje siga en curso: el
// cierre necesita fecha de regreso y odometro, y se sugieren con lo que hay.
const cierrePendiente = computed(() => Boolean(props.data.cierre_pendiente))
const fechaCierreSugerida = computed(() => String(props.data.fecha_cierre_sugerida ?? ''))
const kmCierreSugerido = computed(() => props.data.km_cierre_sugerido ?? '')
const kmCierreSugerencia = computed(() => props.data.km_cierre_sugerencia ?? null)
// Odómetro de regreso que el operador está por confirmar: arranca con la
// sugerencia y se recalcula el consumo con cada cambio, antes de cerrar.
const kmRegresoDraft = ref(kmCierreSugerido.value === '' ? '' : String(kmCierreSugerido.value))
watch(kmCierreSugerido, (value) => { kmRegresoDraft.value = value === '' ? '' : String(value) })
const kmCierreHint = computed(() => {
  const suggestion = kmCierreSugerencia.value
  if (!kmCierreSugerido.value) return ''
  if (suggestion?.source === 'TELEMETRIA') {
    const provider = suggestion.provider ? ` (${suggestion.provider})` : ''
    const observed = suggestion.observed_at ? ` del ${fmtDateTime(suggestion.observed_at)}` : ''
    return `Lectura de telemetría${provider}${observed}. Corregila si el tablero marca otra cosa.`
  }
  return 'Última lectura conocida del equipo. Corregilo si el tablero marca otra cosa.'
})
const closePreview = computed(() => {
  const departure = trip.value.km_salida === null || trip.value.km_salida === undefined ? null : Number(trip.value.km_salida)
  const arrival = kmRegresoDraft.value === '' ? null : Number(kmRegresoDraft.value)
  const liters = Number(totals.value.fuel_liters ?? 0)
  const range = consumption.value.typical_range ?? { min: 20, max: 60 }
  if (departure === null || arrival === null || !Number.isFinite(arrival)) {
    return { km: null, litersPer100: null, kmPerLiter: null, warning: '' }
  }
  const km = arrival - departure
  if (km <= 0) {
    return { km, litersPer100: null, kmPerLiter: null, warning: 'El odómetro de regreso tiene que ser mayor que el de salida. Revisá los dos contra el tablero.' }
  }
  if (liters <= 0) {
    const otros = Number(totals.value.fuel_liters_camara_fria ?? 0) + Number(totals.value.fuel_liters_urea ?? 0)
    return {
      km,
      litersPer100: null,
      kmPerLiter: null,
      warning: otros > 0
        ? 'Sólo hay cámara fría o urea: no hay litros del camión, el consumo va a quedar sin calcular.'
        : 'No hay litros cargados: el consumo del viaje va a quedar sin calcular.',
    }
  }
  const litersPer100 = Math.round((liters / km) * 1000) / 10
  const kmPerLiter = Math.round((km / liters) * 100) / 100
  let warning = ''
  if (litersPer100 > range.max) {
    warning = `El consumo da ${litersPer100.toLocaleString('es-AR')} L/100 km, más de lo normal para un camión (${range.min} a ${range.max}). Revisá el odómetro de salida y el de regreso, o si hay cargas que no son de este viaje.`
  } else if (litersPer100 < range.min) {
    warning = `El consumo da ${litersPer100.toLocaleString('es-AR')} L/100 km, menos de lo normal para un camión (${range.min} a ${range.max}). Revisá los odómetros o si falta cargar combustible.`
  }
  return { km, litersPer100, kmPerLiter, warning }
})
// Un regreso que no supera la salida no es un cierre posible: se bloquea en
// la pantalla, además de la regla del dominio que lo rechaza al guardar.
const closeKmInvalid = computed(() => closePreview.value.km !== null && closePreview.value.km <= 0)
const alerts = useAlerts()
// Las acciones del encabezado comparten un único formato: mismo alto, borde
// y tipografía, y el texto en una sola línea.
const headerAction = `${secondaryButton} gap-2 whitespace-nowrap`
const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char])
let closeConfirmed = false
const confirmClose = async (event) => {
  if (closeConfirmed) return
  event.preventDefault()
  if (closeBlocked.value || closeKmInvalid.value) return
  const form = event.currentTarget ?? event.target
  const preview = closePreview.value
  const rows = []
  if (preview.km !== null) rows.push(['Km recorridos', `${number(preview.km)} km`])
  if (preview.litersPer100 !== null) rows.push(['Consumo', `${preview.litersPer100.toLocaleString('es-AR')} L/100 km · ${preview.kmPerLiter.toLocaleString('es-AR')} km/L`])
  const table = rows.length
    ? `<dl class="ui-swal-summary">${rows.map(([label, value]) => `<div><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd></div>`).join('')}</dl>`
    : ''
  const warning = preview.warning ? `<p class="ui-swal-warning">${escapeHtml(preview.warning)}</p>` : ''
  const confirmed = await alerts.confirm({
    title: `¿Cerrar el viaje #${trip.value.numero}?`,
    html: `<p>Va a quedar <strong>Finalizado</strong> y ya no se va a poder editar.</p>${table}${warning}`,
    button: 'Cerrar viaje',
    cancel: 'Seguir revisando',
    icon: preview.warning ? 'warning' : 'question',
  })
  if (!confirmed) return
  closeConfirmed = true
  form.requestSubmit ? form.requestSubmit() : form.submit()
}
const currencies = computed(() => options.value.currencies?.length ? options.value.currencies : [{ code: 'ARS', label: 'Peso argentino' }])
const customerOptions = computed(() => (options.value.customers ?? []).map((customer) => ({ value: customer.id, label: customer.label, hint: customer.code ? `Código ${customer.code}` : '' })))
const localities = computed(() => options.value.localities ?? [])
const extraLocalities = ref([])
const localityOptions = computed(() => [...localities.value, ...extraLocalities.value].map((locality) => ({ value: locality.id, label: locality.label })))
const localityName = (localityId) => [...localities.value, ...extraLocalities.value].find((locality) => String(locality.id) === String(localityId))?.name ?? ''
const newLegOriginId = ref('')
const newLegDestinationId = ref('')
const newLegCustomerId = ref('')
const localityModalOpen = ref(false)
const localityModalName = ref('')
const localityTarget = ref({ scope: 'new', field: 'localidad_origen_id' })
const openLocalityModal = (field, name, scope = 'new') => {
  localityTarget.value = { scope, field }
  localityModalName.value = name
  localityModalOpen.value = true
}
const closeLocalityModal = () => {
  localityModalOpen.value = false
}
const applyCreatedLocality = (locality) => {
  if (!extraLocalities.value.some((item) => String(item.id) === String(locality.id))) {
    extraLocalities.value = [...extraLocalities.value, locality]
  }
  const target = localityTarget.value
  if (target.scope === 'leg' && legDraft.value) {
    if (target.field === 'localidad_destino_id') legDraft.value.destinationId = String(locality.id)
    else legDraft.value.originId = String(locality.id)
  } else if (target.field === 'localidad_destino_id') {
    newLegDestinationId.value = String(locality.id)
  } else {
    newLegOriginId.value = String(locality.id)
  }
  closeLocalityModal()
}
const newLegBasis = ref(emptyLiquidationBasis())
const newLegMoney = reactive({
  moneda: 'ARS',
  cotizacion: '1',
  moneda_liquidacion: 'ARS',
  cotizacion_liquidacion: '',
  liquidacion_segue_facturacion: true,
})
const rateFor = (code) => currencies.value.find((currency) => currency.code === code)?.rate
const setNewLegCurrency = () => {
  onInvoiceCurrencyChange(newLegMoney)
  if (newLegMoney.moneda !== 'ARS' && (newLegMoney.cotizacion === '' || newLegMoney.cotizacion === null)) {
    const rate = rateFor(newLegMoney.moneda)
    if (rate !== null && rate !== undefined && rate !== '') newLegMoney.cotizacion = String(rate)
  }
}
const setNewLegLiquidationCurrency = () => {
  onLiquidationCurrencyChange(newLegMoney)
  const currency = liquidationCurrency(newLegMoney)
  if (currency !== 'ARS' && !liquidationFollowsInvoice(newLegMoney) && (newLegMoney.cotizacion_liquidacion === '' || newLegMoney.cotizacion_liquidacion === null)) {
    const rate = rateFor(currency)
    if (rate !== null && rate !== undefined && rate !== '') newLegMoney.cotizacion_liquidacion = String(rate)
  }
}
const newLegLiquidationInPesos = () => { onLiquidationInPesos(newLegMoney) }
const dateValue = (value) => String(value ?? '').slice(0, 10)
const tripBranchId = computed(() => Number(trip.value.sucursal_id ?? 0))
const editTractorOptions = computed(() => (editOptions.value.tractors ?? [])
  .filter((equipment) => !tripBranchId.value || Number(equipment.branchId) === tripBranchId.value)
  .map((equipment) => ({
    value: equipment.id,
    label: equipment.label,
    hint: [equipment.type, equipment.lastKm !== null && equipment.lastKm !== undefined ? `Último km ${Number(equipment.lastKm).toLocaleString('es-AR')}` : ''].filter(Boolean).join(' · '),
    linkedTrailerIds: (equipment.linkedTrailerIds ?? []).map(String),
  })))
const editTrailerOptions = computed(() => (editOptions.value.trailers ?? [])
  .filter((equipment) => !tripBranchId.value || Number(equipment.branchId) === tripBranchId.value)
  .map((equipment) => ({
    value: equipment.id,
    label: equipment.label,
    hint: equipment.type ?? '',
    plate: equipment.plate ?? '',
  })))
const editDriverOptions = computed(() => (editOptions.value.drivers ?? []).map((driver) => ({
  value: driver.id,
  label: driver.label,
  hint: [driver.employeeNumber ? `Legajo ${driver.employeeNumber}` : '', driver.assignedEquipmentLabel ? `Asignado a ${driver.assignedEquipmentLabel}` : ''].filter(Boolean).join(' · '),
})))
const tripDialog = ref(null)
const tripDraft = ref(null)
const tripEditTractorBaseline = ref('')
const linkedTrailerIdsFor = (equipmentId) => {
  if (!equipmentId) return []
  const option = editTractorOptions.value.find((row) => String(row.value) === String(equipmentId))

  return option?.linkedTrailerIds ?? []
}
const trailerPlateFor = (trailerId) => editTrailerOptions.value.find((row) => String(row.value) === String(trailerId))?.plate ?? ''
const editTrailerHint = computed(() => {
  const plates = (tripDraft.value?.trailerIds ?? []).map(trailerPlateFor).filter(Boolean)
  if (plates.length === 0) return 'Sin semirremolque asignado.'
  if (plates.length === 1) return `Patente del semirremolque: ${plates[0]}`

  return `Bitrén: ${plates.join(' · ')}`
})
const openTripEdit = () => {
  const tractor = assignments.value.find((row) => row.rol === 'TRACTOR')
  const driverRows = assignments.value.filter((row) => row.rol === 'CHOFER' && row.empleado_id)
  const tractorId = tractor?.equipo_id ? String(tractor.equipo_id) : ''
  const assignedTrailerIds = assignments.value.filter((row) => row.rol === 'ACOPLADO' && row.equipo_id).map((row) => String(row.equipo_id))
  tripEditTractorBaseline.value = tractorId
  tripDraft.value = {
    tractorId,
    // Si el viaje todavia no tiene semirremolque, se completa con el que tiene
    // enganchado el camion: el operador ve la patente sin buscarla.
    trailerIds: assignedTrailerIds.length ? assignedTrailerIds : linkedTrailerIdsFor(tractorId),
    departure: dateValue(trip.value.fecha_salida_real ?? trip.value.fecha_salida_planificada),
    kmSalida: trip.value.km_salida ?? '',
    driverIds: driverRows.map((row) => String(row.empleado_id)),
    percentages: Object.fromEntries(driverRows.map((row) => [String(row.empleado_id), row.porcentaje_liquidacion ?? row.master_percentage ?? ''])),
    notes: trip.value.observaciones ?? '',
  }
  nextTick(() => tripDialog.value?.showModal())
}
const closeTripEdit = () => { tripDraft.value = null }
watch(
  () => tripDraft.value?.tractorId,
  (value) => {
    if (!tripDraft.value) return
    if (String(value ?? '') === String(tripEditTractorBaseline.value ?? '')) return
    // Al cambiar el tractor, el semirremolque queda con la patente que tiene
    // enganchada: el operador ve el dominio sin buscarlo a mano.
    tripDraft.value.trailerIds = linkedTrailerIdsFor(value)
  },
)
const legDialog = ref(null)
const legDraft = ref(null)
const legFormError = ref('')
const prepareLegDraft = (leg, correction = false) => {
  const extras = []
  if (leg.localidad_origen_id) extras.push({ id: leg.localidad_origen_id, name: leg.origen, label: leg.origen })
  if (leg.localidad_destino_id) extras.push({ id: leg.localidad_destino_id, name: leg.destino, label: leg.destino })
  const missing = extras.filter((locality) => ![...localities.value, ...extraLocalities.value].some((item) => String(item.id) === String(locality.id)))
  if (missing.length) extraLocalities.value = [...extraLocalities.value, ...missing]
  legFormError.value = ''
  legDraft.value = {
    id: leg.id,
    correction,
    reason: '',
    originId: leg.localidad_origen_id ? String(leg.localidad_origen_id) : '',
    destinationId: leg.localidad_destino_id ? String(leg.localidad_destino_id) : '',
    customerId: leg.cliente_id ? String(leg.cliente_id) : '',
    tonnes: leg.toneladas ?? '',
    km: leg.km ?? '',
    ...legMoneyFromServer(leg),
    invoiceAmount: leg.flete_facturacion ?? '',
    liquidationAmount: leg.flete_liquidacion ?? '',
    basis: liquidationBasisFromServer(leg),
    startDate: dateValue(leg.fecha_inicio),
    endDate: dateValue(leg.fecha_fin),
    notes: leg.observaciones ?? '',
  }
  nextTick(() => legDialog.value?.showModal())
}
const openLegEdit = (leg) => prepareLegDraft(leg, false)
const openLegCorrection = (leg) => prepareLegDraft(leg, true)
const closeLegEdit = () => {
  legDraft.value = null
  legFormError.value = ''
}
const submitLegEdit = (event) => {
  if (!legDraft.value?.correction) return
  const reason = String(legDraft.value.reason ?? '').trim()
  if (reason.length === 0) {
    event.preventDefault()
    legFormError.value = 'Indicá el motivo de la corrección del tramo.'
    return
  }
  if (reason.length < 5) {
    event.preventDefault()
    legFormError.value = 'El motivo de la corrección debe tener al menos 5 caracteres.'
    return
  }
  if (reason.length > 255) {
    event.preventDefault()
    legFormError.value = 'El motivo de la corrección no puede superar los 255 caracteres.'
    return
  }
  legFormError.value = ''
}
const setLegCurrency = () => {
  if (legDraft.value) {
    onInvoiceCurrencyChange(legDraft.value)
    if (legDraft.value.moneda !== 'ARS' && (legDraft.value.cotizacion === '' || legDraft.value.cotizacion === null)) {
      const rate = rateFor(legDraft.value.moneda)
      if (rate !== null && rate !== undefined && rate !== '') legDraft.value.cotizacion = String(rate)
    }
  }
}
const setLegLiquidationCurrency = () => {
  if (legDraft.value) {
    onLiquidationCurrencyChange(legDraft.value)
    const currency = liquidationCurrency(legDraft.value)
    if (currency !== 'ARS' && !liquidationFollowsInvoice(legDraft.value) && (legDraft.value.cotizacion_liquidacion === '' || legDraft.value.cotizacion_liquidacion === null)) {
      const rate = rateFor(currency)
      if (rate !== null && rate !== undefined && rate !== '') legDraft.value.cotizacion_liquidacion = String(rate)
    }
  }
}
const legLiquidationInPesos = () => {
  if (legDraft.value) onLiquidationInPesos(legDraft.value)
}
/** El importe original del flete, con su moneda, para el tooltip de la tabla. */
const legAmountTitle = (leg, kind) => legAmountDisplay(leg, kind).primary
const legInvoiceDisplay = (leg) => legAmountDisplay(leg, 'invoice')
const legLiquidationDisplay = (leg) => legAmountDisplay(leg, 'liquidation')
const legsWithoutAmounts = computed(() => totals.value.legs_without_amounts ?? [])
const legsWithoutEndDate = computed(() => legs.value.filter((leg) => {
  const end = String(leg.fecha_fin ?? '').trim()
  return end === '' || end.startsWith('0000-00-00')
}).map((leg) => leg.orden))
const closeBlockMessages = computed(() => {
  const messages = []
  if (legsWithoutAmounts.value.length > 0) {
    messages.push(`Completá el flete de facturación y el de liquidación de los tramos ${legsWithoutAmounts.value.join(', ')} antes de cerrar el viaje.`)
  }
  if (legsWithoutEndDate.value.length > 0) {
    messages.push(`Cargá la fecha de fin de todos los tramos antes de cerrar el viaje. Faltan los tramos: ${legsWithoutEndDate.value.join(', ')}.`)
  }
  return messages
})
const closeBlocked = computed(() => closeBlockMessages.value.length > 0)
const closeBlockMessage = computed(() => closeBlockMessages.value.join(' '))
const entryDialog = ref(null)
const activeEntryModal = ref('')
const editingEntry = ref(null)
const expenseConceptId = ref('')
const expenseCategoryId = ref('')
const earningConceptId = ref('')
const expenseForm = ref(null)
const earningForm = ref(null)
const fuelForm = ref(null)
const fuelDateInput = ref(null)
const cashForm = ref(null)
const otherEarningForm = ref(null)
const entryMoney = reactive({ currency: 'ARS', rate: '1', amount: '' })
// Borrador del modal de movimientos: cada campo guarda lo que el operador
// escribe. Si un input queda atado a un valor constante, Vue repinta su
// `value` en cada render y lo recién tipeado se borra (el importe borraba
// los litros y al revés). Con estado propio + v-model el valor del DOM
// siempre coincide con el estado y no se pisa nada.
const entryDraft = reactive({
  fechaHora: '',
  fechaDia: '',
  litros: '',
  destino: 'TRACTOR',
  kilometraje: '',
  estacion: '',
  tramoId: '',
  comprobante: '',
  observaciones: '',
  cantidad: 1,
  medioPagoId: '',
  pagadoPor: 'CAJA',
  empleadoId: '',
  concepto: '',
  tipo: 'ANTICIPO',
  importeReadOnly: false,
})
/** Normaliza a número lo que viene del servidor: los campos numéricos
 *  usan v-model y el estado tiene que ser del mismo tipo que el input. */
const numberField = (value) => {
  if (value === null || value === undefined || value === '') return ''
  const parsed = Number(String(value).replace(',', '.'))
  return Number.isFinite(parsed) ? parsed : String(value)
}
const money = (value, currency = 'ARS') => format.formatMoney(value ?? 0, { currency, cents: true })
const parseRate = (value) => {
  const raw = String(value ?? '').trim().replace(',', '.')
  if (raw === '' || !Number.isFinite(Number(raw))) return null
  return Number(raw)
}
const parseAmount = (value) => {
  const raw = String(value ?? '').trim().replace(',', '.')
  if (raw === '' || !Number.isFinite(Number(raw))) return null
  return Number(raw)
}
const currencyRate = (code) => {
  const rate = rateFor(code)
  const parsed = parseRate(rate)
  return parsed !== null && parsed > 0 ? parsed : null
}
const syncEntryMoney = (entry = null) => {
  const currency = String(entry?.moneda ?? 'ARS').toUpperCase()
  const catalogRate = currencyRate(currency)
  entryMoney.currency = currency
  entryMoney.amount = entry?.importe ?? entry?.amount ?? ''
  if (currency === 'ARS') {
    entryMoney.rate = '1'
    return
  }
  const existing = parseRate(entry?.cotizacion)
  entryMoney.rate = existing !== null && existing > 0 ? String(entry.cotizacion) : (catalogRate !== null ? String(catalogRate) : '')
}
const onEntryCurrencyChange = (event) => {
  const currency = String(event?.target?.value ?? 'ARS').toUpperCase()
  entryMoney.currency = currency
  if (currency === 'ARS') {
    entryMoney.rate = '1'
    return
  }
  const catalogRate = currencyRate(currency)
  entryMoney.rate = catalogRate !== null ? String(catalogRate) : ''
}
const onEntryRateInput = (event) => { entryMoney.rate = String(event?.target?.value ?? '') }
const onEntryAmountInput = (event) => { entryMoney.amount = String(event?.target?.value ?? '') }
const entryRateDisabled = computed(() => entryMoney.currency === 'ARS')
const entryEquivalentArs = computed(() => {
  const amount = parseAmount(entryMoney.amount)
  const rate = entryMoney.currency === 'ARS' ? 1 : parseRate(entryMoney.rate)
  if (amount === null || rate === null || rate <= 0) return null
  return amount * rate
})
const needsForeignRateOneConfirmation = (currency, rate) => currency !== 'ARS' && rate !== null && Math.abs(rate - 1) < 0.0000005
const confirmForeignRateOne = async (form) => {
  const currency = String(form?.querySelector('[name="moneda"]')?.value ?? 'ARS').toUpperCase()
  const rate = parseRate(form?.querySelector('[name="cotizacion"]')?.value)
  const confirmInput = form?.querySelector('input[name="confirma_cotizacion_uno"]')
  if (confirmInput) confirmInput.value = '0'
  if (!needsForeignRateOneConfirmation(currency, rate)) return true
  const ok = await alerts.confirm({
    title: 'Confirmar cotización',
    message: `Ingresaste cotización 1 para ${currency}. Si es correcta, se guardará con ese valor. ¿Querés continuar?`,
    confirmLabel: 'Guardar con cotización 1',
    tone: 'warning',
  })
  if (ok && confirmInput) confirmInput.value = '1'
  return ok
}
const monetaryEntryChanged = (form) => {
  if (!editingEntry.value) return false
  const entry = editingEntry.value
  const amount = parseAmount(form?.querySelector('[name="importe"]')?.value)
  const currency = String(form?.querySelector('[name="moneda"]')?.value ?? 'ARS').toUpperCase()
  const rate = currency === 'ARS' ? 1 : parseRate(form?.querySelector('[name="cotizacion"]')?.value)
  const curAmount = parseAmount(entry?.importe)
  const curCurrency = String(entry?.moneda ?? 'ARS').toUpperCase()
  const curRate = parseRate(entry?.cotizacion)
  if (amount !== null && curAmount !== null && Math.abs(amount - curAmount) > 0.00005) return true
  if (currency !== curCurrency) return true
  if (rate !== null && curRate !== null && Math.abs(rate - curRate) > 0.0000005) return true
  if ((rate === null) !== (curRate === null)) return true
  return false
}
const submitEntryForm = async (event) => {
  if (activeEntryModal.value === 'fuel' && !fuelDateInput.value?.validate()) {
    event.preventDefault()
    return
  }
  const form = event.currentTarget
  const reasonInput = form?.querySelector('input[name="motivo_cambio"]')
  if (reasonInput) {
    const required = monetaryEntryChanged(form)
    reasonInput.required = required
    if (!required) reasonInput.value = reasonInput.value.trim()
    if (required && !String(reasonInput.value ?? '').trim()) {
      event.preventDefault()
      reasonInput.reportValidity()
      return
    }
  }
  if (await confirmForeignRateOne(form)) return
  event.preventDefault()
}
/** Carga el borrador del modal con los datos del movimiento (o con los
 *  valores por defecto cuando es un alta). */
const fillEntryDraft = (type, entry = null) => {
  const source = entry ?? {}
  entryDraft.fechaHora = entry ? inputDateTime(source.fecha) : nowLocal()
  entryDraft.fechaDia = entry ? String(source.fecha ?? '').slice(0, 10) : today.value
  entryDraft.litros = numberField(source.litros)
  entryDraft.destino = source.destino ?? 'TRACTOR'
  entryDraft.kilometraje = numberField(source.kilometraje)
  entryDraft.estacion = source.estacion ?? ''
  entryDraft.tramoId = String(source.tramo_id ?? '')
  entryDraft.comprobante = source.comprobante ?? ''
  entryDraft.observaciones = source.observaciones ?? ''
  entryDraft.cantidad = numberField(source.cantidad ?? 1)
  entryDraft.medioPagoId = String(source.medio_pago_id ?? '')
  entryDraft.pagadoPor = source.pagado_por ?? defaultExpensePayer
  entryDraft.empleadoId = String(source.empleado_id ?? driverOptions.value[0]?.value ?? '')
  entryDraft.concepto = source.concepto ?? ''
  entryDraft.tipo = source.tipo ?? 'ANTICIPO'
  entryDraft.importeReadOnly = false
}
const openEntryModal = (type) => {
  editingEntry.value = null
  activeEntryModal.value = type
  expenseConceptId.value = ''
  expenseCategoryId.value = ''
  earningConceptId.value = ''
  fillEntryDraft(type, null)
  syncEntryMoney(null)
  nextTick(() => entryDialog.value?.showModal())
}
const openEditModal = (type, entry) => {
  editingEntry.value = entry
  activeEntryModal.value = type
  expenseConceptId.value = entry?.concepto_id ?? ''
  expenseCategoryId.value = entry?.categoria_id ?? ''
  earningConceptId.value = entry?.concepto_id ?? ''
  fillEntryDraft(type, entry)
  syncEntryMoney(entry)
  nextTick(() => entryDialog.value?.showModal())
}
const movementUrl = (type, id, remove = false) => {
  const segment = { fuel: 'combustible', expense: 'gastos', cash: 'caja', earning: 'haberes', logbook: 'diario-bordo' }[type]
  return `${props.data.links?.detail ?? ''}/${segment}/${id}${remove ? '/eliminar' : ''}`
}
const inputDateTime = (value) => String(value ?? '').replace(' ', 'T').slice(0, 16)
const confirmDelete = (event, label) => {
  if (!window.confirm(`¿Quitar ${label}? Se conservará en el historial de auditoría y dejará de incluirse en los totales.`)) event.preventDefault()
}
const handleEntryDialogClose = () => {
  activeEntryModal.value = ''
  editingEntry.value = null
}
const statusTone = {
  PLANIFICADO: 'bg-info-subtle text-info-strong',
  EN_CURSO: 'bg-success-subtle text-success-strong',
  FINALIZADO: 'bg-surface-muted text-ink-muted',
  CANCELADO: 'bg-danger-subtle text-danger-strong',
}
const cashTypeLabel = { CAJA_INICIAL: 'Caja inicial', ANTICIPO: 'Anticipo', RETIRO: 'Adelanto de sueldo', DEVOLUCION: 'Devolución' }

const conceptOptionLabel = (concept) => `${concept.label} · ${money(concept.amount, concept.currency)}${concept.unit === 'DIA' ? ' / día' : ''}`
const quantityLabel = (value) => Number(value ?? 0).toLocaleString('es-AR', { maximumFractionDigits: 2 })
const earningConceptLabel = (earning) => earning.concepto_catalogo || earning.concepto || 'Sin concepto'
const expenseConceptOptions = computed(() => expenseConcepts.value.map((concept) => ({ value: concept.id, label: conceptOptionLabel(concept) })))
const expenseCategoryOptions = computed(() => [
  ...(options.value.expenseCategories ?? []),
  ...createdExpenseCategories.value,
].map((category) => ({ value: category.id, label: category.label })))
const earningConceptOptions = computed(() => earningConcepts.value.map((concept) => ({ value: concept.id, label: conceptOptionLabel(concept) })))
const logbookConceptOptions = computed(() => logbookDayOptions.value.map((concept) => ({ value: concept.id, label: conceptOptionLabel(concept) })))

// Alta de un concepto sin salir del viaje: el modal se abre sobre el
// diálogo del movimiento y el concepto nuevo queda elegido en el momento.
const conceptModalOpen = ref(false)
const conceptModalName = ref('')
const categoryModalOpen = ref(false)
const categoryModalName = ref('')
const conceptModalKind = ref('expense')
const conceptModalDefaults = computed(() => {
  if (conceptModalKind.value === 'expense') return { category: 'GASTO', unit: 'UNIDAD' }
  if (conceptModalKind.value === 'logbook') return { category: 'HABER', unit: 'DIA' }
  return { category: 'HABER', unit: 'UNIDAD' }
})
const openConceptModal = (name, kind = 'expense') => {
  conceptModalName.value = name
  conceptModalKind.value = kind
  conceptModalOpen.value = true
}
const closeConceptModal = () => { conceptModalOpen.value = false }
const applyCreatedConcept = (concept) => {
  if (!createdConcepts.value.some((item) => String(item.id) === String(concept.id))) {
    createdConcepts.value = [...createdConcepts.value, concept]
  }
  if (conceptModalKind.value === 'expense') {
    expenseConceptId.value = concept.id
    nextTick(() => applyConceptToForm('expense', concept.id))
  } else if (conceptModalKind.value === 'earning') {
    earningConceptId.value = concept.id
    nextTick(() => applyConceptToForm('earning', concept.id))
  } else if (conceptModalKind.value === 'logbook' && logbookDraft.value) {
    logbookDraft.value.conceptoId = concept.id
  }
}

const openCategoryModal = (name) => {
  categoryModalName.value = name
  categoryModalOpen.value = true
}
const closeCategoryModal = () => { categoryModalOpen.value = false }
const applyCreatedCategory = (category) => {
  if (!createdExpenseCategories.value.some((item) => String(item.id) === String(category.id))) {
    createdExpenseCategories.value = [...createdExpenseCategories.value, category]
  }
  expenseCategoryId.value = category.id
  closeCategoryModal()
}

/** Aplica el concepto del catálogo al borrador: calcula el importe por
 *  cantidad y deja el importe bloqueado cuando el concepto no es editable.
 *  Trabaja sobre el estado, no sobre el DOM, para que el valor no se
 *  pierde en el próximo render. */
const applyConceptToForm = (kind, conceptId) => {
  const list = kind === 'expense' ? expenseConcepts.value : earningConcepts.value
  const concept = list.find((item) => String(item.id) === String(conceptId ?? ''))
  if (!concept) {
    entryDraft.importeReadOnly = false
    return
  }
  const quantity = Number(entryDraft.cantidad ?? 1) || 0
  entryMoney.amount = (Math.round(quantity * Number(concept.amount) * 100) / 100).toFixed(2)
  entryDraft.importeReadOnly = !concept.editable
  entryDraft.concepto = ''
  if (concept.currency) onEntryCurrencyChange({ target: { value: concept.currency } })
}

const paidByLabel = { EMPRESA: 'Empresa', CHOFER: 'Chofer', CAJA: 'Caja del chofer' }
const drivers = computed(() => assignments.value.filter((row) => row.rol === 'CHOFER'))
const driverOptions = computed(() => drivers.value
  .filter((driver) => driver.empleado_id)
  .map((driver) => ({ value: driver.empleado_id, label: driver.label })))
const entryDialogTitle = computed(() => {
  if (editingEntry.value) {
    if (activeEntryModal.value === 'fuel') return 'Editar carga de combustible'
    if (activeEntryModal.value === 'expense') return 'Editar gasto'
    if (activeEntryModal.value === 'earning') return 'Editar haber'
    if (activeEntryModal.value === 'logbook') return 'Editar etapa del diario de bordo'
    return 'Editar movimiento de caja'
  }
  if (activeEntryModal.value === 'fuel') return 'Cargar combustible'
  if (activeEntryModal.value === 'expense') return 'Cargar gasto'
  if (activeEntryModal.value === 'earning') return 'Cargar haber o estadía'
  if (activeEntryModal.value === 'logbook') return 'Cargar etapa del diario de bordo'
  return 'Movimiento de caja del chofer'
})
const today = computed(() => {
  const now = new Date()
  const local = new Date(now.getTime() - now.getTimezoneOffset() * 60_000)
  return local.toISOString().slice(0, 10)
})
const logbookDayOptions = computed(() => earningConcepts.value.filter((concept) => concept.unit === 'DIA'))
const parseDay = (value) => {
  const match = String(value ?? '').match(/^(\d{4})-(\d{2})-(\d{2})/)
  if (!match) return null
  const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
  return Number.isNaN(date.getTime()) ? null : date
}
const emptyLogbookDraft = () => ({
  tipo: 'CARGA',
  ubicacion: '',
  llegada: today.value,
  salida: today.value,
  horasLibres: 48,
  conceptoId: '',
  diasAjustados: '',
  motivoAjuste: '',
  observaciones: '',
  empleadoId: driverOptions.value[0]?.value ?? '',
})
const logbookDraft = ref(emptyLogbookDraft())
const openLogbookModal = (entry = null) => {
  editingEntry.value = entry
  activeEntryModal.value = 'logbook'
  logbookDraft.value = entry ? {
    tipo: entry.tipo,
    ubicacion: entry.ubicacion,
    llegada: String(entry.llegada ?? '').slice(0, 10),
    salida: entry.salida ? String(entry.salida).slice(0, 10) : '',
    horasLibres: entry.horas_libres ?? 48,
    conceptoId: entry.concepto_id ?? '',
    diasAjustados: entry.dias_ajustados ?? '',
    motivoAjuste: entry.motivo_ajuste ?? '',
    observaciones: entry.observaciones ?? '',
    empleadoId: entry.empleado_id ?? '',
  } : emptyLogbookDraft()
  nextTick(() => entryDialog.value?.showModal())
}
const logbookPresenceDays = computed(() => {
  const arrival = parseDay(logbookDraft.value.llegada)
  const departure = parseDay(logbookDraft.value.salida)
  if (!arrival || !departure || departure < arrival) return null
  return Math.round((departure - arrival) / 86_400_000)
})
const logbookCalculatedDays = computed(() => {
  const presence = logbookPresenceDays.value
  if (presence === null) return null
  const freeDays = Number(logbookDraft.value.horasLibres ?? 0) / 24
  return Math.round(Math.max(0, presence - freeDays) * 100) / 100
})
const logbookAdjustedDays = computed(() => {
  const raw = logbookDraft.value.diasAjustados
  if (raw === '' || raw === null || raw === undefined) return null
  const value = Number(String(raw).replace(',', '.'))
  return Number.isFinite(value) && value >= 0 ? value : null
})
const logbookLiquidatedDays = computed(() => logbookAdjustedDays.value ?? logbookCalculatedDays.value)
const logbookSelectedConcept = computed(() => logbookDayOptions.value.find((concept) => String(concept.id) === String(logbookDraft.value.conceptoId)) ?? null)
const logbookAmount = computed(() => {
  const concept = logbookSelectedConcept.value
  const days = logbookLiquidatedDays.value
  if (!concept || days === null) return null
  return Math.round(days * Number(concept.amount) * 100) / 100
})
const logbookNeedsReason = computed(() => {
  const adjusted = logbookAdjustedDays.value
  const calculated = logbookCalculatedDays.value
  if (adjusted === null) return false
  if (calculated === null) return true
  return Math.abs(adjusted - calculated) > 0.0001
})
const settlementNote = computed(() => {
  if (settlement.value) return null
  if (totals.value.multiple_drivers) return 'Hay más de un chofer. La liquidación se calcula cuando hay un chofer responsable.'
  if (totals.value.driver_percentage === null || totals.value.driver_percentage === undefined) return 'El chofer no tiene un porcentaje de liquidación definido.'
  const missing = legs.value.filter((leg) => leg.flete_liquidacion_ars === null || leg.flete_liquidacion_ars === undefined).map((leg) => leg.orden)
  if (missing.length) return `Faltan las bases de liquidación de los tramos ${missing.join(', ')}.`

  return 'Cargá al menos un tramo para calcular la liquidación.'
})
const fmtDateTime = (value) => format.formatDateTime(value)
const fmtDate = (value) => format.formatDate(value)
const legDates = (leg) => {
  const start = leg?.fecha_inicio ? fmtDate(leg.fecha_inicio) : ''
  const end = leg?.fecha_fin ? fmtDate(leg.fecha_fin) : ''
  if (start && end) return `${start} → ${end}`
  if (start) return `Desde ${start}`
  if (end) return `Hasta ${end}`

  return '—'
}
const number = (value) => value === null || value === undefined || value === '' ? '—' : Number(value).toLocaleString('es-AR')
const moneyOrNoData = (value) => format.formatMoney(value, { cents: true })
// El origen del porcentaje importa: si vino del valor por defecto de la
// empresa, el chofer todavia no tiene un acuerdo propio cargado.
const driverPercentageLabel = computed(() => {
  if (totals.value.driver_percentage === null || totals.value.driver_percentage === undefined) return 'Sin %'
  const source = {
    VIAJE: 'del viaje',
    MAESTRO: 'del maestro de porcentajes',
    EMPRESA: 'del porcentaje por defecto de la empresa',
  }[totals.value.driver_percentage_source]
  return source ? `${totals.value.driver_percentage}% · ${source}` : `${totals.value.driver_percentage}%`
})
const legLabel = (legId) => {
  const leg = legs.value.find((row) => String(row.id) === String(legId))
  return leg ? `Tramo ${leg.orden}: ${leg.origen} → ${leg.destino}` : 'Todo el viaje'
}
const financialNote = computed(() => {
  if (!totals.value.has_legs) return 'Cargá al menos un tramo para calcular la comisión del chofer.'
  if (legsWithoutAmounts.value.length > 0) {
    return `Completá los fletes de facturación y liquidación de los tramos ${legsWithoutAmounts.value.join(', ')} para calcular la comisión del chofer.`
  }
  if (totals.value.driver_percentage_source === 'EMPRESA') {
    return 'El chofer no tiene un porcentaje propio en el maestro: se está usando el porcentaje por defecto de la empresa.'
  }
  if (totals.value.multiple_drivers) return 'Hay más de un chofer. Definí un chofer responsable para calcular la comisión.'
  if (totals.value.driver_percentage === null || totals.value.driver_percentage === undefined) {
    return 'El chofer no tiene un porcentaje de liquidación definido.'
  }
  return null
})
const liters = (value) => `${Number(value ?? 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} L`
const fuelDestinationLabel = (value) => ({ TRACTOR: 'Camión', CAMARA_FRIA: 'Cámara fría', UREA: 'Urea' }[value] ?? 'Camión')
// Lo que ya está cargado en el viaje, en una sola lista y en un solo lugar:
// el operador lo necesita ver mientras carga, sin recorrer la pantalla.
const chargeKinds = {
  fuel: { label: 'Combustible', tone: 'bg-primary-subtle text-primary' },
  expense: { label: 'Gasto', tone: 'bg-warning-subtle text-warning-strong' },
  earning: { label: 'Haber', tone: 'bg-success-subtle text-success-strong' },
  cash: { label: 'Caja', tone: 'bg-surface-muted text-ink-muted' },
}
const chargeNames = {
  fuel: { one: 'carga de combustible', many: 'cargas de combustible' },
  expense: { one: 'gasto', many: 'gastos' },
  earning: { one: 'haber', many: 'haberes' },
  cash: { one: 'movimiento de caja', many: 'movimientos de caja' },
}
const loadedCharges = computed(() => {
  const rows = []
  for (const load of fuel.value) {
    rows.push({
      key: `fuel-${load.id}`,
      kind: 'fuel',
      fecha: load.fecha,
      detalle: `${number(load.litros)} L${load.estacion ? ` · ${load.estacion}` : ''}`,
      tramo: legLabel(load.tramo_id),
      importe: load.importe_ars ?? null,
      sinPrecio: load.importe === null || load.importe === undefined,
    })
  }
  for (const expense of expenses.value) {
    rows.push({
      key: `expense-${expense.id}`,
      kind: 'expense',
      fecha: expense.fecha,
      detalle: [expense.concepto_catalogo, expense.categoria ? uiLabels.humanizeCode(expense.categoria) : ''].filter(Boolean).join(' · ') || 'Gasto del viaje',
      tramo: legLabel(expense.tramo_id),
      importe: expense.importe_ars ?? null,
      sinPrecio: false,
    })
  }
  for (const earning of otherEarnings.value) {
    rows.push({
      key: `earning-${earning.id}`,
      kind: 'earning',
      fecha: earning.fecha,
      detalle: earningConceptLabel(earning),
      tramo: earning.empleado || 'Chofer del viaje',
      importe: earning.importe_ars ?? null,
      sinPrecio: false,
    })
  }
  for (const movement of cashMovements.value) {
    rows.push({
      key: `cash-${movement.id}`,
      kind: 'cash',
      fecha: movement.fecha,
      detalle: cashTypeLabel[movement.tipo] ?? movement.tipo,
      tramo: 'Caja del chofer',
      importe: movement.importe_ars ?? null,
      sinPrecio: false,
    })
  }
  // De lo más reciente a lo más viejo: es el orden en que el operador carga.
  return rows.sort((a, b) => String(b.fecha ?? '').localeCompare(String(a.fecha ?? '')))
})
const chargeSummary = computed(() => {
  const summary = {}
  for (const kind of Object.keys(chargeKinds)) {
    const rows = loadedCharges.value.filter((row) => row.kind === kind)
    summary[kind] = {
      count: rows.length,
      amount: rows.reduce((total, row) => total + Number(row.importe ?? 0), 0),
      liters: kind === 'fuel' ? fuel.value.reduce((total, load) => total + Number(load.litros ?? 0), 0) : 0,
      pending: rows.filter((row) => row.sinPrecio).length,
    }
  }
  return summary
})
const recentCharges = computed(() => loadedCharges.value.slice(0, 6))
// En el modal de carga, el operador ve lo que ya cargó de ese tipo antes de
// cargar otra cosa: es lo que necesita para hablar con el chofer.
const loadedSummaryText = (kind) => {
  const summary = chargeSummary.value[kind]
  const names = chargeNames[kind]
  if (!summary || summary.count === 0) return `Todavía no cargaste ${names.many} en este viaje.`
  const count = `${summary.count} ${summary.count === 1 ? names.one : names.many}`
  const amount = money(summary.amount)
  if (kind === 'fuel') return `Ya cargaste ${count} por ${amount} (${liters(summary.liters)}).`
  return `Ya cargaste ${count} por ${amount}.`
}
// Mapa de la pantalla: con la página larga, el operador llega a la parte que
// necesita sin recorrer todo el recorrido.
const sectionNav = [
  { id: 'viaje-cargas', label: 'Cargas' },
  { id: 'viaje-tramos', label: 'Tramos' },
  { id: 'viaje-liquidacion', label: 'Liquidación' },
  { id: 'viaje-cierre', label: 'Cierre' },
]
const jumpTo = (id) => {
  document.getElementById(id)?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
}
// La barra del mapa se pega debajo del encabezado de la aplicación: su alto
// cambia con el ancho de la pantalla, así que se mide en vez de estimarlo.
const headerOffset = ref('4.5rem')
// Al saltar a un bloque hay que dejar libre el encabezado y la barra del mapa:
// si no, el título del bloque queda tapado.
const scrollOffset = ref('7.5rem')
const sectionNavEl = ref(null)
let headerResizeObserver = null
const measureHeader = () => {
  const header = document.querySelector('.ui-vt-header')
  if (header) {
    const height = header.getBoundingClientRect().height
    if (height > 0) headerOffset.value = `${Math.round(height)}px`
  }
  const nav = sectionNavEl.value
  if (nav) {
    const navHeight = nav.getBoundingClientRect().height
    const headerHeight = header?.getBoundingClientRect().height ?? 0
    if (navHeight > 0) scrollOffset.value = `${Math.round(headerHeight + navHeight + 12)}px`
  }
}
onMounted(() => {
  measureHeader()
  // El cierre del viaje puede enlazar a una sección puntual
  // (`#viaje-tramos`, `#viaje-liquidacion`): la pantalla se monta con Vue y el
  // navegador no alcanza a saltar al ancla por sí solo.
  const hashTarget = window.location.hash.replace('#', '')
  if (hashTarget) nextTick(() => jumpTo(hashTarget))
  // El listado puede pedir el pago directo (`pagar-liquidacion=1`): se abre
  // el mismo modal solo si este usuario puede marcar el pago. El parámetro
  // se limpia siempre al leerlo, así un refresh no lo vuelve a abrir y el
  // regreso (`volver`) queda intacto.
  const params = new URLSearchParams(window.location.search)
  if (params.has('pagar-liquidacion')) {
    const shouldOpenSettlementPayment = params.get('pagar-liquidacion') === '1' && canMarkSettlementPaid.value
    params.delete('pagar-liquidacion')
    const cleanedSearch = params.toString()
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${cleanedSearch ? `?${cleanedSearch}` : ''}${window.location.hash}`)
    if (shouldOpenSettlementPayment) settlementDialog.value = 'pay'
  }
  window.addEventListener('resize', measureHeader)
  if (typeof ResizeObserver !== 'undefined') {
    headerResizeObserver = new ResizeObserver(measureHeader)
    const header = document.querySelector('.ui-vt-header')
    if (header) headerResizeObserver.observe(header)
    if (sectionNavEl.value) headerResizeObserver.observe(sectionNavEl.value)
  }
})
onBeforeUnmount(() => {
  window.removeEventListener('resize', measureHeader)
  headerResizeObserver?.disconnect()
  headerResizeObserver = null
})
const consumptionValue = computed(() => {
  if (consumption.value.liters_per_100 === null || consumption.value.liters_per_100 === undefined) return 'Sin datos suficientes'
  return `${Number(consumption.value.liters_per_100).toLocaleString('es-AR', { maximumFractionDigits: 1 })} L/100 km`
})
const consumptionSource = computed(() => consumption.value.source === 'ODOMETRO_VIAJE'
  ? 'sobre odómetro de salida y regreso'
  : (consumption.value.source === 'ODOMETRO_COMBUSTIBLE' ? 'estimado con odómetro de cargas' : 'faltan kilómetros o litros'))
// Cuenta corriente del chofer: lo adelantado menos lo gastado con esa caja y las
// devoluciones. Es el importe que se descuenta de la liquidación, no una caja
// pendiente de rendir: el adelanto se aplica y la caja cierra en cero.
const currentAccountBalance = computed(() => {
  const accountBalance = Number(settlement.value?.account_balance_ars ?? 0)
  const driverExpenses = Number(settlement.value?.driver_expenses_ars ?? 0)
  return accountBalance - driverExpenses
})
const cashAdvanceTotal = computed(() => cashMovements.value.reduce((total, movement) => {
  const amount = Number(movement.importe_ars ?? 0)
  return total + (movement.tipo === 'DEVOLUCION' ? -amount : amount)
}, 0))
const companyPaidExpenses = computed(() => expenses.value.filter((expense) => {
  const payer = String(expense.pagado_por ?? 'EMPRESA').toUpperCase()
  return payer !== 'CAJA' && payer !== 'CHOFER'
}))
const companyPaidExpensesAmount = computed(() => companyPaidExpenses.value
  .reduce((total, expense) => total + Number(expense.importe_ars ?? 0), 0))
const canReattributeCompanyExpenses = computed(() => canRegisterCosts.value
  && cashAdvanceTotal.value > 0
  && companyPaidExpenses.value.length > 0)
// En la operación diaria el gasto del viaje sale de la caja del chofer, así que
// el pagador arranca siempre en «Caja del chofer». Si el viaje no tiene
// adelantos, el importe queda a favor del chofer en la liquidación. «Empresa»
// se elige a mano cuando el gasto lo pagó la empresa.
const defaultExpensePayer = 'CAJA'
const expensePayerHint = computed(() => cashAdvanceTotal.value > 0
  ? `En este viaje hay ${money(cashAdvanceTotal.value)} de adelantos. «Caja del chofer» descuenta este gasto del saldo del adelanto; «Empresa» no afecta la liquidación del chofer.`
  : '«Caja del chofer» deja este gasto a favor del chofer en la liquidación. «Empresa» no afecta la liquidación del chofer.')
const confirmReattributeCompanyExpenses = (event) => {
  const label = companyPaidExpenses.value.length === 1
    ? 'el gasto'
    : `los ${companyPaidExpenses.value.length} gastos`
  const message = `Se va a marcar ${label} por ${money(companyPaidExpensesAmount.value)} como «Caja del chofer». Eso descuenta el saldo del adelanto. ¿Continuar?`
  if (!window.confirm(message)) event.preventDefault()
}
const facts = computed(() => {
  const started = ['EN_CURSO', 'FINALIZADO'].includes(trip.value.estado)
  const finished = trip.value.estado === 'FINALIZADO'
  // Con el viaje abierto, el regreso estimado es el del ultimo tramo cerrado:
  // es el dato que el operador tiene, no una fecha cargada a mano.
  const returnValue = trip.value.fecha_regreso_real
    ?? (started && fechaCierreSugerida.value ? fechaCierreSugerida.value : trip.value.fecha_regreso_planificada)
  const returnLabel = finished
    ? 'Regreso real'
    : (started && fechaCierreSugerida.value ? 'Regreso estimado (último tramo)' : (started ? 'Regreso estimado' : 'Regreso'))

  return [
  ['Viaje', `#${trip.value.numero}`],
  ['Estado', trip.value.estado_label],
  ['Sucursal de origen', trip.value.sucursal],
  [started ? 'Salida real' : 'Salida', fmtDate(trip.value.fecha_salida_real ?? trip.value.fecha_salida_planificada)],
  [returnLabel, returnValue ? fmtDate(returnValue) : 'Sin estimar'],
  ['Odómetro de salida', trip.value.km_salida === null ? null : `${number(trip.value.km_salida)} km`],
  ['Odómetro de regreso', trip.value.km_regreso === null ? null : `${number(trip.value.km_regreso)} km`],
  ['Observaciones', trip.value.observaciones],
  ['Motivo de cancelación', trip.value.motivo_cancelacion],
  ]
})
</script>

<template>
  <div :style="{ '--trip-scroll-offset': scrollOffset }">
    <PageHeading eyebrow="Viajes · Operativo" :title="`Viaje #${trip.numero}`" description="Seguimiento del recorrido, equipo, choferes, combustible, gastos y caja. Los movimientos de caja del chofer no son costo del viaje." :back="{ href: backHref, label: 'Volver a viajes operativos' }">
      <template #actions>
        <div class="flex flex-wrap items-center gap-2 sm:justify-end" data-testid="trip-header-actions">
          <a v-if="data.canViewCompanyResult && data.links?.companyResult" :href="data.links.companyResult" data-testid="company-result-link" :class="headerAction">
            <ChartBarIcon class="size-4 shrink-0 text-ink-muted" aria-hidden="true" />Resultado para la empresa
          </a>
          <a v-if="data.canViewDriverSettlement && data.links?.driverSettlementPdf" :href="data.links.driverSettlementPdf" target="_blank" rel="noopener" data-testid="driver-settlement-pdf-link" :class="headerAction">
            <ArrowDownTrayIcon class="size-4 shrink-0 text-ink-muted" aria-hidden="true" />{{ trip.estado === 'FINALIZADO' ? 'PDF liquidación del chofer' : 'PDF liquidación (borrador)' }}
          </a>
          <button v-if="canEdit" type="button" @click="openTripEdit" :class="headerAction">
            <PencilSquareIcon class="size-4 shrink-0 text-ink-muted" aria-hidden="true" />Editar viaje
          </button>
          <button v-if="canCancelTrip" type="button" aria-haspopup="dialog" @click="openTripCancel" :class="[dangerButton, 'gap-2 whitespace-nowrap']" data-testid="trip-cancel-button">
            <XCircleIcon class="size-4 shrink-0" aria-hidden="true" />Anular viaje
          </button>
          <span class="inline-flex min-h-10 items-center rounded-full px-3 text-sm font-semibold" :class="statusTone[trip.estado] ?? 'bg-surface-muted text-ink-muted'">{{ trip.estado_label }}</span>
        </div>
      </template>
    </PageHeading>

    <section v-if="fuelImport" data-testid="fuel-import-preview" class="mb-5 rounded-card bg-surface-raised p-4 shadow-card sm:p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <h2 class="text-lg font-bold text-ink">Revisar consumos importados</h2>
          <p class="mt-1 text-sm text-ink-muted">
            Reporte del camión <strong class="text-ink">{{ fuelImport.plate }}</strong> para el viaje del
            {{ fuelImport.range?.from_label }} al {{ fuelImport.range?.to_label }}.
            Se importan sólo las cargas de ese camión y esas fechas, con el total YER. El odómetro del reporte no se usa.
          </p>
        </div>
        <span class="rounded-full bg-primary-subtle px-3 py-1 text-xs font-bold text-primary">Vista previa</span>
      </div>

      <p class="mt-3 rounded-lg bg-surface-subtle px-3 py-2 text-sm text-ink-muted" data-testid="fuel-import-summary">
        <strong class="text-ink">{{ fuelImportSummary.importable ?? 0 }}</strong> para importar<template v-if="Number(fuelImportSummary.importable ?? 0) > 0"> ({{ liters(fuelImportSummary.liters) }} · {{ money(fuelImportSummary.amount) }})</template> ·
        {{ fuelImportSummary.duplicate ?? 0 }} ya cargadas ·
        {{ fuelImportSummary.excluded ?? 0 }} fuera del viaje ·
        {{ fuelImportSummary.invalid ?? 0 }} con errores
      </p>

      <div v-if="fuelImportRows.length" class="mt-4 overflow-x-auto">
        <table class="ui-table w-full min-w-[58rem] text-left text-sm">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">Fecha</th>
              <th class="px-3 py-2">Estación</th>
              <th class="px-3 py-2">Producto</th>
              <th class="px-3 py-2">Destino</th>
              <th class="px-3 py-2 text-right">Litros</th>
              <th class="px-3 py-2 text-right">Importe YER</th>
              <th class="px-3 py-2">Comprobante</th>
              <th class="px-3 py-2">Estado</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="row in fuelImportRows" :key="row.linea" :class="row.importable ? '' : 'opacity-70'" :data-testid="`fuel-import-row-${row.linea}`">
              <td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ row.fecha || '—' }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ row.estacion || '—' }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ row.producto || '—' }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ row.destino_label || '—' }}</td>
              <td class="px-3 py-2 text-right text-ink">{{ number(row.litros) }}</td>
              <td class="px-3 py-2 text-right font-semibold text-ink">{{ money(row.importe, row.moneda) }}</td>
              <td class="px-3 py-2 text-ink-muted">{{ row.comprobante || '—' }}</td>
              <td class="px-3 py-2">
                <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="fuelImportStatusTone[row.estado] ?? 'bg-surface-muted text-ink-muted'">{{ fuelImportStatusLabel[row.estado] ?? row.estado_label }}</span>
                <p v-if="!row.importable && row.motivo" class="mt-1 max-w-[18rem] text-xs text-ink-muted">{{ row.motivo }}</p>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="mt-4 flex flex-col-reverse gap-2 border-t border-border-subtle pt-4 sm:flex-row sm:justify-end">
        <form method="post" :action="data.links?.fuelImportDiscard">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <input type="hidden" name="token" :value="fuelImport.token" />
          <button type="submit" :class="secondaryButton">Cancelar importación</button>
        </form>
        <form method="post" :action="data.links?.fuelImportConfirm">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <input type="hidden" name="token" :value="fuelImport.token" />
          <button type="submit" :class="[primaryButton, Number(fuelImportSummary.importable ?? 0) === 0 ? 'cursor-not-allowed opacity-50' : '']" :disabled="Number(fuelImportSummary.importable ?? 0) === 0" data-testid="fuel-import-confirm">
            Importar {{ fuelImportSummary.importable ?? 0 }} {{ Number(fuelImportSummary.importable ?? 0) === 1 ? 'carga' : 'cargas' }}
          </button>
        </form>
      </div>
    </section>

    <section v-if="canRegisterCosts" aria-label="Cargar movimientos del viaje" class="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
      <button type="button" aria-haspopup="dialog" @click="openEntryModal('fuel')" class="group flex min-h-16 items-center gap-3 rounded-card bg-surface-raised px-4 py-3 text-left shadow-card transition hover:border-primary hover:bg-primary-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary-subtle text-primary"><BeakerIcon class="size-5" aria-hidden="true" /></span>
        <span><span class="block text-sm font-bold text-ink">Cargar combustible</span><span class="mt-0.5 block text-xs text-ink-muted">Registrar una carga</span></span>
      </button>
      <button v-if="data.canImportFuel && data.links?.fuelImport" type="button" aria-haspopup="dialog" data-testid="fuel-import-button" class="group flex min-h-16 items-center gap-3 rounded-card bg-surface-raised px-4 py-3 text-left shadow-card transition hover:border-primary hover:bg-primary-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" @click="openFuelImport">
        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary-subtle text-primary"><ArrowUpTrayIcon class="size-5" aria-hidden="true" /></span>
        <span><span class="block text-sm font-bold text-ink">Importar consumos</span><span class="mt-0.5 block text-xs text-ink-muted">Reporte de la tarjeta</span></span>
      </button>
      <button type="button" aria-haspopup="dialog" @click="openEntryModal('expense')" class="group flex min-h-16 items-center gap-3 rounded-card bg-surface-raised px-4 py-3 text-left shadow-card transition hover:border-primary hover:bg-primary-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary-subtle text-primary"><ReceiptPercentIcon class="size-5" aria-hidden="true" /></span>
        <span><span class="block text-sm font-bold text-ink">Cargar gasto</span><span class="mt-0.5 block text-xs text-ink-muted">Peajes, viáticos y otros</span></span>
      </button>
      <button v-if="driverOptions.length > 0" type="button" aria-haspopup="dialog" @click="openEntryModal('earning')" class="group flex min-h-16 items-center gap-3 rounded-card bg-surface-raised px-4 py-3 text-left shadow-card transition hover:border-primary hover:bg-primary-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary-subtle text-primary"><CurrencyDollarIcon class="size-5" aria-hidden="true" /></span>
        <span><span class="block text-sm font-bold text-ink">Cargar haber</span><span class="mt-0.5 block text-xs text-ink-muted">Estadías y adicionales</span></span>
      </button>
      <button v-if="driverOptions.length > 0" type="button" aria-haspopup="dialog" @click="openLogbookModal()" class="group flex min-h-16 items-center gap-3 rounded-card bg-surface-raised px-4 py-3 text-left shadow-card transition hover:border-primary hover:bg-primary-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary-subtle text-primary"><BookOpenIcon class="size-5" aria-hidden="true" /></span>
        <span><span class="block text-sm font-bold text-ink">Diario de bordo</span><span class="mt-0.5 block text-xs text-ink-muted">Estadías por etapa</span></span>
      </button>
      <button type="button" aria-haspopup="dialog" @click="openEntryModal('cash')" class="group flex min-h-16 items-center gap-3 rounded-card bg-surface-raised px-4 py-3 text-left shadow-card transition hover:border-primary hover:bg-primary-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary-subtle text-primary"><BanknotesIcon class="size-5" aria-hidden="true" /></span>
        <span><span class="block text-sm font-bold text-ink">Caja del chofer</span><span class="mt-0.5 block text-xs text-ink-muted">Anticipo, adelanto de sueldo o devolución</span></span>
      </button>
    </section>

    <!-- Mapa de la pantalla: el viaje es largo y el operador tiene que llegar
         a la parte que necesita (tramos, liquidación, cierre) sin recorrer todo. -->
    <nav ref="sectionNavEl" aria-label="Secciones del viaje" class="sticky z-10 mb-5 bg-surface-subtle py-2" :style="{ top: headerOffset }" data-testid="trip-section-nav">
      <div class="flex gap-2 overflow-x-auto">
        <button v-for="section in sectionNav" :key="section.id" type="button" class="ui-interactive shrink-0 rounded-pill bg-surface-raised px-3.5 py-2 text-sm font-semibold text-ink-muted shadow-card hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus" :data-testid="`trip-nav-${section.id}`" @click="jumpTo(section.id)">{{ section.label }}</button>
      </div>
    </nav>

    <PanelCard id="viaje-cargas" title="Cargas del viaje" class="mb-5 scroll-mt-[calc(var(--trip-scroll-offset))]">
      <template #header-actions>
        <span class="text-xs font-semibold text-ink-muted">Lo que ya cargaste</span>
      </template>
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="charge-tiles">
        <article v-for="kind in Object.keys(chargeKinds)" :key="kind" class="rounded-2xl bg-surface-subtle p-3" :data-testid="`charge-tile-${kind}`">
          <p class="text-xs font-semibold text-ink-muted">{{ chargeKinds[kind].label }}</p>
          <p class="mt-1 text-lg font-bold text-ink">{{ money(chargeSummary[kind].amount) }}</p>
          <p class="mt-0.5 text-xs text-ink-muted">
            <template v-if="chargeSummary[kind].count === 0">Nada cargado</template>
            <template v-else>{{ chargeSummary[kind].count }} {{ chargeSummary[kind].count === 1 ? chargeNames[kind].one : chargeNames[kind].many }}<span v-if="kind === 'fuel'"> · {{ liters(chargeSummary[kind].liters) }}</span></template>
          </p>
        </article>
      </div>
      <p v-if="loadedCharges.length === 0" class="mt-4 text-sm text-ink-muted">Todavía no cargaste nada en este viaje.</p>
      <ul v-else class="mt-4 divide-y divide-border-subtle" data-testid="recent-charges">
        <li v-for="charge in recentCharges" :key="charge.key" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2">
          <div class="min-w-0">
            <p class="text-sm text-ink">
              <span class="mr-2 rounded-pill px-2 py-0.5 text-xs font-bold" :class="chargeKinds[charge.kind].tone">{{ chargeKinds[charge.kind].label }}</span>
              <span class="font-semibold">{{ charge.detalle }}</span>
            </p>
            <p class="mt-0.5 text-xs text-ink-muted">{{ fmtDateTime(charge.fecha) }} · {{ charge.tramo }}</p>
          </div>
          <p class="text-sm font-semibold text-ink">
            <span v-if="charge.sinPrecio" class="rounded-full bg-warning-subtle px-2 py-0.5 text-xs font-semibold text-warning-strong">Sin precio</span>
            <span v-else>{{ money(charge.importe) }}</span>
          </p>
        </li>
      </ul>
      <p v-if="loadedCharges.length > recentCharges.length" class="mt-3 text-xs text-ink-muted">
        Se muestran las {{ recentCharges.length }} cargas más recientes.
        <button type="button" class="font-semibold text-primary hover:underline" @click="jumpTo('viaje-cargas-detalle')">Ver el detalle de todas</button>
      </p>
    </PanelCard>

    <PanelCard title="Datos generales" class="mb-5">
      <dl class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <div v-for="([label, value]) in facts" :key="label" class="min-w-0 rounded-2xl bg-surface-subtle p-3">
          <dt class="text-xs font-semibold text-ink-muted">{{ label }}</dt>
          <dd class="mt-1 break-words text-sm font-semibold text-ink">{{ value === null || value === undefined || value === '' ? '—' : value }}</dd>
        </div>
      </dl>
    </PanelCard>

    <section aria-label="Resumen del viaje" class="mb-5">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <article class="rounded-card bg-surface-raised p-4 shadow-card">
          <p class="text-xs font-semibold text-ink-muted">Comisión chofer</p>
          <p class="mt-2 text-xl font-bold text-ink">{{ moneyOrNoData(totals.commission_ars) }}</p>
          <p class="mt-1 text-xs text-ink-muted">{{ driverPercentageLabel }}</p>
        </article>
        <article class="rounded-card bg-surface-raised p-4 shadow-card">
          <p class="text-xs font-semibold text-ink-muted">Combustible</p>
          <p class="mt-2 text-xl font-bold text-ink">{{ money(totals.fuel_amount_ars) }}</p>
          <p class="mt-1 text-xs text-ink-muted">{{ liters(totals.fuel_liters) }}<span v-if="Number(totals.fuel_liters_camara_fria ?? 0) > 0"> · + {{ liters(totals.fuel_liters_camara_fria) }} cámara fría</span><span v-if="Number(totals.fuel_liters_urea ?? 0) > 0"> · + {{ liters(totals.fuel_liters_urea) }} urea</span></p>
        </article>
        <article class="rounded-card bg-surface-raised p-4 shadow-card" data-testid="summary-consumption">
          <p class="text-xs font-semibold text-ink-muted">Consumo</p>
          <p class="mt-2 text-xl font-bold text-ink">{{ consumptionValue }}</p>
          <p class="mt-1 text-xs text-ink-muted">{{ consumptionSource }}</p>
        </article>
        <article class="rounded-card bg-surface-raised p-4 shadow-card">
          <p class="text-xs font-semibold text-ink-muted">Gastos</p>
          <p class="mt-2 text-xl font-bold text-ink">{{ money(totals.expense_amount_ars) }}</p>
          <p class="mt-1 text-xs text-ink-muted">del viaje</p>
        </article>
      </div>
      <p v-if="financialNote" class="mt-3 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong">{{ financialNote }}</p>
    </section>

    <PanelCard id="viaje-tramos" title="Tramos" :count="legs.length" class="mb-5 scroll-mt-[calc(var(--trip-scroll-offset))]" allow-overflow>
      <template #header-actions>
        <div class="flex flex-wrap items-center justify-end gap-2">
          <span v-if="facturacion" class="rounded-pill px-2.5 py-1 text-xs font-bold" :class="billingStateTone(facturacion.estado)" data-testid="viaje-facturacion-estado">{{ facturacion.estado_label || billingStateLabel(facturacion.estado) }}</span>
          <a v-else class="rounded-pill bg-surface-muted px-2.5 py-1 text-xs font-bold text-ink-muted">Recorrido</a>
          <a
            v-if="canInvoice && tramosSeleccionados.length"
            :href="facturarSeleccionadosUrl"
            :class="primaryButton"
            data-testid="facturar-seleccionados"
          >
            Facturar seleccionados ({{ tramosSeleccionados.length }})
          </a>
        </div>
      </template>
      <p v-if="canInvoice" class="mb-4 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-xs text-info-strong">
        Elegí tramos cerrados del mismo cliente para emitir una factura con un renglón por tramo. Un tramo ya facturado no se vuelve a facturar.
      </p>
      <p v-else-if="facturacion && !facturacion.puede_emitir" class="mb-4 rounded-lg border border-border bg-surface-muted px-3 py-2 text-xs text-ink-muted">
        Podés ver la facturación del viaje, pero no tenés permiso para emitir comprobantes de venta.
      </p>
      <p v-if="legs.length === 0" class="mb-4 text-sm text-ink-muted">Cargá el primer tramo con origen, destino, el flete de facturación y el acuerdo con el chofer.</p>
      <div v-else class="mb-4 overflow-x-auto">
        <table class="ui-table w-full min-w-[62rem] text-left text-sm" data-testid="trip-legs-table">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">#</th>
              <th v-if="canInvoice" class="px-3 py-2 text-center">Facturar</th>
              <th class="px-3 py-2">Recorrido</th>
              <th class="px-3 py-2">Fechas</th>
              <th class="px-3 py-2 text-right">Toneladas</th>
              <th class="px-3 py-2 text-right">Km</th>
              <th class="px-3 py-2 text-right">Flete facturación</th>
              <th class="px-3 py-2 text-right">Flete liquidación</th>
              <th class="px-3 py-2 text-right">Comisión</th>
              <th class="px-3 py-2">Facturación</th>
              <th v-if="canEdit || canCorrectLegs" class="px-3 py-2">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="leg in legs" :key="leg.id">
              <td class="px-3 py-2 text-ink-muted">{{ leg.orden }}</td>
              <td v-if="canInvoice" class="px-3 py-2 text-center">
                <input
                  v-if="puedeSeleccionarTramo(leg)"
                  v-model="seleccion[leg.id]"
                  type="checkbox"
                  class="size-4 rounded border-border text-primary"
                  :disabled="!puedeSeleccionarLeg(leg)"
                  :aria-label="`Facturar tramo ${leg.orden}`"
                  :data-testid="`facturar-tramo-${leg.id}`"
                />
                <span v-else class="text-xs text-ink-muted">—</span>
              </td>
              <td class="px-3 py-2">
                <p class="font-semibold text-ink">{{ leg.origen }} → {{ leg.destino }}</p>
                <p v-if="leg.cliente" class="mt-0.5 text-xs text-ink-muted"><span v-if="leg.cliente_codigo">{{ leg.cliente_codigo }} · </span>{{ leg.cliente }}</p>
              </td>
              <td class="px-3 py-2 text-ink-muted" :title="leg.fecha_inicio || leg.fecha_fin ? `Inicio: ${leg.fecha_inicio ?? 'sin fecha'} · Fin: ${leg.fecha_fin ?? 'sin fecha'}` : 'Sin fechas cargadas'">{{ legDates(leg) }}</td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ leg.toneladas === null ? '—' : number(leg.toneladas) }}</td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ leg.km === null ? '—' : number(leg.km) }}</td>
              <td class="px-3 py-2 text-right text-ink" :title="legAmountTitle(leg, 'invoice')" data-testid="leg-invoice-cell">
                <span class="block" data-testid="leg-invoice-primary">{{ legInvoiceDisplay(leg).primary }}</span>
                <span v-if="legInvoiceDisplay(leg).secondary" class="block text-xs font-normal text-ink-muted" data-testid="leg-invoice-ars">{{ legInvoiceDisplay(leg).secondary }}</span>
              </td>
              <td class="px-3 py-2 text-right text-ink" :title="legAmountTitle(leg, 'liquidation')" data-testid="leg-liquidation-cell">
                <span class="block" data-testid="leg-liquidation-primary">{{ legLiquidationDisplay(leg).primary }}</span>
                <span v-if="legLiquidationDisplay(leg).secondary" class="block text-xs font-normal text-ink-muted" data-testid="leg-liquidation-ars">{{ legLiquidationDisplay(leg).secondary }}</span>
                <span class="block text-xs font-normal text-ink-muted" data-testid="leg-basis-mode">{{ leg.modo_liquidacion_label || 'Monto acordado' }}</span>
              </td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ moneyOrNoData(leg.commission_ars) }}</td>
              <td class="px-3 py-2 text-xs">
                <template v-if="leg.facturacion?.comprobante_id">
                  <span class="block font-semibold" :class="leg.facturacion.estado === 'AUTORIZADO' ? 'text-success-strong' : 'text-info-strong'">
                    {{ leg.facturacion.estado === 'AUTORIZADO' ? 'Facturado' : 'En proceso' }}
                  </span>
                  <a :href="facturaLink(leg)" class="font-semibold text-primary hover:text-primary-hover" :data-testid="`leg-factura-${leg.id}`">
                    {{ leg.facturacion.numero_visible ? `Factura ${leg.facturacion.numero_visible}` : 'Emisión pendiente' }}
                  </a>
                  <span v-if="leg.facturacion.cae" class="mt-0.5 block text-ink-muted">CAE {{ leg.facturacion.cae }}</span>
                  <span v-else class="mt-0.5 block text-ink-muted">Pendiente de ARCA</span>
                </template>
                <template v-else-if="leg.puede_facturar">
                  <span class="inline-flex rounded-full bg-success-subtle px-2 py-0.5 font-semibold text-success-strong">Listo para facturar</span>
                  <a v-if="canInvoice" :href="facturarUnoUrl(leg)" class="mt-1 block font-semibold text-primary hover:text-primary-hover" :data-testid="`facturar-solo-${leg.id}`">Facturar</a>
                </template>
                <span v-else class="text-ink-muted">{{ leg.motivo_bloqueo || 'No facturable' }}</span>
              </td>
              <td v-if="canEdit || canCorrectLegs" class="whitespace-nowrap px-3 py-2">
                <div class="flex gap-2">
                  <button v-if="canEdit" type="button" :class="secondaryButton" :data-testid="`leg-edit-${leg.id}`" @click="openLegEdit(leg)">Editar</button>
                  <button v-if="canCorrectLegs" type="button" aria-haspopup="dialog" :class="secondaryButton" :data-testid="`leg-correct-${leg.id}`" @click="openLegCorrection(leg)">Corregir tramo</button>
                  <button v-if="canCancelLegs" type="button" aria-haspopup="dialog" :class="dangerButton" :data-testid="`leg-cancel-${leg.id}`" @click="openLegCancel(leg)">Anular</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="cancelledLegs.length" class="mb-4 rounded-2xl bg-surface-subtle p-4" data-testid="cancelled-legs">
        <h3 class="text-sm font-bold text-ink">Tramos anulados ({{ cancelledLegs.length }})</h3>
        <p class="mt-1 text-xs text-ink-muted">No cuentan en fletes, comisión, liquidación ni cuenta corriente.</p>
        <ul class="mt-3 divide-y divide-border-subtle">
          <li v-for="leg in cancelledLegs" :key="leg.id" class="py-2 text-sm first:pt-0 last:pb-0">
            <p class="text-ink-muted line-through">{{ leg.orden }}. {{ leg.origen }} → {{ leg.destino }}<span v-if="leg.cliente"> · {{ leg.cliente }}</span></p>
            <p class="mt-0.5 text-xs text-ink-muted">Anulado {{ fmtDateTime(leg.anulado_at) }}<span v-if="leg.anulado_por"> por {{ leg.anulado_por }}</span> · Motivo: {{ leg.motivo_anulacion }}</p>
          </li>
        </ul>
      </div>
      <form v-if="canAddLegs" method="post" :action="data.links?.legs" class="rounded-2xl bg-surface-subtle p-4">
        <input type="hidden" :name="csrf.name" :value="csrf.hash" />
        <h3 class="text-sm font-bold text-ink">Agregar tramo</h3>
        <p class="mt-1 text-xs text-ink-muted">El flete de facturación es el ingreso del viaje. El acuerdo con el chofer, por toneladas o con un monto acordado, es la base para su porcentaje. Los importes son opcionales mientras el viaje está abierto.</p>
        <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-4">
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Localidad de origen</span><AutocompleteSelect v-model="newLegOriginId" name="localidad_origen_id" :options="localityOptions" :search-url="data.links?.localities" placeholder="Buscá la localidad" required allow-create @create="openLocalityModal('localidad_origen_id', $event)" /></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Localidad de destino</span><AutocompleteSelect v-model="newLegDestinationId" name="localidad_destino_id" :options="localityOptions" :search-url="data.links?.localities" placeholder="Buscá la localidad" required allow-create @create="openLocalityModal('localidad_destino_id', $event)" /></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cliente</span><AutocompleteSelect v-model="newLegCustomerId" name="cliente_id" :options="customerOptions" placeholder="Elegí el cliente" required /></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Toneladas</span><input type="number" name="toneladas" min="0" step="0.01" :class="fieldClass" /></label>
        </div>
        <div class="mt-3 grid gap-3 md:grid-cols-3">
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Km</span><input type="number" name="km" min="0" step="0.01" :class="fieldClass" /></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda del flete de facturación</span><select v-model="newLegMoney.moneda" name="moneda" :class="fieldClass" required @change="setNewLegCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option></select></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización a ARS (facturación)</span><input v-model="newLegMoney.cotizacion" type="number" name="cotizacion" min="0.000001" step="0.000001" :required="newLegMoney.moneda !== 'ARS'" :disabled="newLegMoney.moneda === 'ARS'" :class="fieldClass" /><span class="mt-1 block text-xs text-ink-muted">{{ newLegMoney.moneda === 'ARS' ? 'Para ARS se usa cotización 1.' : `Ingresá cuántos ARS vale 1 ${newLegMoney.moneda}.` }}</span></label>
        </div>
        <div class="mt-3 grid gap-3 md:grid-cols-2">
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Flete de facturación ({{ newLegMoney.moneda }}, opcional)</span><input type="number" name="flete_facturacion" min="0" step="0.01" :class="fieldClass" /></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda del flete de liquidación</span><div class="flex gap-2"><select v-model="newLegMoney.moneda_liquidacion" name="moneda_liquidacion" :class="fieldClass" required @change="setNewLegLiquidationCurrency"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option></select><button type="button" :class="secondaryButton" @click="newLegLiquidationInPesos">En pesos</button></div><span class="mt-1 block text-xs text-ink-muted">El flete de liquidación se puede cargar en pesos aunque el de facturación esté en otra moneda.</span></label>
        </div>
        <div class="mt-3 grid gap-3 md:grid-cols-2">
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización a ARS (liquidación)</span><input :value="effectiveLiquidationRate(newLegMoney)" type="number" name="cotizacion_liquidacion" min="0.000001" step="0.000001" :required="!liquidationRateDisabled(newLegMoney)" :disabled="liquidationRateDisabled(newLegMoney)" :class="fieldClass" @input="newLegMoney.cotizacion_liquidacion = $event.target.value" /><span class="mt-1 block text-xs text-ink-muted">{{ liquidationRateDisabled(newLegMoney) ? (liquidationCurrency(newLegMoney) === 'ARS' ? 'En pesos se usa cotización 1.' : 'Usa la misma cotización que la de facturación.') : `Ingresá cuántos ARS vale 1 ${liquidationCurrency(newLegMoney)}.` }}</span></label>
        </div>
        <TripLegLiquidationBasisFields v-model="newLegBasis" class="mt-3" id-prefix="new-leg-basis" :currency="liquidationCurrency(newLegMoney)" dense />
        <div class="mt-3 grid gap-3 md:grid-cols-2">
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha de inicio (opcional)</span><input type="date" name="fecha_inicio" :class="fieldClass" /><span class="mt-1 block text-xs text-ink-muted">Cuándo salió el tramo.</span></label>
          <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha de fin (opcional)</span><input type="date" name="fecha_fin" :class="fieldClass" /><span class="mt-1 block text-xs text-ink-muted">Cuándo terminó el tramo.</span></label>
        </div>
        <label class="mt-3 block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span><input type="text" name="observaciones" maxlength="500" :class="fieldClass" /></label>
        <button type="submit" :class="[primaryButton, 'mt-3']">Agregar tramo</button>
      </form>
    </PanelCard>

    <section aria-label="Combustible, gastos y caja" class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Combustible</p>
        <p class="mt-2 text-xl font-bold text-ink">{{ liters(totals.fuel_liters) }}</p>
        <p class="mt-1 text-xs text-ink-muted">{{ money(totals.fuel_amount_ars) }}<span v-if="Number(totals.fuel_liters_camara_fria ?? 0) > 0"> · + {{ liters(totals.fuel_liters_camara_fria) }} cámara fría</span><span v-if="Number(totals.fuel_liters_urea ?? 0) > 0"> · + {{ liters(totals.fuel_liters_urea) }} urea</span></p>
      </article>
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Gastos</p>
        <p class="mt-2 text-xl font-bold text-ink">{{ money(totals.expense_amount_ars) }}</p>
      </article>
      <article class="rounded-card bg-surface-raised p-4 shadow-card">
        <p class="text-xs font-semibold text-ink-muted">Caja entregada</p>
        <p class="mt-2 text-xl font-bold text-ink">{{ money(totals.cash_delivered_ars) }}</p>
        <p class="mt-1 text-xs text-ink-muted">devuelto {{ money(totals.cash_returned_ars) }}</p>
      </article>
    </section>

    <PanelCard id="viaje-liquidacion" title="Liquidación del chofer" class="mb-5 scroll-mt-[calc(var(--trip-scroll-offset))]" allow-overflow>
      <template #header-actions>
        <span class="rounded-pill bg-surface-muted px-2.5 py-1 text-xs font-bold text-ink-muted">Chofer</span>
      </template>
      <div v-if="settlementPayment" class="mb-4 rounded-lg border border-success/40 bg-success-subtle px-3 py-3 text-sm text-success-strong" data-testid="settlement-paid-banner">
        <p class="font-bold">Liquidación pagada</p>
        <p class="mt-1">
          Se pagó {{ money(settlementPayment.total_ars) }} el {{ fmtDate(settlementPayment.fecha_pago) }}<template v-if="settlementPayment.pagado_por_nombre"> por {{ settlementPayment.pagado_por_nombre }}</template>.<template v-if="settlementPayment.medio_pago"> Medio: {{ settlementPayment.medio_pago }}.</template><template v-if="settlementPayment.comprobante"> Comprobante: {{ settlementPayment.comprobante }}.</template>
        </p>
        <p v-if="settlementPayment.observaciones" class="mt-1">{{ settlementPayment.observaciones }}</p>
      </div>
      <div v-if="canReattributeCompanyExpenses" class="mb-4 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-3 text-sm text-warning-strong">
        <p><strong>{{ money(companyPaidExpensesAmount) }}</strong> en {{ companyPaidExpenses.length === 1 ? 'un gasto está marcado' : `${companyPaidExpenses.length} gastos están marcados` }} como «Pagado por: Empresa» y no descuentan el adelanto.</p>
        <p class="mt-1">Si el chofer los pagó con la plata del adelanto, pasalos a «Caja del chofer». El total a liquidar se recalcula al instante.</p>
        <form method="post" :action="data.links?.reattributeExpenses" class="mt-2" @submit="confirmReattributeCompanyExpenses">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <button type="submit" :class="secondaryButton">Reatribuir a la caja del chofer</button>
        </form>
      </div>
      <p v-if="settlementNote" class="rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong">{{ settlementNote }}</p>
      <div class="grid gap-5" :class="settlementNote ? '' : 'xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]'">
        <div v-if="!settlementNote" class="rounded-2xl bg-surface-subtle p-4">
          <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Chofer responsable</p>
          <p class="mt-1 text-lg font-bold text-ink">{{ settlement.driver || 'Sin dato' }}</p>
          <dl class="mt-4 space-y-2 text-sm">
            <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Comisión</dt><dd class="font-semibold text-ink">{{ money(settlement.commission_ars) }}</dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Otros haberes</dt><dd class="font-semibold text-ink">{{ money(settlement.other_earnings_ars) }}</dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Cuenta corriente</dt><dd class="font-semibold" :class="currentAccountBalance < 0 ? 'text-danger-strong' : 'text-success-strong'">{{ money(currentAccountBalance) }}</dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Gastos que pagó el chofer</dt><dd class="font-semibold text-ink">{{ money(settlement.driver_expenses_ars) }}</dd></div>
          </dl>
          <p class="mt-2 text-xs text-ink-muted">Cuenta corriente: {{ money(settlement.advances_ars) }} de anticipos y adelantos de sueldo, menos {{ money(settlement.cash_expenses_ars) }} de gastos pagados con esa caja y {{ money(settlement.returns_ars) }} de devoluciones. Es lo que se descuenta de la liquidación; la caja cierra en cero.</p>
          <div class="mt-4 flex items-center justify-between gap-3 rounded-lg bg-primary/10 px-3 py-3">
            <p class="text-sm font-bold text-ink">Total a liquidar</p>
            <p class="text-xl font-extrabold" :class="settlement.total_ars < 0 ? 'text-danger-strong' : 'text-primary'">{{ money(settlement.total_ars) }}</p>
          </div>
          <div v-if="canMarkSettlementPaid" class="mt-3">
            <button type="button" :class="primaryButton" data-testid="mark-settlement-paid" @click="openSettlementPayment">Marcar liquidación como pagada</button>
          </div>
          <div v-else-if="canVoidSettlementPayment" class="mt-3">
            <button type="button" :class="dangerButton" data-testid="void-settlement-payment" @click="openSettlementVoid">Revertir pago</button>
          </div>
          <div v-if="otherEarnings.length" class="mt-3 rounded-2xl bg-surface-subtle p-3">
            <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Detalle de haberes</p>
            <ul class="mt-2 space-y-1 text-xs">
              <li v-for="earning in otherEarnings" :key="`settlement-${earning.id}`" class="flex items-start justify-between gap-3">
                <span class="text-ink-muted">{{ earningConceptLabel(earning) }}<span v-if="earning.generado_por_diario"> · diario de bordo</span><span v-if="earning.cantidad && earning.cantidad !== 1"> · {{ quantityLabel(earning.cantidad) }} × {{ money(earning.importe_unitario, earning.moneda) }}</span></span>
                <span class="shrink-0 font-semibold text-ink">{{ money(earning.importe_ars) }}</span>
              </li>
            </ul>
          </div>
          <p class="mt-2 text-xs text-ink-muted">Los anticipos no son costo del viaje. El saldo negativo queda a favor de la empresa.</p>
        </div>

        <div>
          <p v-if="otherEarnings.length === 0" class="text-sm text-ink-muted">Todavía no hay otros haberes cargados. Usá “Diario de bordo” para calcular una estadía o “Cargar haber” para un adicional.</p>
          <div v-else class="overflow-x-auto">
            <table class="ui-table w-full min-w-[42rem] text-left text-sm">
              <thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-3 py-2">Fecha</th><th class="px-3 py-2">Concepto</th><th class="px-3 py-2">Chofer</th><th class="px-3 py-2 text-right">ARS</th><th v-if="canRegisterCosts" class="px-3 py-2">Acciones</th></tr></thead>
              <tbody class="divide-y divide-border-subtle">
                <tr v-for="earning in otherEarnings" :key="earning.id"><td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDateTime(earning.fecha) }}</td><td class="px-3 py-2 text-ink">{{ earningConceptLabel(earning) }}<span v-if="earning.generado_por_diario" class="ml-2 rounded bg-info-subtle px-1.5 py-0.5 text-xs font-bold uppercase text-info-strong">Diario</span><span v-if="earning.importe_unitario !== null && earning.importe_unitario !== undefined && earning.cantidad" class="block text-xs text-ink-muted">{{ quantityLabel(earning.cantidad) }} × {{ money(earning.importe_unitario, earning.moneda) }}</span></td><td class="px-3 py-2 text-ink-muted">{{ earning.empleado || '—' }}</td><td class="px-3 py-2 text-right font-semibold text-ink">{{ money(earning.importe_ars) }}</td><td v-if="canRegisterCosts" class="whitespace-nowrap px-3 py-2"><span v-if="earning.generado_por_diario" class="text-xs text-ink-muted">Se corrige en el diario de bordo</span><div v-else class="flex gap-2"><button type="button" :class="secondaryButton" @click="openEditModal('earning', earning)">Editar</button><form method="post" :action="movementUrl('earning', earning.id, true)" @submit="confirmDelete($event, 'este haber')"><input type="hidden" :name="csrf.name" :value="csrf.hash" /><button type="submit" :class="dangerButton">Quitar</button></form></div></td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </PanelCard>

    <PanelCard title="Diario de bordo" :count="logbook.length" class="mb-5" allow-overflow>
      <p class="text-sm text-ink-muted">Cargá llegada y salida de cada etapa. El sistema calcula los días por diferencia de fechas y descuenta la franquicia de esa etapa (48 h por defecto). La estadía se genera automáticamente como haber del chofer.</p>
      <p v-if="logbookDayOptions.length === 0" class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm text-warning-strong">Todavía no hay conceptos de haber liquidados por día, así que todavía no se pueden calcular estadías.<button v-if="canCreateConcepts" type="button" class="ml-1 font-semibold underline" @click="openConceptModal('Estadía', 'logbook')">Crear el concepto acá mismo</button><span v-else> Cargalos en Maestros de viajes para calcular estadías.</span></p>
      <p v-else-if="logbook.length === 0" class="mt-3 text-sm text-ink-muted">Todavía no hay etapas cargadas. Usá “Diario de bordo” para registrar carga, fronteras y descarga.</p>
      <div v-else class="mt-4 overflow-x-auto">
        <table class="ui-table w-full min-w-[64rem] text-left text-sm">
          <thead class="text-xs font-semibold text-ink-subtle">
            <tr>
              <th class="px-3 py-2">#</th>
              <th class="px-3 py-2">Etapa</th>
              <th class="px-3 py-2">Llegada</th>
              <th class="px-3 py-2">Salida</th>
              <th class="px-3 py-2 text-right">Permanencia</th>
              <th class="px-3 py-2 text-right">Franquicia</th>
              <th class="px-3 py-2 text-right">Días calculados</th>
              <th class="px-3 py-2 text-right">Días a liquidar</th>
              <th class="px-3 py-2">Concepto</th>
              <th class="px-3 py-2 text-right">Importe</th>
              <th v-if="canRegisterCosts" class="px-3 py-2">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-border-subtle">
            <tr v-for="entry in logbook" :key="entry.id">
              <td class="px-3 py-2 text-ink-muted">{{ entry.orden }}</td>
              <td class="px-3 py-2">
                <p class="font-semibold text-ink">{{ entry.tipo_label }}</p>
                <p class="text-xs text-ink-muted">{{ entry.ubicacion }}</p>
                <p v-if="entry.empleado" class="text-xs text-ink-muted">{{ entry.empleado }}</p>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDate(entry.llegada) }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ entry.salida ? fmtDate(entry.salida) : 'En espera' }}</td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ entry.dias_permanencia === null ? '—' : `${entry.dias_permanencia} días` }}</td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ quantityLabel(entry.horas_libres / 24) }} días</td>
              <td class="px-3 py-2 text-right text-ink-muted">{{ entry.dias_calculados === null ? '—' : quantityLabel(entry.dias_calculados) }}</td>
              <td class="px-3 py-2 text-right font-semibold text-ink">{{ entry.dias_liquidados === null ? '—' : quantityLabel(entry.dias_liquidados) }}<span v-if="entry.dias_ajustados !== null" class="block text-xs font-normal text-warning-strong">Corregido: {{ entry.motivo_ajuste || 'sin motivo' }}</span></td>
              <td class="px-3 py-2 text-ink">{{ entry.concepto || '—' }}<span v-if="entry.importe_unitario !== null" class="block text-xs text-ink-muted">{{ money(entry.importe_unitario, entry.moneda ?? 'ARS') }} / día</span></td>
              <td class="px-3 py-2 text-right font-semibold text-ink">{{ entry.importe_ars === null ? '—' : money(entry.importe_ars) }}</td>
              <td v-if="canRegisterCosts" class="whitespace-nowrap px-3 py-2">
                <div class="flex gap-2">
                  <button type="button" :class="secondaryButton" @click="openLogbookModal(entry)">Editar</button>
                  <form method="post" :action="movementUrl('logbook', entry.id, true)" @submit="confirmDelete($event, 'esta etapa del diario')"><input type="hidden" :name="csrf.name" :value="csrf.hash" /><button type="submit" :class="dangerButton">Quitar</button></form>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelCard>

    <div class="mb-5 grid gap-5 xl:grid-cols-2">
      <PanelCard title="Equipo y choferes" :count="assignments.length">
        <p v-if="assignments.length === 0" class="text-sm text-ink-muted">El viaje no tiene asignaciones registradas.</p>
        <ul v-else class="divide-y divide-border-subtle">
          <li v-for="(assignment, index) in assignments" :key="`${assignment.rol}-${index}`" class="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
            <div>
              <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ assignment.rol_label }}</p>
              <p class="mt-0.5 text-sm font-semibold text-ink">{{ assignment.label || 'Sin dato' }}</p>
              <p v-if="assignment.porcentaje_liquidacion !== null && assignment.porcentaje_liquidacion !== undefined" class="mt-0.5 text-xs font-semibold text-primary">Liquidación: {{ Number(assignment.porcentaje_liquidacion).toLocaleString('es-AR', { maximumFractionDigits: 2 }) }}%</p>
              <p v-else-if="assignment.master_percentage !== null && assignment.master_percentage !== undefined" class="mt-0.5 text-xs font-semibold text-warning-strong">Liquidación: {{ Number(assignment.master_percentage).toLocaleString('es-AR', { maximumFractionDigits: 2 }) }}% del maestro · guardá para fijarlo en el viaje</p>
              <form v-if="canRegisterCosts && assignment.rol === 'CHOFER' && assignment.empleado_id" method="post" :action="data.links?.percentage" class="mt-2 flex flex-wrap items-end gap-2">
                <input type="hidden" :name="csrf.name" :value="csrf.hash" />
                <input type="hidden" name="empleado_id" :value="assignment.empleado_id" />
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">% de liquidación del viaje</span>
                  <input type="number" name="porcentaje" min="0" max="100" step="0.01" :value="assignment.porcentaje_liquidacion ?? assignment.master_percentage ?? ''" :class="fieldClass" />
                </label>
                <button type="submit" :class="secondaryButton">Guardar %</button>
              </form>
            </div>
            <p class="text-xs text-ink-muted">{{ fmtDate(assignment.desde) }} — {{ assignment.hasta ? fmtDate(assignment.hasta) : 'sin fin' }}</p>
          </li>
        </ul>
      </PanelCard>

      <PanelCard id="viaje-cierre" :title="canClose ? 'Cierre del viaje' : 'Acciones del viaje'" class="scroll-mt-[calc(var(--trip-scroll-offset))]" v-if="data.canStart || canClose">
        <form v-if="data.canStart" method="post" :action="`${data.links?.detail ?? ''}/iniciar`" class="mb-5 rounded-2xl bg-surface-subtle p-4">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <h3 class="flex items-center gap-2 text-sm font-bold text-ink"><CheckCircleIcon class="size-4 text-success" aria-hidden="true" />Registrar salida real</h3>
          <p class="mt-1 text-xs text-ink-muted">Al iniciar, el viaje pasa a En curso. Si no indicás la fecha, se usa la fecha actual.</p>
          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Fecha de salida</span>
              <input type="date" name="fecha_salida_real" :value="today" :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Odómetro de salida</span>
              <input type="number" name="km_salida" min="0" step="1" required :value="trip.km_salida ?? ''" :class="fieldClass" />
            </label>
          </div>
          <button type="submit" :class="[primaryButton, 'mt-3']">Iniciar viaje</button>
        </form>

        <p v-if="cierrePendiente" class="mb-5 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-xs text-warning-strong">
          El recorrido terminó el {{ fmtDate(fechaCierreSugerida) }} pero el viaje sigue En curso. Cargá el odómetro de regreso y cerrá el viaje para liberar el equipo y registrar la lectura.
        </p>

        <form v-if="canClose" method="post" :action="data.links?.finish" class="mb-5 rounded-2xl bg-surface-subtle p-4" data-testid="close-trip-form" @submit="confirmClose">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <h3 class="flex items-center gap-2 text-sm font-bold text-ink"><CheckCircleIcon class="size-4 text-success" aria-hidden="true" />Cerrar viaje</h3>
          <p class="mt-1 text-xs text-ink-muted">Al cerrar, el viaje pasa a Finalizado y se genera la lectura del equipo con el km de regreso.</p>
          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Fecha de regreso</span>
              <input type="date" name="fecha_regreso_real" :value="fechaCierreSugerida || today" :class="fieldClass" />
              <span v-if="fechaCierreSugerida" class="mt-1 block text-xs text-ink-muted">Fecha de fin del último tramo cerrado.</span>
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Odómetro de regreso</span>
              <input v-model="kmRegresoDraft" type="number" name="km_regreso" step="1" required :min="trip.km_salida ?? 0" :class="fieldClass" data-testid="close-km-regreso" />
              <span v-if="kmCierreHint" class="mt-1 block text-xs text-ink-muted" data-testid="close-km-hint">{{ kmCierreHint }}</span>
            </label>
          </div>
          <div class="mt-3 grid gap-2 rounded-2xl bg-surface-subtle px-3 py-2 text-sm sm:grid-cols-4" data-testid="close-preview">
            <div><p class="text-xs text-ink-muted">Odómetro de salida</p><p class="font-semibold text-ink">{{ trip.km_salida === null || trip.km_salida === undefined ? '—' : `${number(trip.km_salida)} km` }}</p><button v-if="canEdit" type="button" class="text-xs font-semibold text-primary hover:underline" @click="openTripEdit">Corregir</button></div>
            <div><p class="text-xs text-ink-muted">Km recorridos</p><p class="font-semibold text-ink" data-testid="close-km-recorridos">{{ closePreview.km === null || closePreview.km <= 0 ? '—' : `${number(closePreview.km)} km` }}</p></div>
            <div><p class="text-xs text-ink-muted">Litros del camión</p><p class="font-semibold text-ink">{{ liters(totals.fuel_liters) }}</p><p v-if="Number(totals.fuel_liters_camara_fria ?? 0) > 0" class="text-xs text-ink-muted">+ {{ liters(totals.fuel_liters_camara_fria) }} cámara fría</p><p v-if="Number(totals.fuel_liters_urea ?? 0) > 0" class="text-xs text-ink-muted">+ {{ liters(totals.fuel_liters_urea) }} urea</p></div>
            <div><p class="text-xs text-ink-muted">Consumo</p><p class="font-semibold text-ink" data-testid="close-consumption">{{ closePreview.litersPer100 === null ? '—' : `${closePreview.litersPer100.toLocaleString('es-AR')} L/100 km` }}</p><p v-if="closePreview.kmPerLiter !== null" class="text-xs text-ink-muted">{{ closePreview.kmPerLiter.toLocaleString('es-AR') }} km/L</p></div>
          </div>
          <p v-if="closePreview.warning" class="mt-3 rounded-lg border border-danger/30 bg-danger-subtle px-3 py-2 text-xs font-semibold text-danger-strong" data-testid="close-consumption-warning">{{ closePreview.warning }}</p>
          <div v-if="!totals.has_legs || !totals.fuel_liters || fuelWithoutPrice > 0 || !totals.expense_amount_ars" class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-xs text-warning-strong">
            <p v-if="!totals.has_legs">No hay tramos cargados.</p>
            <p v-if="!totals.fuel_liters">No hay combustible cargado.</p>
            <p v-else-if="fuelWithoutPrice > 0" data-close-fuel-pending>{{ fuelWithoutPrice === 1 ? 'Hay 1 carga' : `Hay ${fuelWithoutPrice} cargas` }} de combustible sin precio. Podés cerrar y completarlas después en «Combustible sin precio».</p>
            <p v-if="!totals.expense_amount_ars">No hay gastos cargados.</p>
            <p class="mt-1">Podés cerrar igual, pero revisá que corresponda.</p>
          </div>
          <p v-if="closeBlocked" class="mt-3 rounded-lg border border-danger/30 bg-danger-subtle px-3 py-2 text-xs font-semibold text-danger-strong">{{ closeBlockMessage }}</p>
          <button type="submit" :disabled="closeBlocked || closeKmInvalid" :class="[primaryButton, 'mt-3', closeBlocked || closeKmInvalid ? 'cursor-not-allowed opacity-50' : '']" data-testid="close-submit">Cerrar y generar lectura</button>
        </form>

      </PanelCard>
    </div>

    <div id="viaje-cargas-detalle" class="space-y-5 scroll-mt-[calc(var(--trip-scroll-offset))]">
      <PanelCard title="Combustible" :count="fuel.length">
        <p v-if="!canRegisterCosts" class="mb-4 rounded-lg bg-surface p-3 text-sm text-ink-muted">El viaje está cancelado o finalizado; sus costos quedan de solo lectura<template v-if="fuelWithoutPrice > 0 && canCompleteFuelPrices">, salvo el precio del combustible que falta</template>.</p>
        <div v-if="fuelWithoutPrice > 0" class="mb-4 flex flex-col gap-2 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm text-warning-strong sm:flex-row sm:items-center sm:justify-between" data-fuel-pending-banner>
          <p>{{ fuelWithoutPrice === 1 ? '1 carga' : `${fuelWithoutPrice} cargas` }} sin precio ({{ liters(totals.fuel_liters_without_price) }}). Su importe se suma cuando se complete el precio.</p>
          <a v-if="canCompleteFuelPrices" :href="data.links?.fuelPending" class="shrink-0 font-semibold underline">Completar precios</a>
        </div>
        <p v-if="fuel.length === 0" class="text-sm text-ink-muted">Todavía no hay cargas de combustible.</p>
        <div v-else class="overflow-x-auto">
          <table class="ui-table w-full min-w-[52rem] text-left text-sm">
            <thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-3 py-2">Fecha</th><th class="px-3 py-2 text-right">Litros</th><th class="px-3 py-2">Destino</th><th class="px-3 py-2 text-right">Importe</th><th class="px-3 py-2 text-right">ARS</th><th class="px-3 py-2 text-right">Odómetro</th><th class="px-3 py-2">Tramo</th><th class="px-3 py-2">Estación</th><th class="px-3 py-2">Comprobante</th><th class="px-3 py-2">Observaciones</th><th v-if="canRegisterCosts" class="px-3 py-2">Acciones</th></tr></thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="load in fuel" :key="load.id"><td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDateTime(load.fecha) }}</td><td class="px-3 py-2 text-right text-ink">{{ number(load.litros) }}</td><td class="px-3 py-2 text-ink-muted">{{ load.destino_label || fuelDestinationLabel(load.destino) }}</td><template v-if="load.importe === null || load.importe === undefined"><td colspan="2" class="px-3 py-2 text-right" data-fuel-without-price><span class="rounded-full bg-warning-subtle px-2 py-0.5 text-xs font-semibold text-warning-strong">Sin precio</span></td></template><template v-else><td class="px-3 py-2 text-right text-ink-muted">{{ money(load.importe, load.moneda) }}</td><td class="px-3 py-2 text-right font-semibold text-ink">{{ money(load.importe_ars) }}</td></template><td class="px-3 py-2 text-right text-ink-muted">{{ load.kilometraje === null ? '—' : number(load.kilometraje) }}</td><td class="px-3 py-2 text-ink-muted">{{ legLabel(load.tramo_id) }}</td><td class="px-3 py-2 text-ink-muted">{{ load.estacion || '—' }}</td><td class="px-3 py-2 text-ink-muted">{{ load.comprobante || '—' }}</td><td class="px-3 py-2 text-ink-muted">{{ load.observaciones || '—' }}</td><td v-if="canRegisterCosts" class="whitespace-nowrap px-3 py-2"><div class="flex gap-2"><button type="button" :class="secondaryButton" @click="openEditModal('fuel', load)">Editar</button><form method="post" :action="movementUrl('fuel', load.id, true)" @submit="confirmDelete($event, 'esta carga de combustible')"><input type="hidden" :name="csrf.name" :value="csrf.hash" /><button type="submit" :class="dangerButton">Quitar</button></form></div></td></tr>
            </tbody>
          </table>
        </div>
      </PanelCard>

      <PanelCard title="Gastos" :count="expenses.length">
        <p v-if="!canRegisterCosts" class="mb-4 rounded-lg bg-surface p-3 text-sm text-ink-muted">El viaje está cancelado o finalizado; sus costos quedan de solo lectura.</p>
        <p v-if="expenses.length === 0" class="text-sm text-ink-muted">Todavía no hay gastos cargados.</p>
        <div v-else class="overflow-x-auto">
          <table class="ui-table w-full min-w-[64rem] text-left text-sm">
            <thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-3 py-2">Fecha</th><th class="px-3 py-2">Categoría</th><th class="px-3 py-2">Concepto</th><th class="px-3 py-2 text-right">Cant.</th><th class="px-3 py-2 text-right">Importe</th><th class="px-3 py-2 text-right">ARS</th><th class="px-3 py-2">Medio</th><th class="px-3 py-2">Tramo</th><th class="px-3 py-2">Pagado por</th><th class="px-3 py-2">Comprobante</th><th class="px-3 py-2">Observaciones</th><th v-if="canRegisterCosts" class="px-3 py-2">Acciones</th></tr></thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="expense in expenses" :key="expense.id"><td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDateTime(expense.fecha) }}</td><td class="px-3 py-2 text-ink">{{ uiLabels.humanizeCode(expense.categoria || 'Sin categoría') }}</td><td class="px-3 py-2 text-ink">{{ expense.concepto_catalogo || '—' }}</td><td class="px-3 py-2 text-right text-ink-muted">{{ quantityLabel(expense.cantidad) }}</td><td class="px-3 py-2 text-right text-ink-muted">{{ money(expense.importe, expense.moneda) }}</td><td class="px-3 py-2 text-right font-semibold text-ink">{{ money(expense.importe_ars) }}</td><td class="px-3 py-2 text-ink-muted">{{ expense.medio_pago || '—' }}</td><td class="px-3 py-2 text-ink-muted">{{ legLabel(expense.tramo_id) }}</td><td class="px-3 py-2 text-ink-muted">{{ paidByLabel[expense.pagado_por] ?? 'Empresa' }}</td><td class="px-3 py-2 text-ink-muted">{{ expense.comprobante || '—' }}</td><td class="px-3 py-2 text-ink-muted">{{ expense.observaciones || '—' }}</td><td v-if="canRegisterCosts" class="whitespace-nowrap px-3 py-2"><div class="flex gap-2"><button type="button" :class="secondaryButton" @click="openEditModal('expense', expense)">Editar</button><form method="post" :action="movementUrl('expense', expense.id, true)" @submit="confirmDelete($event, 'este gasto')"><input type="hidden" :name="csrf.name" :value="csrf.hash" /><button type="submit" :class="dangerButton">Quitar</button></form></div></td></tr>
            </tbody>
          </table>
        </div>
      </PanelCard>

      <PanelCard title="Caja del chofer" :count="cashMovements.length">
        <p v-if="!canRegisterCosts" class="mb-4 rounded-lg bg-surface p-3 text-sm text-ink-muted">El viaje está cancelado o finalizado; la caja queda de solo lectura.</p>
        <p v-if="cashMovements.length === 0" class="text-sm text-ink-muted">Todavía no hay movimientos de caja.</p>
        <div v-else class="overflow-x-auto">
          <table class="ui-table w-full min-w-[42rem] text-left text-sm">
            <thead class="text-xs font-semibold text-ink-subtle"><tr><th class="px-3 py-2">Fecha</th><th class="px-3 py-2">Tipo</th><th class="px-3 py-2 text-right">Importe</th><th class="px-3 py-2 text-right">ARS</th><th class="px-3 py-2">Observaciones</th><th v-if="canRegisterCosts" class="px-3 py-2">Acciones</th></tr></thead>
            <tbody class="divide-y divide-border-subtle">
              <tr v-for="movement in cashMovements" :key="movement.id"><td class="whitespace-nowrap px-3 py-2 text-ink-muted">{{ fmtDateTime(movement.fecha) }}</td><td class="px-3 py-2 text-ink">{{ cashTypeLabel[movement.tipo] ?? movement.tipo }}</td><td class="px-3 py-2 text-right text-ink-muted">{{ money(movement.importe, movement.moneda) }}</td><td class="px-3 py-2 text-right font-semibold text-ink">{{ money(movement.importe_ars) }}</td><td class="px-3 py-2 text-ink-muted">{{ movement.observaciones || '—' }}</td><td v-if="canRegisterCosts" class="whitespace-nowrap px-3 py-2"><div class="flex gap-2"><button type="button" :class="secondaryButton" @click="openEditModal('cash', movement)">Editar</button><form method="post" :action="movementUrl('cash', movement.id, true)" @submit="confirmDelete($event, 'este movimiento de caja')"><input type="hidden" :name="csrf.name" :value="csrf.hash" /><button type="submit" :class="dangerButton">Quitar</button></form></div></td></tr>
            </tbody>
          </table>
        </div>
      </PanelCard>
    </div>

    <PanelCard title="Paradas operativas" :count="stops.length" class="mt-5">
      <p v-if="stops.length === 0" class="text-sm text-ink-muted">No hay paradas operativas cargadas. Los tramos con cliente y fletes se administran en la sección Tramos.</p>
      <ol v-else class="space-y-4">
        <li v-for="stop in stops" :key="stop.orden" class="rounded-2xl bg-surface-subtle p-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <p class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Parada {{ stop.orden }} · {{ stop.tipo_label }}</p>
              <p class="mt-1 text-sm font-bold text-ink">{{ stop.ubicacion }}</p>
              <p v-if="stop.cliente" class="mt-0.5 text-sm text-ink-muted">Cliente: {{ stop.cliente }}</p>
              <p v-if="stop.domicilio" class="mt-0.5 text-xs text-ink-muted">{{ stop.domicilio }}</p>
            </div>
            <p class="text-xs text-ink-muted">Estimada: {{ stop.fecha_estimada ? fmtDateTime(stop.fecha_estimada) : 'sin fecha' }}</p>
          </div>
          <dl v-if="stop.descripcion_carga || stop.cantidad || stop.observaciones" class="mt-3 grid gap-2 border-t border-border-subtle pt-3 text-sm sm:grid-cols-3">
            <div v-if="stop.descripcion_carga"><dt class="text-xs text-ink-muted">Carga</dt><dd class="font-semibold text-ink">{{ stop.descripcion_carga }}</dd></div>
            <div v-if="stop.cantidad"><dt class="text-xs text-ink-muted">Cantidad</dt><dd class="font-semibold text-ink">{{ number(stop.cantidad) }} {{ stop.unidad ?? '' }}</dd></div>
            <div v-if="stop.observaciones"><dt class="text-xs text-ink-muted">Observaciones</dt><dd class="font-semibold text-ink">{{ stop.observaciones }}</dd></div>
          </dl>
        </li>
      </ol>
    </PanelCard>

    <dialog v-if="canEdit" ref="tripDialog" aria-labelledby="trip-edit-title" @close="closeTripEdit" @click.self="tripDialog?.close()" class="m-auto w-[min(52rem,calc(100vw-2rem))] max-h-[calc(100vh-2rem)] overflow-y-auto rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60">
      <div v-if="tripDraft" class="p-5 sm:p-6">
        <div class="mb-5 flex items-start justify-between gap-4 pb-1">
          <div>
            <h2 id="trip-edit-title" class="text-lg font-bold text-ink">Editar viaje #{{ trip.numero }}</h2>
            <p class="mt-1 text-sm text-ink-muted">Podés corregir equipo, fechas, odómetro, choferes y observaciones mientras el viaje no esté cerrado.</p>
          </div>
          <button type="button" aria-label="Cerrar" @click="tripDialog?.close()" class="grid size-9 shrink-0 place-items-center rounded-lg text-ink-muted hover:bg-surface-subtle hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">×</button>
        </div>
        <form method="post" :action="data.links?.update ?? data.links?.detail">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <div class="grid gap-4 md:grid-cols-2">
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Tractor o camión</span>
              <AutocompleteSelect v-model="tripDraft.tractorId" name="tractor_id" :options="editTractorOptions" placeholder="Elegí el tractor o camión" required />
              <span class="mt-1 block text-xs text-ink-muted">Al elegir otro tractor, el semirremolque se completa con la patente que tiene enganchada.</span>
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Semirremolques del viaje</span>
              <AutocompleteSelect v-model="tripDraft.trailerIds" name="acoplado_id[]" :options="editTrailerOptions" placeholder="Sin semirremolque" multiple />
              <span class="mt-1 block text-xs text-ink-muted">{{ editTrailerHint }}</span>
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">{{ trip.estado === 'PLANIFICADO' ? 'Fecha de salida' : 'Fecha real de salida' }}</span>
              <input v-model="tripDraft.departure" type="date" name="fecha_salida_real" required :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Odómetro de salida (km)</span>
              <input v-model="tripDraft.kmSalida" type="number" min="0" step="1" name="km_salida" required :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Choferes</span>
              <AutocompleteSelect v-model="tripDraft.driverIds" name="choferes[]" :options="editDriverOptions" placeholder="Elegí uno o más choferes" multiple required />
            </label>
          </div>
          <div v-if="tripDraft.driverIds.length" class="mt-4 rounded-2xl bg-surface-subtle p-3">
            <p class="text-sm font-semibold text-ink">% de liquidación del chofer</p>
            <div v-for="driverId in tripDraft.driverIds" :key="driverId" class="mt-3 flex flex-wrap items-center justify-between gap-2">
              <span class="text-sm font-semibold text-ink">{{ editDriverOptions.find((driver) => String(driver.value) === String(driverId))?.label ?? `Chofer ${driverId}` }}</span>
              <label class="flex items-center gap-1.5">
                <input v-model="tripDraft.percentages[driverId]" type="number" min="0" max="100" step="0.01" :name="`choferes_porcentajes[${driverId}]`" :class="[fieldClass, 'w-24 text-right']" />
                <span class="text-sm font-semibold text-ink-muted">%</span>
              </label>
            </div>
          </div>
          <label class="mt-4 block">
            <span class="mb-1.5 block text-sm font-semibold text-ink">Observaciones</span>
            <textarea v-model="tripDraft.notes" name="observaciones" rows="3" maxlength="1000" :class="fieldClass"></textarea>
          </label>
          <div class="mt-5 flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4">
            <button v-if="canCancelTrip" type="button" @click="openTripCancel" :class="[dangerButton, 'mr-auto']" data-testid="trip-edit-cancel-button">Anular viaje</button>
            <button type="button" @click="tripDialog?.close()" :class="secondaryButton">Volver</button>
            <button type="submit" :class="primaryButton">Guardar cambios</button>
          </div>
        </form>
      </div>
    </dialog>

    <dialog v-if="canEdit || canCorrectLegs" ref="legDialog" aria-labelledby="leg-edit-title" @close="closeLegEdit" @click.self="legDialog?.close()" class="m-auto w-[min(52rem,calc(100vw-2rem))] max-h-[calc(100vh-2rem)] overflow-y-auto rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60">
      <div v-if="legDraft" class="p-5 sm:p-6">
        <div class="mb-5 flex items-start justify-between gap-4 pb-1">
          <div>
            <h2 id="leg-edit-title" class="text-lg font-bold text-ink">{{ legDraft.correction ? 'Corregir tramo' : 'Editar tramo' }} del viaje #{{ trip.numero }}</h2>
            <p v-if="legDraft.correction" class="mt-1 text-sm text-ink-muted">El viaje está finalizado: la corrección queda auditada y no cambia su estado ni su regreso.</p>
            <p v-else class="mt-1 text-sm text-ink-muted">Los fletes se pueden completar ahora o antes de cerrar el viaje.</p>
          </div>
          <button type="button" aria-label="Cerrar" @click="legDialog?.close()" class="grid size-9 shrink-0 place-items-center rounded-lg text-ink-muted hover:bg-surface-subtle hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">×</button>
        </div>
        <form method="post" :action="legDraft.correction ? `${data.links?.legs ?? ''}/${legDraft.id}/corregir` : `${data.links?.detail ?? ''}/tramos/${legDraft.id}`" @submit="submitLegEdit">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <div class="grid gap-4 md:grid-cols-2">
            <label v-if="legDraft.correction" class="block md:col-span-2">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Motivo de la corrección</span>
              <input v-model="legDraft.reason" type="text" name="motivo_correccion" minlength="5" maxlength="255" required placeholder="Explicá por qué corregís el tramo (por ejemplo, error en la moneda o el importe del flete)" :class="fieldClass" data-testid="leg-correction-reason" />
              <span class="mt-1.5 block text-xs text-ink-muted">Entre 5 y 255 caracteres. Queda registrado en la auditoría junto con el antes y el después del tramo.</span>
              <span v-if="legFormError" class="mt-1 block text-xs font-semibold text-danger-strong" role="alert" data-testid="leg-correction-error">{{ legFormError }}</span>
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Localidad de origen</span>
              <AutocompleteSelect v-model="legDraft.originId" name="localidad_origen_id" :options="localityOptions" :search-url="data.links?.localities" placeholder="Buscá la localidad" required allow-create @create="openLocalityModal('localidad_origen_id', $event, 'leg')" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Localidad de destino</span>
              <AutocompleteSelect v-model="legDraft.destinationId" name="localidad_destino_id" :options="localityOptions" :search-url="data.links?.localities" placeholder="Buscá la localidad" required allow-create @create="openLocalityModal('localidad_destino_id', $event, 'leg')" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Cliente del tramo</span>
              <AutocompleteSelect v-model="legDraft.customerId" name="cliente_id" :options="customerOptions" placeholder="Elegí el cliente" required />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Toneladas (opcional)</span>
              <input v-model="legDraft.tonnes" type="number" min="0" step="0.01" name="toneladas" :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Km del tramo (opcional)</span>
              <input v-model="legDraft.km" type="number" min="0" step="0.01" name="km" :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Moneda del flete de facturación</span>
              <select v-model="legDraft.moneda" name="moneda" :class="fieldClass" required @change="setLegCurrency">
                <option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Cotización a ARS (facturación)</span>
              <input v-model="legDraft.cotizacion" type="number" min="0.000001" step="0.000001" name="cotizacion" :required="legDraft.moneda !== 'ARS'" :disabled="legDraft.moneda === 'ARS'" :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Flete de facturación ({{ legDraft.moneda }}, opcional)</span>
              <input v-model="legDraft.invoiceAmount" type="number" min="0" step="0.01" name="flete_facturacion" :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Moneda del flete de liquidación</span>
              <div class="flex gap-2">
                <select v-model="legDraft.moneda_liquidacion" name="moneda_liquidacion" :class="fieldClass" required @change="setLegLiquidationCurrency">
                  <option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option>
                </select>
                <button type="button" :class="secondaryButton" @click="legLiquidationInPesos">En pesos</button>
              </div>
              <span class="mt-1.5 block text-xs text-ink-muted">Se puede cargar en pesos aunque el flete de facturación esté en otra moneda.</span>
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Cotización a ARS (liquidación)</span>
              <input :value="effectiveLiquidationRate(legDraft)" type="number" min="0.000001" step="0.000001" name="cotizacion_liquidacion" :required="!liquidationRateDisabled(legDraft)" :disabled="liquidationRateDisabled(legDraft)" :class="fieldClass" @input="legDraft.cotizacion_liquidacion = $event.target.value" />
              <span class="mt-1.5 block text-xs text-ink-muted">{{ liquidationRateDisabled(legDraft) ? (liquidationCurrency(legDraft) === 'ARS' ? 'En pesos se usa cotización 1.' : 'Usa la misma cotización que la de facturación.') : `Ingresá cuántos ARS vale 1 ${liquidationCurrency(legDraft)}.` }}</span>
            </label>
            <TripLegLiquidationBasisFields v-model="legDraft.basis" class="md:col-span-2" id-prefix="edit-leg-basis" :currency="liquidationCurrency(legDraft)" />
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Fecha de inicio (opcional)</span>
              <input v-model="legDraft.startDate" type="date" name="fecha_inicio" :class="fieldClass" />
            </label>
            <label class="block">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Fecha de fin (opcional)</span>
              <input v-model="legDraft.endDate" type="date" name="fecha_fin" :class="fieldClass" />
            </label>
            <label class="block md:col-span-2">
              <span class="mb-1.5 block text-sm font-semibold text-ink">Observaciones del tramo</span>
              <input v-model="legDraft.notes" type="text" maxlength="500" name="observaciones" :class="fieldClass" />
            </label>
          </div>
          <div class="mt-5 flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4">
            <button v-if="canCancelLegs && !legDraft.correction" type="button" @click="openLegCancel(legs.find((item) => item.id === legDraft.id) ?? legDraft)" :class="[dangerButton, 'mr-auto']" data-testid="leg-edit-cancel-button">Anular tramo</button>
            <button type="button" @click="legDialog?.close()" :class="secondaryButton">Volver</button>
            <button type="submit" :class="primaryButton" data-testid="leg-edit-submit">{{ legDraft.correction ? 'Guardar corrección' : 'Guardar tramo' }}</button>
          </div>
        </form>
      </div>
    </dialog>

    <dialog v-if="canRegisterCosts" ref="entryDialog" aria-labelledby="entry-dialog-title" @close="handleEntryDialogClose" @click.self="entryDialog?.close()" class="m-auto w-[min(48rem,calc(100vw-2rem))] max-h-[calc(100vh-2rem)] overflow-y-auto rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60">
      <div v-if="activeEntryModal" class="p-5 sm:p-6">
        <div class="mb-5 flex items-start justify-between gap-4 pb-1">
          <div>
            <h2 id="entry-dialog-title" class="text-lg font-bold text-ink">{{ entryDialogTitle }}</h2>
            <p class="mt-1 text-sm text-ink-muted">Viaje #{{ trip.numero }}</p>
          </div>
          <button type="button" aria-label="Cerrar" @click="entryDialog?.close()" class="grid size-9 shrink-0 place-items-center rounded-lg text-ink-muted hover:bg-surface-subtle hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">×</button>
        </div>

        <form v-if="activeEntryModal === 'fuel'" ref="fuelForm" method="post" :action="editingEntry ? movementUrl('fuel', editingEntry.id) : data.links?.fuel" @submit="submitEntryForm">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <input type="hidden" name="confirma_cotizacion_uno" value="0" />
          <p class="text-sm text-ink-muted">Los litros y el odómetro permiten calcular el consumo del viaje. Si todavía no tenés el precio, dejá el importe vacío: la carga queda en “Combustible sin precio” para completarla después.</p>
          <p class="mt-3 rounded-lg bg-surface-subtle px-3 py-2 text-sm text-ink-muted" data-testid="entry-loaded-summary">{{ loadedSummaryText('fuel') }}</p>
          <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <div class="block"><label for="fuel-entry-fecha" class="mb-1 block text-xs font-semibold text-ink-muted">Fecha y hora</label><DateTimeDmyInput id="fuel-entry-fecha" ref="fuelDateInput" v-model="entryDraft.fechaHora" /></div>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Litros</span><input type="number" name="litros" min="0.01" step="0.01" v-model="entryDraft.litros" required :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Destino</span><select name="destino" v-model="entryDraft.destino" :class="fieldClass"><option value="TRACTOR">Camión</option><option value="CAMARA_FRIA">Cámara fría (equipo de frío)</option><option value="UREA">Urea (AdBlue)</option></select><span class="mt-1 block text-xs text-ink-muted">La cámara fría y la urea suman al costo, no al consumo del camión.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Importe (opcional)</span><input type="number" name="importe" min="0.01" step="0.01" :value="entryMoney.amount" placeholder="Sin precio todavía" :class="fieldClass" data-fuel-amount @input="onEntryAmountInput" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda</span><select name="moneda" :value="entryMoney.currency" :class="fieldClass" @change="onEntryCurrencyChange"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización a ARS</span><input type="number" name="cotizacion" min="0.000001" step="0.000001" :value="entryMoney.rate" :disabled="entryRateDisabled" :required="entryMoney.currency !== 'ARS'" :class="fieldClass" @input="onEntryRateInput" /><span v-if="entryMoney.currency !== 'ARS' && !currencyRate(entryMoney.currency)" class="mt-1 block text-xs text-warning-strong">No hay cotización configurada para esta empresa. Ingresala manualmente.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Odómetro</span><input type="number" name="kilometraje" min="1" step="1" v-model="entryDraft.kilometraje" :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Estación</span><input type="text" name="estacion" maxlength="120" v-model="entryDraft.estacion" :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Tramo (opcional)</span><select name="tramo_id" v-model="entryDraft.tramoId" :class="fieldClass"><option value="">Todo el viaje</option><option v-for="leg in legs" :key="leg.id" :value="leg.id">{{ leg.orden }} · {{ leg.origen }} → {{ leg.destino }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Comprobante</span><input type="text" name="comprobante" maxlength="80" v-model="entryDraft.comprobante" :class="fieldClass" /></label>
            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span><input type="text" name="observaciones" maxlength="500" v-model="entryDraft.observaciones" :class="fieldClass" /></label>
          </div>
          <p v-if="entryEquivalentArs !== null" class="mt-3 text-sm font-semibold text-ink">Equivalente: {{ money(entryEquivalentArs, 'ARS') }}</p>
          <label v-if="editingEntry" class="mt-4 block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Motivo del cambio</span><input type="text" name="motivo_cambio" maxlength="500" :class="fieldClass" placeholder="Explicá por qué corregís este movimiento" /><span class="mt-1 block text-xs text-ink-muted">Obligatorio solo si cambiás importe, moneda o cotización.</span></label>
          <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4"><button type="button" @click="entryDialog?.close()" :class="secondaryButton">Volver</button><button type="submit" :class="primaryButton">{{ editingEntry ? 'Guardar cambios' : 'Guardar combustible' }}</button></div>
        </form>

        <form v-else-if="activeEntryModal === 'expense'" ref="expenseForm" method="post" :action="editingEntry ? movementUrl('expense', editingEntry.id) : data.links?.expense" data-concept-kind="expense" @submit="submitEntryForm">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <input type="hidden" name="confirma_cotizacion_uno" value="0" />
          <p class="text-sm text-ink-muted">Peajes, viáticos, carga/descarga y otros gastos del viaje. Si elegís un concepto, podés calcular el importe por cantidad.</p>
          <p class="mt-3 rounded-lg bg-surface-subtle px-3 py-2 text-sm text-ink-muted" data-testid="entry-loaded-summary">{{ loadedSummaryText('expense') }}</p>
          <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Categoría</span><AutocompleteSelect v-model="expenseCategoryId" name="categoria_id" :options="expenseCategoryOptions" placeholder="Buscá o escribí una categoría" :allow-create="canCreateExpenseCategories" empty-label="No hay categorías con ese nombre" @create="(name) => openCategoryModal(name)" /><span v-if="canCreateExpenseCategories" class="mt-1 block text-xs text-ink-muted">Si no existe, escribila y usá "Dar de alta" para crearla sin salir del viaje.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Concepto del catálogo</span><AutocompleteSelect v-model="expenseConceptId" name="concepto_id" :options="expenseConceptOptions" placeholder="Buscá o escribí un concepto" :allow-create="canCreateConcepts" empty-label="No hay conceptos con ese nombre" @update:model-value="(value) => applyConceptToForm('expense', value)" @create="(name) => openConceptModal(name, 'expense')" /><span v-if="canCreateConcepts" class="mt-1 block text-xs text-ink-muted">Si no existe, escribilo y usá “Dar de alta” para crearlo sin salir del viaje.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cantidad</span><input type="number" name="cantidad" min="0.01" step="0.01" v-model="entryDraft.cantidad" :class="fieldClass" @input="applyConceptToForm('expense', expenseConceptId)" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha y hora</span><input type="datetime-local" name="fecha" v-model="entryDraft.fechaHora" required :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Importe</span><input type="number" name="importe" min="0.01" step="0.01" :value="entryMoney.amount" :readonly="entryDraft.importeReadOnly" required :class="fieldClass" @input="onEntryAmountInput" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda</span><select name="moneda" :value="entryMoney.currency" :class="fieldClass" @change="onEntryCurrencyChange"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización a ARS</span><input type="number" name="cotizacion" min="0.000001" step="0.000001" :value="entryMoney.rate" :disabled="entryRateDisabled" :required="entryMoney.currency !== 'ARS'" :class="fieldClass" @input="onEntryRateInput" /><span v-if="entryMoney.currency !== 'ARS' && !currencyRate(entryMoney.currency)" class="mt-1 block text-xs text-warning-strong">No hay cotización configurada para esta empresa. Ingresala manualmente.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Medio de pago</span><select name="medio_pago_id" v-model="entryDraft.medioPagoId" :class="fieldClass"><option value="">Sin medio</option><option v-for="method in options.paymentMethods" :key="method.id" :value="method.id">{{ method.label }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Tramo (opcional)</span><select name="tramo_id" v-model="entryDraft.tramoId" :class="fieldClass"><option value="">Todo el viaje</option><option v-for="leg in legs" :key="leg.id" :value="leg.id">{{ leg.orden }} · {{ leg.origen }} → {{ leg.destino }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Pagado por</span><select name="pagado_por" v-model="entryDraft.pagadoPor" :class="fieldClass"><option value="EMPRESA">Empresa</option><option value="CHOFER">Chofer (a reintegrar)</option><option value="CAJA">Caja del chofer</option></select><span class="mt-1 block text-xs text-ink-muted">{{ expensePayerHint }}</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Comprobante</span><input type="text" name="comprobante" maxlength="80" v-model="entryDraft.comprobante" :class="fieldClass" /></label>
            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span><input type="text" name="observaciones" maxlength="500" v-model="entryDraft.observaciones" :class="fieldClass" /></label>
          </div>
          <p class="mt-2 text-xs text-ink-muted">Si el concepto no permite editar el importe, se calcula como cantidad × importe unitario.</p>
          <p v-if="entryEquivalentArs !== null" class="mt-2 text-sm font-semibold text-ink">Equivalente: {{ money(entryEquivalentArs, 'ARS') }}</p>
          <label v-if="editingEntry" class="mt-4 block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Motivo del cambio</span><input type="text" name="motivo_cambio" maxlength="500" :class="fieldClass" placeholder="Explicá por qué corregís este movimiento" /><span class="mt-1 block text-xs text-ink-muted">Obligatorio solo si cambiás importe, moneda o cotización.</span></label>
          <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4"><button type="button" @click="entryDialog?.close()" :class="secondaryButton">Volver</button><button type="submit" :class="primaryButton">{{ editingEntry ? 'Guardar cambios' : 'Guardar gasto' }}</button></div>
        </form>

        <form v-else-if="activeEntryModal === 'earning'" ref="earningForm" method="post" :action="editingEntry ? movementUrl('earning', editingEntry.id) : data.links?.earnings" data-concept-kind="earning" @submit="submitEntryForm">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <input type="hidden" name="confirma_cotizacion_uno" value="0" />
          <p class="text-sm text-ink-muted">Estadías y otros haberes del chofer. Elegí un concepto para calcular el importe por cantidad.</p>
          <p class="mt-3 rounded-lg bg-surface-subtle px-3 py-2 text-sm text-ink-muted" data-testid="entry-loaded-summary">{{ loadedSummaryText('earning') }}</p>
          <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label v-if="driverOptions.length > 1" class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Chofer</span><select name="empleado_id" v-model="entryDraft.empleadoId" :class="fieldClass"><option v-for="driver in driverOptions" :key="driver.value" :value="driver.value">{{ driver.label }}</option></select></label>
            <input v-else type="hidden" name="empleado_id" :value="entryDraft.empleadoId">
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha</span><input type="date" name="fecha" v-model="entryDraft.fechaDia" required :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Concepto del catálogo</span><AutocompleteSelect v-model="earningConceptId" name="concepto_id" :options="earningConceptOptions" placeholder="Buscá o escribí un concepto" :allow-create="canCreateConcepts" empty-label="No hay conceptos con ese nombre" @update:model-value="(value) => applyConceptToForm('earning', value)" @create="(name) => openConceptModal(name, 'earning')" /><span v-if="canCreateConcepts" class="mt-1 block text-xs text-ink-muted">Si no existe, escribilo y usá “Dar de alta” para crearlo sin salir del viaje.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cantidad (días o unidades)</span><input type="number" name="cantidad" min="0.01" step="0.01" v-model="entryDraft.cantidad" :class="fieldClass" @input="applyConceptToForm('earning', earningConceptId)" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Importe</span><input type="number" name="importe" min="0.01" step="0.01" :value="entryMoney.amount" :readonly="entryDraft.importeReadOnly" required :class="fieldClass" @input="onEntryAmountInput" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda</span><select name="moneda" :value="entryMoney.currency" :class="fieldClass" @change="onEntryCurrencyChange"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización a ARS</span><input type="number" name="cotizacion" min="0.000001" step="0.000001" :value="entryMoney.rate" :disabled="entryRateDisabled" :required="entryMoney.currency !== 'ARS'" :class="fieldClass" @input="onEntryRateInput" /><span v-if="entryMoney.currency !== 'ARS' && !currencyRate(entryMoney.currency)" class="mt-1 block text-xs text-warning-strong">No hay cotización configurada para esta empresa. Ingresala manualmente.</span></label>
            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-1 block text-xs font-semibold text-ink-muted">Concepto libre (si no elegís uno del catálogo)</span><input type="text" name="concepto" maxlength="120" v-model="entryDraft.concepto" :class="fieldClass" /></label>
            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span><input type="text" name="observaciones" maxlength="500" v-model="entryDraft.observaciones" :class="fieldClass" /></label>
          </div>
          <p class="mt-2 text-xs text-ink-muted">Si el concepto no permite editar el importe, se calcula como cantidad × importe unitario.</p>
          <p v-if="entryEquivalentArs !== null" class="mt-2 text-sm font-semibold text-ink">Equivalente: {{ money(entryEquivalentArs, 'ARS') }}</p>
          <label v-if="editingEntry" class="mt-4 block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Motivo del cambio</span><input type="text" name="motivo_cambio" maxlength="500" :class="fieldClass" placeholder="Explicá por qué corregís este movimiento" /><span class="mt-1 block text-xs text-ink-muted">Obligatorio solo si cambiás importe, moneda o cotización.</span></label>
          <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4"><button type="button" @click="entryDialog?.close()" :class="secondaryButton">Volver</button><button type="submit" :class="primaryButton">{{ editingEntry ? 'Guardar cambios' : 'Guardar haber' }}</button></div>
        </form>

        <form v-else-if="activeEntryModal === 'logbook'" method="post" :action="editingEntry ? movementUrl('logbook', editingEntry.id) : data.links?.logbook">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <p class="text-sm text-ink-muted">Cargá la llegada y la salida de la etapa. Los días se calculan por diferencia de fechas y se descuenta la franquicia de esa etapa. El haber se genera automáticamente.</p>
          <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Etapa</span><select v-model="logbookDraft.tipo" name="tipo" :class="fieldClass"><option value="CARGA">Carga</option><option value="FRONTERA">Frontera</option><option value="CLIENTE">Cliente / descarga</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Ubicación</span><input v-model="logbookDraft.ubicacion" type="text" name="ubicacion" maxlength="200" placeholder="Ej.: Frontera Brasil" required :class="fieldClass" /></label>
            <label v-if="driverOptions.length > 1" class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Chofer</span><select v-model="logbookDraft.empleadoId" name="empleado_id" :class="fieldClass"><option v-for="driver in driverOptions" :key="driver.value" :value="driver.value">{{ driver.label }}</option></select></label>
            <input v-else type="hidden" name="empleado_id" :value="logbookDraft.empleadoId" />
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Llegada</span><input v-model="logbookDraft.llegada" type="date" name="llegada" required :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Salida</span><input v-model="logbookDraft.salida" type="date" name="salida" :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Franquicia (horas)</span><input v-model="logbookDraft.horasLibres" type="number" name="horas_libres" min="0" step="1" :class="fieldClass" /><span class="mt-1 block text-xs text-ink-muted">48 h por defecto en cada etapa.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Concepto de estadía</span><AutocompleteSelect v-model="logbookDraft.conceptoId" name="concepto_id" :options="logbookConceptOptions" placeholder="Buscá o escribí un concepto" :allow-create="canCreateConcepts" empty-label="No hay conceptos por día" required @create="(name) => openConceptModal(name, 'logbook')" /><span v-if="canCreateConcepts" class="mt-1 block text-xs text-ink-muted">Podés crear el concepto de estadía acá mismo, sin ir a Maestros de viajes.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Días a liquidar (opcional)</span><input v-model="logbookDraft.diasAjustados" type="number" name="dias_ajustados" min="0" step="0.01" :placeholder="logbookCalculatedDays === null ? '' : String(logbookCalculatedDays)" :class="fieldClass" /><span class="mt-1 block text-xs text-ink-muted">Si lo dejás vacío se usan los días calculados.</span></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Motivo de la corrección</span><input v-model="logbookDraft.motivoAjuste" type="text" name="motivo_ajuste" maxlength="500" :class="fieldClass" /><span class="mt-1 block text-xs text-ink-muted">Obligatorio si corregís los días.</span></label>
            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span><input v-model="logbookDraft.observaciones" type="text" name="observaciones" maxlength="500" :class="fieldClass" /></label>
          </div>
          <div class="mt-4 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong">
            <p>Permanencia: <strong>{{ logbookPresenceDays === null ? '—' : `${logbookPresenceDays} días` }}</strong> · Franquicia: <strong>{{ quantityLabel(Number(logbookDraft.horasLibres ?? 0) / 24) }} días</strong> · Días calculados: <strong>{{ logbookCalculatedDays === null ? '—' : quantityLabel(logbookCalculatedDays) }}</strong></p>
            <p class="mt-1">Días a liquidar: <strong>{{ logbookLiquidatedDays === null ? '—' : quantityLabel(logbookLiquidatedDays) }}</strong><span v-if="logbookAmount !== null"> · Importe: <strong>{{ money(logbookAmount, logbookSelectedConcept?.currency ?? 'ARS') }}</strong></span></p>
            <p v-if="logbookNeedsReason" class="mt-1 text-warning-strong">Indicá el motivo de la corrección de días.</p>
          </div>
          <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4"><button type="button" @click="entryDialog?.close()" :class="secondaryButton">Volver</button><button type="submit" :class="primaryButton">{{ editingEntry ? 'Guardar cambios' : 'Guardar etapa' }}</button></div>
        </form>

        <form v-else-if="activeEntryModal === 'cash'" ref="cashForm" method="post" :action="editingEntry ? movementUrl('cash', editingEntry.id) : data.links?.cash" @submit="submitEntryForm">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <input type="hidden" name="confirma_cotizacion_uno" value="0" />
          <p class="text-sm text-ink-muted">La caja inicial, los anticipos y los adelantos de sueldo aumentan el importe a rendir, pero no son costo del viaje. Las devoluciones reducen el saldo pendiente.</p>
          <p class="mt-3 rounded-lg bg-surface-subtle px-3 py-2 text-sm text-ink-muted" data-testid="entry-loaded-summary">{{ loadedSummaryText('cash') }}</p>
          <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Tipo</span><select name="tipo" v-model="entryDraft.tipo" :class="fieldClass"><option value="CAJA_INICIAL">Caja inicial</option><option value="ANTICIPO">Anticipo</option><option value="RETIRO">Adelanto de sueldo</option><option value="DEVOLUCION">Devolución</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha y hora</span><input type="datetime-local" name="fecha" v-model="entryDraft.fechaHora" required :class="fieldClass" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Importe</span><input type="number" name="importe" min="0.01" step="0.01" :value="entryMoney.amount" required :class="fieldClass" @input="onEntryAmountInput" /></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda</span><select name="moneda" :value="entryMoney.currency" :class="fieldClass" @change="onEntryCurrencyChange"><option v-for="currency in currencies" :key="currency.code" :value="currency.code">{{ currency.code }} · {{ currency.label }}</option></select></label>
            <label class="block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Cotización a ARS</span><input type="number" name="cotizacion" min="0.000001" step="0.000001" :value="entryMoney.rate" :disabled="entryRateDisabled" :required="entryMoney.currency !== 'ARS'" :class="fieldClass" @input="onEntryRateInput" /><span v-if="entryMoney.currency !== 'ARS' && !currencyRate(entryMoney.currency)" class="mt-1 block text-xs text-warning-strong">No hay cotización configurada para esta empresa. Ingresala manualmente.</span></label>
            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span><input type="text" name="observaciones" maxlength="500" v-model="entryDraft.observaciones" :class="fieldClass" /></label>
          </div>
          <p v-if="entryEquivalentArs !== null" class="mt-3 text-sm font-semibold text-ink">Equivalente: {{ money(entryEquivalentArs, 'ARS') }}</p>
          <label v-if="editingEntry" class="mt-4 block"><span class="mb-1 block text-xs font-semibold text-ink-muted">Motivo del cambio</span><input type="text" name="motivo_cambio" maxlength="500" :class="fieldClass" placeholder="Explicá por qué corregís este movimiento" /><span class="mt-1 block text-xs text-ink-muted">Obligatorio solo si cambiás importe, moneda o cotización.</span></label>
          <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4"><button type="button" @click="entryDialog?.close()" :class="secondaryButton">Volver</button><button type="submit" :class="primaryButton">{{ editingEntry ? 'Guardar cambios' : 'Guardar movimiento' }}</button></div>
        </form>
      </div>
    </dialog>

    <dialog v-if="data.canImportFuel" ref="fuelImportDialog" aria-labelledby="fuel-import-title" @click.self="fuelImportDialog?.close()" class="w-[min(92vw,36rem)] rounded-card p-0 backdrop:bg-black/40">
      <form method="post" :action="data.links?.fuelImport" enctype="multipart/form-data" class="p-5 sm:p-6">
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 id="fuel-import-title" class="text-lg font-bold text-ink">Importar consumos de gasoil</h2>
            <p class="mt-1 text-sm text-ink-muted">
              Subí el <strong>ReporteConsumos</strong> (XLSX) de la tarjeta. Se van a cargar sólo las filas del camión
              <strong class="text-ink">{{ tripPlate || 'del viaje' }}</strong> dentro de las fechas del viaje, usando el total YER.
              El odómetro del reporte no se importa.
            </p>
          </div>
          <button type="button" aria-label="Cerrar" @click="fuelImportDialog?.close()" class="grid size-9 shrink-0 place-items-center rounded-full text-ink-muted hover:bg-surface-muted">×</button>
        </div>
        <input type="hidden" :name="csrf.name" :value="csrf.hash" />
        <label class="mt-5 block">
          <span class="mb-1 block text-xs font-semibold text-ink-muted">Archivo del reporte</span>
          <input type="file" name="archivo" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required :class="fieldClass" data-testid="fuel-import-file" />
        </label>
        <p class="mt-2 text-xs text-ink-muted">Después de subirlo vas a ver qué cargas entran, cuáles ya estaban y cuáles quedan afuera. No se guarda nada hasta que confirmes.</p>
        <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4">
          <button type="button" @click="fuelImportDialog?.close()" :class="secondaryButton">Volver</button>
          <button type="submit" :class="primaryButton">Ver qué se va a importar</button>
        </div>
      </form>
    </dialog>

    <dialog v-if="canCancelTrip || canCancelLegs" ref="cancelDialog" aria-labelledby="cancel-dialog-title" @close="closeCancelDialog" @click.self="cancelDialog?.close()" class="m-auto w-[min(36rem,calc(100vw-2rem))] max-h-[calc(100vh-2rem)] overflow-y-auto rounded-card bg-surface-raised p-0 text-ink shadow-xl backdrop:bg-black/60" data-testid="cancel-dialog">
      <div v-if="cancelTarget" class="p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4 pb-1">
          <h2 id="cancel-dialog-title" class="flex items-center gap-2 text-lg font-bold text-danger-strong"><XCircleIcon class="size-5 shrink-0" aria-hidden="true" />{{ cancelTarget.title }}</h2>
          <button type="button" aria-label="Cerrar" @click="cancelDialog?.close()" class="grid size-9 shrink-0 place-items-center rounded-lg text-ink-muted hover:bg-surface-subtle hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">×</button>
        </div>
        <form method="post" :action="cancelTarget.action">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <p class="text-sm text-ink-muted">{{ cancelTarget.description }}</p>
          <label class="mt-4 block">
            <span class="mb-1.5 block text-sm font-semibold text-ink">Motivo de la anulación</span>
            <textarea :name="cancelTarget.field" rows="3" maxlength="500" required placeholder="Por ejemplo: cargado por error, duplicado" :class="fieldClass"></textarea>
          </label>
          <div class="mt-5 flex justify-end gap-2 border-t border-border-subtle pt-4">
            <button type="button" @click="cancelDialog?.close()" :class="secondaryButton">Volver</button>
            <button type="submit" :class="dangerButton">{{ cancelTarget.button }}</button>
          </div>
        </form>
      </div>
    </dialog>

    <LocalityCreateModal
      :open="localityModalOpen"
      :initial-name="localityModalName"
      :create-url="data.links?.localities ?? ''"
      :provinces-url="data.links?.provinces ?? ''"
      :csrf="csrf"
      @close="closeLocalityModal"
      @created="applyCreatedLocality"
    />

    <TripConceptCreateModal
      :open="conceptModalOpen"
      :initial-name="conceptModalName"
      :create-url="data.links?.concept ?? ''"
      :csrf="csrf"
      :default-category="conceptModalDefaults.category"
      :default-unit="conceptModalDefaults.unit"
      :restrict-daily-earning="conceptModalKind === 'logbook'"
      :currencies="currencies"
      @close="closeConceptModal"
      @created="applyCreatedConcept"
    />
    <TripExpenseCategoryCreateModal
      :open="categoryModalOpen"
      :initial-name="categoryModalName"
      :create-url="data.links?.category ?? ''"
      :csrf="csrf"
      @close="closeCategoryModal"
      @created="applyCreatedCategory"
    />

    <TripSettlementPaymentModal
      v-if="settlementDialog"
      :mode="settlementDialog"
      :data="data"
      :csrf="csrf"
      :settlement="settlement"
      :payment="settlementPayment"
      @close="settlementDialog = null"
    />
  </div>
</template>
