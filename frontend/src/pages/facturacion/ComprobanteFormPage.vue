<script setup>
/**
 * Emisión de un comprobante de venta (H3a).
 *
 * El cliente se elige con autocomplete, la alícuota sale del catálogo de la
 * empresa y los netos se calculan en vivo con la misma regla del dominio. El
 * backend vuelve a validar todo y es la autoridad: un rechazo o un pendiente
 * de ARCA se muestran en la ficha, no como error de pantalla.
 */
import { computed, reactive, ref, watch } from 'vue'
import PageHeading from '../operations/components/PageHeading.vue'
import PanelCard from '../operations/components/PanelCard.vue'
import AutocompleteSelect from '../operations/components/AutocompleteSelect.vue'
import { fieldClass, primaryButton, secondaryButton } from '../operations/helpers.js'
import { calculateTotals, formatCents, lineImporteCents, multiplyPriceByRate, parseScaled } from './netos.js'
import RichTextEditor from './components/RichTextEditor.vue'
import { RICHTEXT_MAX, richTextLength, richTextToPlain } from './richText.js'

const props = defineProps({ data: { type: Object, required: true } })

const links = computed(() => props.data.links ?? {})
const csrf = computed(() => props.data.csrf ?? {})
const tipos = computed(() => props.data.tipos ?? [])
const conceptos = computed(() => props.data.conceptos ?? [])
const monedas = computed(() => props.data.monedas ?? [])
const alicuotas = computed(() => props.data.alicuotas ?? [])
const old = props.data.old ?? {}
// Prellenado cuando la emisión viene de un viaje (H3c). El operador puede
// modificar todo; los ids de viaje y tramos viajan ocultos y el servidor los
// revalida.
const prefill = props.data.prefill ?? null
const prefilled = Boolean(prefill && prefill.viaje_id && (prefill.tramos ?? []).length > 0)

const currencyLabel = (currency) => ({ PES: 'ARS', DOL: 'USD', EUR: 'EUR' }[currency] ?? currency ?? 'ARS')

const recommendedAlicuotaId = (tipo) => {
  const codigo = Number(tipo) === 11 ? 3 : 5
  const match = alicuotas.value.find((alicuota) => Number(alicuota.codigo_arca) === codigo)
    ?? alicuotas.value[0]

  return match ? match.id : ''
}

const alicuotaInfo = (id) => alicuotas.value.find((alicuota) => String(alicuota.id) === String(id)) ?? null
const alicuotaLabel = (alicuota) => alicuota
  ? `${alicuota.nombre} · ${Number(alicuota.porcentaje).toLocaleString('es-AR', { maximumFractionDigits: 3 })} %`
  : 'Elegí una alícuota'

const emptyLine = () => ({
  descripcion: '',
  cantidad: '',
  precioUnitario: '',
  alicuotaIvaId: recommendedAlicuotaId(props.data.defaultTipo ?? 11),
  umed: '',
  codigoExportacion: '',
  bonificacion: '',
})

const firstDayOfMonth = (value) => {
  const raw = String(value ?? '').slice(0, 10)
  if (raw.length !== 10) return ''

  return `${raw.slice(0, 7)}-01`
}

const fechaInicial = old.fecha || prefill?.fecha || props.data.today || new Date().toISOString().slice(0, 10)
const servicioDesdeInicial = old.fecha_servicio_desde || prefill?.fecha_servicio_desde || ''
const servicioHastaInicial = old.fecha_servicio_hasta || prefill?.fecha_servicio_hasta || ''
const vencimientoInicial = old.fecha_vencimiento_pago || prefill?.fecha_vencimiento_pago || ''

// Moneda y cotización iniciales: tras un error de validación (`old`) se
// conservan tal cual vinieron, incluso la cotización vacía en moneda
// extranjera; sin reenvío, el prellenado manda y en pesos la cotización es
// 1.0000, pero en moneda extranjera el campo arranca vacío para que el
// operador ingrese el tipo de cambio real.
const tipoInicial = Number(old.tipo_comprobante || prefill?.tipo_comprobante || props.data.defaultTipo || 11)
const hayReenvioMoneda = String(old.moneda ?? '') !== ''
// La Factura E (tipo 19) se emite siempre en dólares.
const monedaInicial = tipoInicial === 19 ? 'DOL' : (hayReenvioMoneda ? old.moneda : (prefill?.moneda || 'PES'))
const cotizacionInicial = hayReenvioMoneda
  ? String(old.cotizacion ?? '')
  : (prefill?.cotizacion || (monedaInicial === 'PES' ? '1.0000' : ''))
const oldExportacion = old.exportacion ?? {}

const form = reactive({
  clienteId: old.cliente_id || prefill?.cliente_id || '',
  clienteNombre: old.cliente_nombre || prefill?.cliente_nombre || '',
  clienteDocumento: old.cliente_documento || prefill?.cliente_documento || '',
  puedeFacturar: prefilled ? true : null,
  puedeFacturarExportacion: null,
  paisExportacionCodigo: '',
  paisExportacionNombre: '',
  domicilioExportacion: '',
  direccion: '',
  cuitPaisCliente: '',
  idImpositivoExtranjero: '',
  identificacionFiscal: old.cliente_documento || prefill?.cliente_documento || '',
  tipoComprobante: tipoInicial,
  puntoVenta: String(old.punto_venta || prefill?.punto_venta || props.data.defaultPuntoVenta || 1),
  concepto: Number(old.concepto || prefill?.concepto || 1),
  fecha: fechaInicial,
  moneda: monedaInicial,
  cotizacion: cotizacionInicial,
  observaciones: old.observaciones ?? '',
  referenciaExterna: old.referencia_externa || props.data.referenciaExterna || '',
  // Fechas de servicio (ARCA 10049). Con concepto 2 o 3 son obligatorias.
  fechaServicioDesde: servicioDesdeInicial || firstDayOfMonth(fechaInicial),
  fechaServicioHasta: servicioHastaInicial || fechaInicial,
  fechaVencimientoPago: vencimientoInicial || fechaInicial,
})

// Solo se pisan las fechas que el operador no editó. Las que vienen del
// prellenado de un viaje se consideran elegidas y se respetan.
const fechasEditadas = reactive({
  desde: Boolean(servicioDesdeInicial),
  hasta: Boolean(servicioHastaInicial),
  vencimiento: Boolean(vencimientoInicial),
})

const facturaServicio = computed(() => form.concepto === 2 || form.concepto === 3)
const currencyName = computed(() => ({ PES: 'pesos', DOL: 'dólares', EUR: 'euros' }[form.moneda] ?? 'pesos'))
const esExportacion = computed(() => Number(form.tipoComprobante) === 19)

const exportacion = reactive({
  tipoExpo: String(oldExportacion.tipo_expo ?? ''),
  formaPago: String(oldExportacion.forma_pago ?? ''),
  incoterms: String(oldExportacion.incoterms ?? ''),
  incotermsDs: String(oldExportacion.incoterms_ds ?? ''),
  idiomaCbte: String(oldExportacion.idioma_cbte || '1'),
  fechaPago: String(oldExportacion.tipo_expo ?? '') === '1' ? '' : String(oldExportacion.fecha_pago ?? ''),
  permisoExistente: String(oldExportacion.permiso_existente || 'N'),
})

const exportParams = ref(null)
const exportLoading = ref(false)
const exportError = ref('')
const exportParamsRequested = ref(false)
const cotizacionEditada = ref(false)
const habiaOldCotizacion = String(old.cotizacion ?? '').trim() !== ''

const unidadesExportacion = computed(() => exportParams.value?.units ?? [])
const incotermsExportacion = computed(() => exportParams.value?.incoterms ?? [])
const monedaDolLabel = computed(() => monedas.value.find((moneda) => moneda.value === 'DOL')?.label ?? 'Dólares')
const maestrosClientesUrl = computed(() => links.value.clientesMaestros
  ? `${links.value.clientesMaestros}#clientes`
  : '/mantenimiento/viajes/maestros#clientes')

const marcarCotizacionEditada = () => {
  cotizacionEditada.value = true
}

const aplicarDolQuotation = () => {
  if (!esExportacion.value) return
  const cotizacionDol = String(exportParams.value?.dol_quotation ?? '').trim()
  if (cotizacionDol === '') return

  const vacia = String(form.cotizacion ?? '').trim() === ''
  const puedeReemplazar = !cotizacionEditada.value && !habiaOldCotizacion
  if (vacia || puedeReemplazar) form.cotizacion = cotizacionDol
}

const cargarParametrosExportacion = async () => {
  if (exportLoading.value) return
  const url = links.value.exportParameters
  if (!url) {
    exportError.value = 'No está disponible la consulta de parámetros de exportación. Podés escribir la cotización a mano.'

    return
  }

  exportLoading.value = true
  exportError.value = ''
  exportParamsRequested.value = true

  try {
    const response = await fetch(url, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    let payload = null
    try {
      payload = await response.json()
    } catch {
      payload = null
    }
    if (!response.ok) {
      throw new Error(payload?.message || 'No se pudieron obtener los parámetros de exportación.')
    }
    exportParams.value = {
      countries: Array.isArray(payload?.countries) ? payload.countries : [],
      units: Array.isArray(payload?.units) ? payload.units : [],
      incoterms: Array.isArray(payload?.incoterms) ? payload.incoterms : [],
      languages: Array.isArray(payload?.languages) ? payload.languages : [],
      dol_quotation: String(payload?.dol_quotation ?? ''),
    }
    aplicarDolQuotation()
  } catch (error) {
    exportError.value = error?.message
      || 'No se pudieron obtener los parámetros de exportación. Podés escribir la cotización a mano.'
  } finally {
    exportLoading.value = false
  }
}

const pedirParametrosExportacionSiFalta = () => {
  if (exportParamsRequested.value || exportLoading.value) return
  cargarParametrosExportacion()
}

const onIncotermChange = () => {
  if (!exportacion.incoterms) {
    exportacion.incotermsDs = ''
    return
  }
  const incoterm = incotermsExportacion.value.find((item) => String(item.codigo) === String(exportacion.incoterms))
  if (incoterm) exportacion.incotermsDs = String(incoterm.descripcion ?? '').slice(0, 20)
}

const onTipoExpoChange = () => {
  if (String(exportacion.tipoExpo) === '1') {
    exportacion.fechaPago = ''
    exportacion.permisoExistente = 'N'
  } else {
    exportacion.permisoExistente = ''
  }
}

const onFechaComprobante = () => {
  if (!fechasEditadas.desde) form.fechaServicioDesde = firstDayOfMonth(form.fecha)
  if (!fechasEditadas.hasta) form.fechaServicioHasta = form.fecha
  if (!fechasEditadas.vencimiento) form.fechaVencimientoPago = form.fecha
}

const marcarFechaEditada = (campo) => {
  fechasEditadas[campo] = true
}

const viajeId = computed(() => String(old.viaje || prefill?.viaje_id || ''))
const tramoIds = computed(() => {
  const desdeOld = Array.isArray(old.tramos) ? old.tramos.filter((id) => String(id ?? '') !== '') : []
  const ids = desdeOld.length > 0 ? desdeOld : (prefill?.tramos ?? [])

  return ids.map((id) => String(id))
})
const facturandoViaje = computed(() => viajeId.value !== '' && tramoIds.value.length > 0)

const oldLines = Array.isArray(old.renglones) && old.renglones.length > 0 ? old.renglones : null
const prefillLines = Array.isArray(prefill?.renglones) && prefill.renglones.length > 0 ? prefill.renglones : null
const lines = ref(oldLines
  ? oldLines.map((line) => ({
      descripcion: line.descripcion ?? '',
      cantidad: line.cantidad ?? '',
      precioUnitario: line.precio_unitario ?? '',
      alicuotaIvaId: line.alicuota_iva_id ?? recommendedAlicuotaId(form.tipoComprobante),
      umed: line.umed === null || line.umed === undefined ? '' : String(line.umed),
      codigoExportacion: line.codigo_exportacion ?? '',
      bonificacion: line.bonificacion ?? '',
    }))
  : prefillLines
    ? prefillLines.map((line) => ({
        descripcion: line.descripcion ?? '',
        cantidad: line.cantidad ?? '1',
        precioUnitario: line.precio_unitario ?? '',
        alicuotaIvaId: line.alicuota_iva_id ?? recommendedAlicuotaId(form.tipoComprobante),
        umed: line.umed === null || line.umed === undefined ? '' : String(line.umed),
        codigoExportacion: line.codigo_exportacion ?? '',
        bonificacion: line.bonificacion ?? '',
      }))
    : [emptyLine()])

const originalPrefillPrices = prefillLines
  ? prefillLines.map((line) => line.precio_unitario ?? '')
  : []

const validRate = (value) => {
  const parsed = parseScaled(value, 4)

  return parsed !== null && parsed > 0n
}

// Cambio de moneda. Primero, en un formulario prellenado desde viaje en
// moneda extranjera, los precios se convierten con la cotización vigente
// (BigInt, half-up a 4 decimales) o se restauran al volver a la moneda
// prellenada; el camino de `old` tras un error no convierte. Después se
// ajusta el tipo de cambio: en pesos queda 1.0000; en moneda extranjera, si
// el campo está vacío o quedó en 1.0000, se vacía para exigir una tasa real
// (salvo que sea la cotización real del prellenado, que se conserva).
const onMonedaChange = (event) => {
  const next = String(event.target.value ?? '')

  if (prefilled && prefillLines && !oldLines) {
    const prefillCurrency = prefill?.moneda ?? ''

    if ((prefillCurrency === 'DOL' || prefillCurrency === 'EUR')) {
      if (next === 'PES') {
        const rate = validRate(form.cotizacion) ? form.cotizacion : (prefill?.cotizacion ?? '')
        lines.value.forEach((line) => {
          const converted = multiplyPriceByRate(line.precioUnitario, rate)
          if (converted !== null) line.precioUnitario = converted
        })
      } else if (next === prefillCurrency) {
        lines.value.forEach((line, index) => {
          if (index < originalPrefillPrices.length) {
            line.precioUnitario = originalPrefillPrices[index]
          }
        })
      }
    }
  }

  if (next === 'PES') {
    form.cotizacion = '1.0000'
    return
  }

  if (next !== '') {
    const parsed = parseScaled(form.cotizacion, 4)
    if (String(form.cotizacion ?? '').trim() === '' || parsed === 10000n) {
      const prefillRate = parseScaled(prefill?.cotizacion, 4)
      const conservarPrefill = next === (prefill?.moneda ?? '')
        && prefillRate !== null
        && prefillRate > 0n
        && prefillRate !== 10000n

      form.cotizacion = conservarPrefill ? String(prefill.cotizacion) : ''
    }
  }
}

const initialOptions = computed(() => {
  if (!form.clienteId) return []

  return [{
    value: form.clienteId,
    label: form.clienteNombre || `Cliente ${form.clienteId}`,
    hint: form.clienteDocumento || '',
  }]
})

const toClienteOption = (cliente) => ({
  value: cliente.id,
  label: cliente.nombre,
  hint: [
    cliente.documento
      ? `${cliente.tipo_documento_label ?? 'Documento'} ${cliente.documento}`
      : 'Sin documento fiscal',
    cliente.puede_facturar ? '' : 'Faltan datos fiscales para facturar',
  ].filter(Boolean).join(' · '),
  puedeFacturar: Boolean(cliente.puede_facturar),
  puedeFacturarExportacion: Boolean(cliente.puede_facturar_exportacion),
  documento: cliente.documento ?? '',
  tipoDocumento: cliente.tipo_documento_label ?? '',
  condicionIva: cliente.condicion_iva_label ?? '',
  paisExportacionCodigo: cliente.pais_exportacion_codigo ?? '',
  paisExportacionNombre: cliente.pais_exportacion_nombre ?? '',
  domicilioExportacion: cliente.domicilio_exportacion ?? '',
  direccion: cliente.direccion ?? '',
  cuitPaisCliente: cliente.cuit_pais_cliente ?? '',
  idImpositivoExtranjero: cliente.id_impositivo_extranjero ?? '',
  identificacionFiscal: cliente.documento ?? '',
})

const onCliente = (option) => {
  if (!option) {
    onClienteClear()

    return
  }

  form.clienteId = option.value
  form.clienteNombre = option.label ?? ''
  form.clienteDocumento = option.documento ?? option.hint ?? ''
  form.puedeFacturar = option.puedeFacturar ?? null
  form.puedeFacturarExportacion = option.puedeFacturarExportacion ?? null
  form.paisExportacionCodigo = option.paisExportacionCodigo ?? ''
  form.paisExportacionNombre = option.paisExportacionNombre ?? ''
  form.domicilioExportacion = option.domicilioExportacion ?? ''
  form.direccion = option.direccion ?? ''
  form.cuitPaisCliente = option.cuitPaisCliente ?? ''
  form.idImpositivoExtranjero = option.idImpositivoExtranjero ?? ''
  form.identificacionFiscal = option.identificacionFiscal ?? option.documento ?? ''
}

const onClienteClear = () => {
  form.clienteId = ''
  form.clienteNombre = ''
  form.clienteDocumento = ''
  form.puedeFacturar = null
  form.puedeFacturarExportacion = null
  form.paisExportacionCodigo = ''
  form.paisExportacionNombre = ''
  form.domicilioExportacion = ''
  form.direccion = ''
  form.cuitPaisCliente = ''
  form.idImpositivoExtranjero = ''
  form.identificacionFiscal = ''
}

const onTipoChange = (event) => {
  const previousTipo = form.tipoComprobante
  const nextTipo = Number(event.target.value)
  const previousId = recommendedAlicuotaId(previousTipo)
  const nextId = recommendedAlicuotaId(nextTipo)
  form.tipoComprobante = nextTipo

  if (nextTipo === 19) {
    const previousMoneda = form.moneda
    form.moneda = 'DOL'
    if (previousMoneda === 'PES' && !cotizacionEditada.value && !habiaOldCotizacion) {
      form.cotizacion = ''
    }
    pedirParametrosExportacionSiFalta()
    aplicarDolQuotation()
  }

  // Solo se cambia la alícuota sugerida de la fila que todavía no fue
  // personalizada: si el operador eligió otra, se respeta.
  lines.value.forEach((line) => {
    if (String(line.alicuotaIvaId) === String(previousId)) line.alicuotaIvaId = nextId
  })
}

const addLine = () => lines.value.push(emptyLine())
const removeLine = (index) => {
  if (lines.value.length === 1) return
  lines.value.splice(index, 1)
}

const lineAlicuotaPorcentaje = (line) => esExportacion.value
  ? '0.000'
  : (alicuotaInfo(line.alicuotaIvaId)?.porcentaje ?? '')

const totals = computed(() => calculateTotals(lines.value.map((line) => ({
  ...line,
  alicuotaIvaId: esExportacion.value ? null : line.alicuotaIvaId,
  alicuotaPorcentaje: lineAlicuotaPorcentaje(line),
}))))

const money = (cents) => formatCents(cents, currencyLabel(form.moneda))
const lineImporte = (line) => formatCents(lineImporteCents({
  ...line,
  alicuotaPorcentaje: lineAlicuotaPorcentaje(line),
}), currencyLabel(form.moneda))

const fleteTramosCents = computed(() => {
  if (!prefilled || !prefill?.netos_por_moneda) return null

  const flete = prefill.netos_por_moneda[form.moneda]
  if (flete === undefined || flete === null || String(flete).trim() === '') return null

  return parseScaled(flete, 2)
})

const diferenciaFlete = computed(() => {
  const flete = fleteTramosCents.value
  if (!prefilled || flete === null) return null

  const neto = totals.value.neto
  const diferencia = neto >= flete ? neto - flete : flete - neto
  if (diferencia <= BigInt(tramoIds.value.length)) return null

  return { flete, neto }
})

const confirmacionClave = computed(() => {
  const diferencia = diferenciaFlete.value
  if (!diferencia) return ''

  return `${form.moneda}:${diferencia.neto}:${diferencia.flete}`
})

const confirmoDiferencia = ref(
  String(old.confirma_diferencia ?? '') === '1' && confirmacionClave.value !== '',
)

watch(confirmacionClave, () => {
  confirmoDiferencia.value = false
})

const confirmacionPendiente = computed(() => diferenciaFlete.value !== null && !confirmoDiferencia.value)

const sinAlicuotas = computed(() => !esExportacion.value && alicuotas.value.length === 0)
const clienteBloqueado = computed(() => esExportacion.value
  ? form.puedeFacturarExportacion === false
  : form.puedeFacturar === false)
const cotizacionValida = computed(() => {
  if (form.moneda === 'PES') return true

  const parsed = parseScaled(form.cotizacion, 4)

  return parsed !== null && parsed > 0n && parsed !== 10000n
})
const observacionesValidas = computed(() => richTextLength(form.observaciones ?? '') <= RICHTEXT_MAX)

const descripcionLineaValida = (line) => richTextToPlain(line.descripcion ?? '').trim() !== ''
  && richTextLength(line.descripcion ?? '') <= RICHTEXT_MAX
const cantidadLineaValida = (line) => {
  const cantidad = parseScaled(line.cantidad, 4)

  return cantidad !== null && cantidad >= 0n
}
const precioLineaValido = (line) => {
  const precio = parseScaled(line.precioUnitario, 4)

  return precio !== null && precio >= 0n
}
const umedValido = (value) => {
  const umed = parseScaled(value, 0)

  return umed !== null && umed > 0n
}
const bonificacionValida = (value) => {
  const raw = String(value ?? '').trim()
  if (raw === '') return true
  const centavos = parseScaled(raw, 2)

  return centavos !== null && centavos >= 0n
}
const lineasValidas = computed(() => lines.value.length > 0 && lines.value.every((line) => {
  if (esExportacion.value) {
    return descripcionLineaValida(line)
      && cantidadLineaValida(line)
      && precioLineaValido(line)
      && umedValido(line.umed)
      && bonificacionValida(line.bonificacion)
  }

  return descripcionLineaValida(line)
    && line.alicuotaIvaId !== '' && line.alicuotaIvaId !== null
    && cantidadLineaValida(line)
    && precioLineaValido(line)
}))

const exportTipoValido = computed(() => ['1', '2', '4'].includes(String(exportacion.tipoExpo)))
const exportFormaPagoValida = computed(() => {
  const forma = String(exportacion.formaPago ?? '').trim()

  return forma !== '' && forma.length <= 50
})
const exportIncotermsRequerido = computed(() => String(exportacion.tipoExpo) === '1'
  && String(exportacion.incoterms ?? '').trim() === '')
const exportIncotermsValido = computed(() => String(exportacion.incoterms ?? '').trim().length <= 3
  && String(exportacion.incotermsDs ?? '').trim().length <= 20)
const exportIdiomaValido = computed(() => ['1', '2', '3'].includes(String(exportacion.idiomaCbte ?? '')))
const exportFechaPagoValida = computed(() => {
  const tipo = String(exportacion.tipoExpo)
  if (tipo !== '2' && tipo !== '4') return true
  const fecha = String(exportacion.fechaPago ?? '').trim()
  if (!/^\d{4}-\d{2}-\d{2}$/.test(fecha)) return false

  return !form.fecha || fecha >= form.fecha
})
const exportacionValida = computed(() => !esExportacion.value || (
  exportTipoValido.value
  && exportFormaPagoValida.value
  && !exportIncotermsRequerido.value
  && exportIncotermsValido.value
  && exportIdiomaValido.value
  && exportFechaPagoValida.value
))

const receptorExportacion = computed(() => ({
  pais: form.paisExportacionNombre || '',
  codigo: form.paisExportacionCodigo || '',
  domicilio: form.domicilioExportacion || form.direccion || '',
  cuitPais: form.cuitPaisCliente || '',
  idImpositivo: form.idImpositivoExtranjero || form.identificacionFiscal || '',
}))
const receptorPaisTexto = computed(() => {
  const partes = []
  if (receptorExportacion.value.pais) partes.push(receptorExportacion.value.pais)
  if (receptorExportacion.value.codigo) partes.push(`código ${receptorExportacion.value.codigo}`)

  return partes.length ? partes.join(' · ') : 'Sin informar'
})
const receptorIdentificadorTexto = computed(() => {
  const partes = []
  if (receptorExportacion.value.cuitPais) partes.push(`CUIT país ${receptorExportacion.value.cuitPais}`)
  if (receptorExportacion.value.idImpositivo) partes.push(`ID impositivo ${receptorExportacion.value.idImpositivo}`)

  return partes.length ? partes.join(' · ') : 'Sin informar'
})

const canSubmit = computed(() => Boolean(form.clienteId)
  && lineasValidas.value
  && cotizacionValida.value
  && observacionesValidas.value
  && !sinAlicuotas.value
  && !clienteBloqueado.value
  && exportacionValida.value
  && !confirmacionPendiente.value)

if (tipoInicial === 19) pedirParametrosExportacionSiFalta()
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Facturación"
      title="Emitir comprobante"
      description="Elegí el cliente, cargá los renglones y revisá los netos antes de autorizar contra ARCA. La referencia de envío evita duplicados si el portal no responde."
      :back="data.back ?? { href: links.list ?? '/mantenimiento/facturacion', label: 'Volver a comprobantes' }"
    />

    <p v-if="facturandoViaje && prefill" class="mb-4 rounded-xl border border-info/30 bg-info-subtle px-4 py-3 text-sm text-info-strong" data-testid="factura-viaje-prefill">
      Estás facturando {{ tramoIds.length }} {{ tramoIds.length === 1 ? 'tramo' : 'tramos' }} del viaje
      <strong>#{{ prefill?.viaje_numero ?? '' }}</strong>. Los importes son netos en {{ currencyName }}; revisá el tipo de comprobante y el IVA antes de autorizar.
      <a :href="data.back?.href ?? `${links.trips ?? '/viajes/operativos/'}${viajeId}`" class="font-semibold underline">{{ data.back?.label ?? 'Volver al viaje' }}</a>
    </p>

    <form method="post" :action="links.store ?? links.list" data-testid="comprobante-form">
      <input type="hidden" :name="csrf.name" :value="csrf.hash" />
      <input type="hidden" name="referencia_externa" :value="form.referenciaExterna" />
      <input type="hidden" name="cliente_nombre" :value="form.clienteNombre" />
      <input type="hidden" name="cliente_documento" :value="form.clienteDocumento" />
      <template v-if="facturandoViaje">
        <input type="hidden" name="viaje" :value="viajeId" />
        <input v-for="tramoId in tramoIds" :key="tramoId" type="hidden" name="tramos[]" :value="tramoId" />
      </template>

      <PanelCard title="Datos del comprobante">
        <div class="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_repeat(3,minmax(0,1fr))]">
          <label class="block lg:col-span-2">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Cliente</span>
            <AutocompleteSelect
              v-model="form.clienteId"
              name="cliente_id"
              :search-url="links.clientsSearch ?? ''"
              results-key="clientes"
              :to-option="toClienteOption"
              :options="initialOptions"
              placeholder="Buscá por nombre o documento"
              empty-label="No hay clientes con ese nombre o documento"
              searching-label="Buscando clientes…"
              search-error-message="No se pudo buscar el cliente"
              required
              data-testid="comprobante-cliente"
              @select="onCliente"
              @clear="onClienteClear"
            />
            <span class="mt-1.5 block text-xs text-ink-muted">Escribí al menos dos letras. Se muestran nombre y documento.</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Tipo de comprobante</span>
            <select :value="form.tipoComprobante" name="tipo_comprobante" :class="fieldClass" required data-testid="comprobante-tipo" @change="onTipoChange">
              <option v-for="tipo in tipos" :key="tipo.value" :value="tipo.value">{{ tipo.label }}</option>
            </select>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Punto de venta</span>
            <input v-model="form.puntoVenta" type="number" name="punto_venta" min="1" max="9999" step="1" required :class="fieldClass" />
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Concepto</span>
            <select v-model.number="form.concepto" name="concepto" :class="fieldClass" required>
              <option v-for="concepto in conceptos" :key="concepto.value" :value="concepto.value">{{ concepto.label }}</option>
            </select>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha</span>
            <input v-model="form.fecha" type="date" name="fecha" :max="data.today" required :class="fieldClass" data-testid="comprobante-fecha" @change="onFechaComprobante" />
          </label>

          <template v-if="facturaServicio">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-ink-muted">Servicio desde</span>
              <input
                v-model="form.fechaServicioDesde"
                type="date"
                name="fecha_servicio_desde"
                :max="form.fechaServicioHasta || undefined"
                required
                :class="fieldClass"
                data-testid="comprobante-servicio-desde"
                @input="marcarFechaEditada('desde')"
              />
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-ink-muted">Servicio hasta</span>
              <input
                v-model="form.fechaServicioHasta"
                type="date"
                name="fecha_servicio_hasta"
                :min="form.fechaServicioDesde || undefined"
                required
                :class="fieldClass"
                data-testid="comprobante-servicio-hasta"
                @input="marcarFechaEditada('hasta')"
              />
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-ink-muted">Vencimiento del pago</span>
              <input
                v-model="form.fechaVencimientoPago"
                type="date"
                name="fecha_vencimiento_pago"
                :min="form.fecha || undefined"
                required
                :class="fieldClass"
                data-testid="comprobante-vencimiento-pago"
                @input="marcarFechaEditada('vencimiento')"
              />
            </label>
          </template>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Moneda</span>
            <select v-model="form.moneda" name="moneda" :class="fieldClass" required @change="onMonedaChange">
              <template v-if="esExportacion">
                <option value="DOL">{{ monedaDolLabel }}</option>
              </template>
              <template v-else>
                <option v-for="moneda in monedas" :key="moneda.value" :value="moneda.value">{{ moneda.label }}</option>
              </template>
            </select>
            <span v-if="esExportacion" class="mt-1.5 block text-xs text-ink-muted">La Factura E se emite en dólares.</span>
          </label>

          <label v-if="form.moneda !== 'PES'" class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Tipo de cambio</span>
            <input v-model="form.cotizacion" type="text" inputmode="decimal" name="cotizacion" required placeholder="Ej. 1180,50" :class="fieldClass" data-testid="comprobante-cotizacion" @input="marcarCotizacionEditada" />
            <span class="mt-1.5 block text-xs text-ink-muted">Cotización en pesos de la moneda extranjera. Obligatoria cuando la moneda no es pesos.</span>
            <span v-if="!cotizacionValida" class="mt-1.5 block text-xs font-semibold text-danger-strong" data-testid="cotizacion-invalida">Ingresá el tipo de cambio real del comprobante para continuar.</span>
          </label>
          <input v-else type="hidden" name="cotizacion" value="1.0000" />
        </div>

        <p class="mt-3 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-xs text-info-strong">
          Referencia de envío: <span class="font-mono font-semibold">{{ form.referenciaExterna }}</span>.
          Si el portal no responde, se reutiliza al reintentar para no duplicar el comprobante.
        </p>

        <p v-if="clienteBloqueado && esExportacion" class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-semibold text-warning-foreground" data-testid="cliente-exportacion-bloqueado">
          Este cliente no está habilitado para Factura E: necesita condición de IVA «Cliente del Exterior» y datos de exportación completos (país destino, domicilio e identificador fiscal).
          <a :href="maestrosClientesUrl" class="font-semibold underline" data-testid="cliente-exportacion-maestros-link">Completar en Maestros de Viajes</a>.
        </p>
        <p v-if="clienteBloqueado && !esExportacion" class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-semibold text-warning-foreground" data-testid="cliente-bloqueado">
          Este cliente no tiene tipo de documento o condición de IVA. Completá sus datos fiscales antes de facturar: no se envió nada al portal.
        </p>
        <p v-if="sinAlicuotas" class="mt-3 rounded-lg border border-danger/30 bg-danger-subtle px-3 py-2 text-sm font-semibold text-danger-strong" data-testid="sin-alicuotas">
          La empresa no tiene alícuotas de IVA activas en el catálogo. Cargalas antes de emitir.
        </p>
      </PanelCard>

      <PanelCard v-if="esExportacion" title="Exportación" class="mt-4" data-testid="exportacion-panel">
        <div v-if="exportLoading" class="rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-sm text-info-strong" data-testid="exportacion-cargando">
          Cargando parámetros de exportación…
        </div>
        <div v-if="exportError" class="rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm text-warning-foreground" data-testid="exportacion-error">
          <p class="font-semibold">{{ exportError }}</p>
          <p class="mt-1 text-xs">Podés escribir la cotización a mano y continuar.</p>
          <button type="button" :class="secondaryButton" class="mt-2" data-testid="exportacion-reintentar" @click="cargarParametrosExportacion">
            Reintentar
          </button>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Tipo de exportación</span>
            <select v-model="exportacion.tipoExpo" name="exportacion[tipo_expo]" :class="fieldClass" required data-testid="exportacion-tipo-expo" @change="onTipoExpoChange">
              <option value="" disabled>Elegí una opción</option>
              <option value="1">Bienes</option>
              <option value="2">Servicios</option>
              <option value="4">Otros</option>
            </select>
            <span v-if="!exportTipoValido" class="mt-1.5 block text-xs font-semibold text-danger-strong" data-testid="exportacion-tipo-expo-error">Elegí el tipo de exportación.</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Forma de pago</span>
            <input v-model="exportacion.formaPago" type="text" name="exportacion[forma_pago]" maxlength="50" required placeholder="Ej. Transferencia bancaria" :class="fieldClass" data-testid="exportacion-forma-pago" />
            <span v-if="!exportFormaPagoValida" class="mt-1.5 block text-xs font-semibold text-danger-strong" data-testid="exportacion-forma-pago-error">Indicá la forma de pago (hasta 50 caracteres).</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Incoterm</span>
            <select v-model="exportacion.incoterms" name="exportacion[incoterms]" :class="fieldClass" :required="String(exportacion.tipoExpo) === '1'" data-testid="exportacion-incoterms" @change="onIncotermChange">
              <option value="">Sin incoterm</option>
              <option v-for="incoterm in incotermsExportacion" :key="incoterm.codigo" :value="incoterm.codigo">{{ incoterm.descripcion }}</option>
            </select>
            <span v-if="exportIncotermsRequerido" class="mt-1.5 block text-xs font-semibold text-danger-strong" data-testid="exportacion-incoterms-error">La exportación de bienes necesita el incoterm.</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Descripción del incoterm</span>
            <input v-model="exportacion.incotermsDs" type="text" name="exportacion[incoterms_ds]" maxlength="20" :class="fieldClass" data-testid="exportacion-incoterms-ds" />
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Idioma del comprobante</span>
            <select v-model="exportacion.idiomaCbte" name="exportacion[idioma_cbte]" :class="fieldClass" required data-testid="exportacion-idioma">
              <option value="1">Español</option>
              <option value="2">Inglés</option>
              <option value="3">Portugués</option>
            </select>
          </label>

          <label v-if="String(exportacion.tipoExpo) === '2' || String(exportacion.tipoExpo) === '4'" class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Fecha de pago</span>
            <input v-model="exportacion.fechaPago" type="date" name="exportacion[fecha_pago]" :min="form.fecha || undefined" required :class="fieldClass" data-testid="exportacion-fecha-pago" />
            <span v-if="!exportFechaPagoValida" class="mt-1.5 block text-xs font-semibold text-danger-strong" data-testid="exportacion-fecha-pago-error">Indicá la fecha de pago (no puede ser anterior a la fecha del comprobante).</span>
          </label>

          <label v-if="String(exportacion.tipoExpo) === '1'" class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Permiso de exportación</span>
            <select v-model="exportacion.permisoExistente" name="exportacion[permiso_existente]" :class="fieldClass" data-testid="exportacion-permiso">
              <option value="N">No (N)</option>
            </select>
          </label>
        </div>

        <div v-if="form.clienteId" class="mt-4 rounded-xl border border-border-subtle bg-surface-muted p-3" data-testid="exportacion-receptor">
          <p class="text-xs font-semibold text-ink-muted">Receptor del exterior</p>
          <dl class="mt-2 grid gap-2 text-sm sm:grid-cols-2">
            <div>
              <dt class="text-xs text-ink-muted">País destino</dt>
              <dd class="font-medium text-ink" data-testid="exportacion-receptor-pais">{{ receptorPaisTexto }}</dd>
            </div>
            <div>
              <dt class="text-xs text-ink-muted">Domicilio</dt>
              <dd class="font-medium text-ink" data-testid="exportacion-receptor-domicilio">{{ receptorExportacion.domicilio || 'Sin informar' }}</dd>
            </div>
            <div class="sm:col-span-2">
              <dt class="text-xs text-ink-muted">Identificador fiscal</dt>
              <dd class="font-medium text-ink" data-testid="exportacion-receptor-identificador">{{ receptorIdentificadorTexto }}</dd>
            </div>
          </dl>
          <p class="mt-2 text-xs text-ink-muted">Estos datos se leen del padrón del cliente; no se editan desde la factura.</p>
        </div>
      </PanelCard>

      <div class="mt-4 grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_22rem]">
        <div class="space-y-4">
        <PanelCard title="Renglones" :count="lines.length">
          <template #header-actions>
            <button type="button" :class="secondaryButton" data-testid="agregar-renglon" @click="addLine">Agregar renglón</button>
          </template>

          <div class="space-y-4">
            <article v-for="(line, index) in lines" :key="index" class="rounded-xl border border-border-subtle p-3" :data-testid="`renglon-${index}`">
              <div class="flex items-start justify-between gap-3">
                <p class="text-sm font-semibold text-ink">Renglón {{ index + 1 }}</p>
                <button v-if="lines.length > 1" type="button" class="text-xs font-semibold text-danger-strong hover:underline" @click="removeLine(index)">Quitar</button>
              </div>
              <div class="mt-2 grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.2fr)]">
                <div class="block lg:col-span-4">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Descripción</span>
                  <RichTextEditor
                    v-model="line.descripcion"
                    :name="`renglones[${index}][descripcion]`"
                    :id="`renglon-${index}-descripcion`"
                    :test-id="`renglon-${index}-descripcion`"
                    placeholder="Describí el servicio o el producto"
                    aria-label="Descripción del renglón"
                  />
                  <span class="mt-1.5 block text-xs text-ink-muted">Podés escribir varias líneas. Usá negrita, cursiva, subrayado o tamaño de letra.</span>
                  <span v-if="esExportacion && !descripcionLineaValida(line)" class="mt-1.5 block text-xs font-semibold text-danger-strong" :data-testid="`renglon-${index}-descripcion-error`">Escribí la descripción del renglón.</span>
                </div>
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Cantidad</span>
                  <input v-model="line.cantidad" type="text" inputmode="decimal" :name="`renglones[${index}][cantidad]`" required placeholder="1" :class="fieldClass" />
                  <span v-if="esExportacion && !cantidadLineaValida(line)" class="mt-1.5 block text-xs font-semibold text-danger-strong" :data-testid="`renglon-${index}-cantidad-error`">Ingresá una cantidad válida.</span>
                </label>
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Precio unitario</span>
                  <input v-model="line.precioUnitario" type="text" inputmode="decimal" :name="`renglones[${index}][precio_unitario]`" required placeholder="0,00" :class="fieldClass" />
                  <span v-if="esExportacion && !precioLineaValido(line)" class="mt-1.5 block text-xs font-semibold text-danger-strong" :data-testid="`renglon-${index}-precio-error`">Ingresá un precio válido.</span>
                </label>
                <label v-if="!esExportacion" class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Alícuota</span>
                  <select v-model="line.alicuotaIvaId" :name="`renglones[${index}][alicuota_iva_id]`" :class="fieldClass" required>
                    <option value="" disabled>Elegí una alícuota</option>
                    <option v-for="alicuota in alicuotas" :key="alicuota.id" :value="alicuota.id">{{ alicuotaLabel(alicuota) }}</option>
                  </select>
                </label>
                <template v-if="esExportacion">
                  <label class="block">
                    <span class="mb-1 block text-xs font-semibold text-ink-muted">Unidad de medida</span>
                    <select v-if="unidadesExportacion.length > 0" v-model="line.umed" :name="`renglones[${index}][umed]`" :class="fieldClass" required :data-testid="`renglon-${index}-umed`">
                      <option value="" disabled>Elegí una unidad</option>
                      <option v-for="unidad in unidadesExportacion" :key="unidad.codigo" :value="unidad.codigo">{{ unidad.codigo }} · {{ unidad.descripcion }}</option>
                    </select>
                    <input v-else v-model="line.umed" type="number" min="1" step="1" inputmode="numeric" :name="`renglones[${index}][umed]`" required placeholder="Código" :class="fieldClass" :data-testid="`renglon-${index}-umed`" />
                    <span v-if="!umedValido(line.umed)" class="mt-1.5 block text-xs font-semibold text-danger-strong" :data-testid="`renglon-${index}-umed-error`">Elegí la unidad de medida de exportación.</span>
                  </label>
                  <label class="block">
                    <span class="mb-1 block text-xs font-semibold text-ink-muted">Código de exportación</span>
                    <input v-model="line.codigoExportacion" type="text" maxlength="50" :name="`renglones[${index}][codigo_exportacion]`" :class="fieldClass" :data-testid="`renglon-${index}-codigo-exportacion`" />
                  </label>
                  <label class="block">
                    <span class="mb-1 block text-xs font-semibold text-ink-muted">Bonificación</span>
                    <input v-model="line.bonificacion" type="text" inputmode="decimal" :name="`renglones[${index}][bonificacion]`" placeholder="0,00" :class="fieldClass" :data-testid="`renglon-${index}-bonificacion`" />
                    <span v-if="!bonificacionValida(line.bonificacion)" class="mt-1.5 block text-xs font-semibold text-danger-strong" :data-testid="`renglon-${index}-bonificacion-error`">Ingresá una bonificación válida (decimal mayor o igual a cero).</span>
                  </label>
                </template>
                <div class="flex items-end">
                  <p class="w-full rounded-lg bg-surface-muted px-3 py-2 text-sm text-ink-muted" :data-testid="`renglon-importe-${index}`">
                    Importe <strong class="text-ink">{{ lineImporte(line) }}</strong>
                  </p>
                </div>
              </div>
            </article>
          </div>
        </PanelCard>

        <PanelCard title="Observaciones">
          <div>
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Observaciones</span>
            <RichTextEditor
              v-model="form.observaciones"
              name="observaciones"
              data-testid="comprobante-observaciones"
              test-id="comprobante-observaciones"
              placeholder="Agregá observaciones para el cliente (opcional)"
              aria-label="Observaciones"
            />
            <span class="mt-1.5 block text-xs text-ink-muted">Opcional. Se muestra en la ficha y en el PDF del comprobante.</span>
          </div>
        </PanelCard>
        </div>

        <aside class="space-y-4">
          <PanelCard title="Netos" data-testid="netos-panel">
            <dl class="space-y-2 text-sm">
              <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Neto</dt><dd class="font-semibold text-ink" data-testid="neto-total">{{ money(totals.neto) }}</dd></div>
              <div v-for="alicuota in totals.alicuotas" :key="alicuota.clave" class="flex items-center justify-between gap-3 text-xs">
                <dt class="text-ink-muted">IVA {{ Number(alicuota.porcentaje).toLocaleString('es-AR', { maximumFractionDigits: 3 }) }} %</dt>
                <dd class="text-ink">{{ money(alicuota.importe) }}</dd>
              </div>
              <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">IVA</dt><dd class="font-semibold text-ink" data-testid="iva-total">{{ money(totals.iva) }}</dd></div>
              <div class="flex items-center justify-between gap-3 border-t border-border-subtle pt-2 text-base"><dt class="font-semibold text-ink">Total</dt><dd class="font-bold text-ink" data-testid="total-comprobante">{{ money(totals.total) }}</dd></div>
            </dl>
            <div v-if="diferenciaFlete" class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-xs text-warning-foreground" data-testid="diferencia-flete-aviso">
              <p class="font-semibold">El neto facturado ({{ money(diferenciaFlete.neto) }}) difiere de la suma de los fletes de los tramos ({{ money(diferenciaFlete.flete) }}).</p>
              <label class="mt-2 flex items-start gap-2 font-semibold">
                <input v-model="confirmoDiferencia" type="checkbox" name="confirma_diferencia" value="1" data-testid="confirmar-diferencia-flete" />
                <span>Confirmo que el importe facturado es distinto al flete.</span>
              </label>
            </div>
            <p class="mt-3 text-xs text-ink-muted">El cálculo se redondea una sola vez, igual que el comprobante que se persiste. El servidor vuelve a calcularlo antes de autorizar.</p>
          </PanelCard>

          <div class="flex flex-wrap justify-end gap-2">
            <a :href="links.list ?? '/mantenimiento/facturacion'" :class="secondaryButton">Cancelar</a>
            <button type="submit" :class="primaryButton" :disabled="!canSubmit" data-testid="autorizar-comprobante">
              Autorizar en ARCA
            </button>
          </div>
        </aside>
      </div>
    </form>
  </div>
</template>
