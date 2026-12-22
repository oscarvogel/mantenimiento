<script setup>
/**
 * Emisión de un comprobante de venta (H3a).
 *
 * El cliente se elige con autocomplete, la alícuota sale del catálogo de la
 * empresa y los netos se calculan en vivo con la misma regla del dominio. El
 * backend vuelve a validar todo y es la autoridad: un rechazo o un pendiente
 * de ARCA se muestran en la ficha, no como error de pantalla.
 */
import { computed, reactive, ref } from 'vue'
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
const hayReenvioMoneda = String(old.moneda ?? '') !== ''
const monedaInicial = hayReenvioMoneda ? old.moneda : (prefill?.moneda || 'PES')
const cotizacionInicial = hayReenvioMoneda
  ? String(old.cotizacion ?? '')
  : (prefill?.cotizacion || (monedaInicial === 'PES' ? '1.0000' : ''))

const form = reactive({
  clienteId: old.cliente_id || prefill?.cliente_id || '',
  clienteNombre: old.cliente_nombre || prefill?.cliente_nombre || '',
  clienteDocumento: old.cliente_documento || prefill?.cliente_documento || '',
  puedeFacturar: prefilled ? true : null,
  tipoComprobante: Number(old.tipo_comprobante || prefill?.tipo_comprobante || props.data.defaultTipo || 11),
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
    }))
  : prefillLines
    ? prefillLines.map((line) => ({
        descripcion: line.descripcion ?? '',
        cantidad: line.cantidad ?? '1',
        precioUnitario: line.precio_unitario ?? '',
        alicuotaIvaId: line.alicuota_iva_id ?? recommendedAlicuotaId(form.tipoComprobante),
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
  documento: cliente.documento ?? '',
  tipoDocumento: cliente.tipo_documento_label ?? '',
  condicionIva: cliente.condicion_iva_label ?? '',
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
}

const onClienteClear = () => {
  form.clienteId = ''
  form.clienteNombre = ''
  form.clienteDocumento = ''
  form.puedeFacturar = null
}

const onTipoChange = (event) => {
  const previousTipo = form.tipoComprobante
  const nextTipo = Number(event.target.value)
  const previousId = recommendedAlicuotaId(previousTipo)
  const nextId = recommendedAlicuotaId(nextTipo)
  form.tipoComprobante = nextTipo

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

const totals = computed(() => calculateTotals(lines.value.map((line) => ({
  ...line,
  alicuotaPorcentaje: alicuotaInfo(line.alicuotaIvaId)?.porcentaje ?? '',
}))))

const money = (cents) => formatCents(cents, currencyLabel(form.moneda))
const lineImporte = (line) => formatCents(lineImporteCents({
  ...line,
  alicuotaPorcentaje: alicuotaInfo(line.alicuotaIvaId)?.porcentaje ?? '',
}), currencyLabel(form.moneda))

const sinAlicuotas = computed(() => alicuotas.value.length === 0)
const clienteBloqueado = computed(() => form.puedeFacturar === false)
const cotizacionValida = computed(() => {
  if (form.moneda === 'PES') return true

  const parsed = parseScaled(form.cotizacion, 4)

  return parsed !== null && parsed > 0n && parsed !== 10000n
})
const observacionesValidas = computed(() => richTextLength(form.observaciones ?? '') <= RICHTEXT_MAX)
const lineasValidas = computed(() => lines.value.length > 0 && lines.value.every((line) => {
  const cantidad = parseScaled(line.cantidad, 4)
  const precio = parseScaled(line.precioUnitario, 4)

  return richTextToPlain(line.descripcion ?? '').trim() !== ''
    && richTextLength(line.descripcion ?? '') <= RICHTEXT_MAX
    && line.alicuotaIvaId !== '' && line.alicuotaIvaId !== null
    && cantidad !== null && cantidad >= 0n
    && precio !== null && precio >= 0n
}))
const canSubmit = computed(() => Boolean(form.clienteId)
  && lineasValidas.value
  && cotizacionValida.value
  && observacionesValidas.value
  && !sinAlicuotas.value
  && !clienteBloqueado.value)
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Facturación"
      title="Emitir comprobante"
      description="Elegí el cliente, cargá los renglones y revisá los netos antes de autorizar contra ARCA. La referencia de envío evita duplicados si el portal no responde."
      :back="{ href: links.list ?? '/mantenimiento/facturacion', label: 'Volver a comprobantes' }"
    />

    <p v-if="facturandoViaje && prefill" class="mb-4 rounded-xl border border-info/30 bg-info-subtle px-4 py-3 text-sm text-info-strong" data-testid="factura-viaje-prefill">
      Estás facturando {{ tramoIds.length }} {{ tramoIds.length === 1 ? 'tramo' : 'tramos' }} del viaje
      <strong>#{{ prefill?.viaje_numero ?? '' }}</strong>. Los importes son netos en {{ currencyName }}; revisá el tipo de comprobante y el IVA antes de autorizar.
      <a :href="`${links.trips ?? '/viajes/operativos/'}${viajeId}`" class="font-semibold underline">Volver al viaje</a>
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
              <option v-for="moneda in monedas" :key="moneda.value" :value="moneda.value">{{ moneda.label }}</option>
            </select>
          </label>

          <label v-if="form.moneda !== 'PES'" class="block">
            <span class="mb-1 block text-xs font-semibold text-ink-muted">Tipo de cambio</span>
            <input v-model="form.cotizacion" type="text" inputmode="decimal" name="cotizacion" required placeholder="Ej. 1180,50" :class="fieldClass" data-testid="comprobante-cotizacion" />
            <span class="mt-1.5 block text-xs text-ink-muted">Cotización en pesos de la moneda extranjera. Obligatoria cuando la moneda no es pesos.</span>
            <span v-if="!cotizacionValida" class="mt-1.5 block text-xs font-semibold text-danger-strong" data-testid="cotizacion-invalida">Ingresá el tipo de cambio real del comprobante para continuar.</span>
          </label>
          <input v-else type="hidden" name="cotizacion" value="1.0000" />
        </div>

        <p class="mt-3 rounded-lg border border-info/30 bg-info-subtle px-3 py-2 text-xs text-info-strong">
          Referencia de envío: <span class="font-mono font-semibold">{{ form.referenciaExterna }}</span>.
          Si el portal no responde, se reutiliza al reintentar para no duplicar el comprobante.
        </p>

        <p v-if="clienteBloqueado" class="mt-3 rounded-lg border border-warning/30 bg-warning-subtle px-3 py-2 text-sm font-semibold text-warning-foreground" data-testid="cliente-bloqueado">
          Este cliente no tiene tipo de documento o condición de IVA. Completá sus datos fiscales antes de facturar: no se envió nada al portal.
        </p>
        <p v-if="sinAlicuotas" class="mt-3 rounded-lg border border-danger/30 bg-danger-subtle px-3 py-2 text-sm font-semibold text-danger-strong" data-testid="sin-alicuotas">
          La empresa no tiene alícuotas de IVA activas en el catálogo. Cargalas antes de emitir.
        </p>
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
                </div>
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Cantidad</span>
                  <input v-model="line.cantidad" type="text" inputmode="decimal" :name="`renglones[${index}][cantidad]`" required placeholder="1" :class="fieldClass" />
                </label>
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Precio unitario</span>
                  <input v-model="line.precioUnitario" type="text" inputmode="decimal" :name="`renglones[${index}][precio_unitario]`" required placeholder="0,00" :class="fieldClass" />
                </label>
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold text-ink-muted">Alícuota</span>
                  <select v-model="line.alicuotaIvaId" :name="`renglones[${index}][alicuota_iva_id]`" :class="fieldClass" required>
                    <option value="" disabled>Elegí una alícuota</option>
                    <option v-for="alicuota in alicuotas" :key="alicuota.id" :value="alicuota.id">{{ alicuotaLabel(alicuota) }}</option>
                  </select>
                </label>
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
