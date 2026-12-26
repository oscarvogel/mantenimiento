<script setup>
/**
 * Ficha del comprobante: datos fiscales, renglones, importes, CAE e historial.
 *
 * Un comprobante autorizado con CAE se reimprime como PDF con QR fiscal. Para
 * un borrador, un rechazo o un pendiente no hay enlace y se muestra el motivo.
 * Un rechazo o un pendiente de ARCA se muestra acá como resultado, con el
 * detalle que devolvió el portal.
 */
import { computed } from 'vue'
import PageHeading from '../operations/components/PageHeading.vue'
import PanelCard from '../operations/components/PanelCard.vue'
import StatusBadge from '../operations/components/StatusBadge.vue'
import { formatMoney, primaryButton, secondaryButton } from '../operations/helpers.js'
import RichTextView from './components/RichTextView.vue'

const props = defineProps({ data: { type: Object, required: true } })

const links = computed(() => props.data.links ?? {})
const csrf = computed(() => props.data.csrf ?? {})
const cliente = computed(() => props.data.cliente ?? {})
const renglones = computed(() => props.data.renglones ?? [])
const historial = computed(() => props.data.historial ?? [])
const viajes = computed(() => props.data.viajes ?? [])
const resultado = computed(() => props.data.resultado ?? null)
const exportacion = computed(() => props.data.exportacion ?? null)
const exportacionPais = computed(() => {
  const datos = exportacion.value
  if (!datos) return ''
  const partes = []
  if (datos.dst_cmp_nombre) partes.push(datos.dst_cmp_nombre)
  if (datos.dst_cmp !== null && datos.dst_cmp !== undefined && datos.dst_cmp !== '') partes.push(`código ${datos.dst_cmp}`)

  return partes.join(' · ')
})
const exportacionIdentificador = computed(() => {
  const datos = exportacion.value
  if (!datos) return ''
  const partes = []
  if (datos.cuit_pais_cliente) partes.push(`CUIT país ${datos.cuit_pais_cliente}`)
  if (datos.id_impositivo) partes.push(`ID impositivo ${datos.id_impositivo}`)

  return partes.join(' · ')
})
const exportacionIncoterm = computed(() => {
  const datos = exportacion.value
  if (!datos) return ''
  return [datos.incoterms, datos.incoterms_ds].filter(Boolean).join(' · ')
})
const tieneUmed = computed(() => renglones.value.some((line) => line.umed !== null && line.umed !== undefined && line.umed !== ''))
const tieneCodigoExportacion = computed(() => renglones.value.some((line) => line.codigo_exportacion !== null && line.codigo_exportacion !== undefined && String(line.codigo_exportacion) !== ''))
const tieneBonificacion = computed(() => renglones.value.some((line) => Number(line.bonificacion ?? 0) > 0))
const tripUrl = (viajeId) => `${links.value.trips ?? '/viajes/operativos/'}${viajeId}`
const currencyLabel = (currency) => ({ PES: 'ARS', DOL: 'USD', EUR: 'EUR' }[currency] ?? currency ?? 'ARS')
const currencyName = (currency) => ({ PES: 'Pesos', DOL: 'Dólares', EUR: 'Euros' }[currency] ?? currency ?? 'Pesos')

const money = (value, currency = props.data.moneda) => formatMoney(Number(value ?? 0), currencyLabel(currency))
const fmtDate = (value) => {
  const raw = String(value ?? '').slice(0, 10)
  if (!raw) return '—'
  const [year, month, day] = raw.split('-')

  return `${day}/${month}/${year}`
}
const fmtDateTime = (value) => {
  const raw = String(value ?? '')
  if (raw === '') return '—'
  const date = fmtDate(raw)
  const time = raw.slice(11, 16)

  return time ? `${date} ${time}` : date
}
const periodoServicio = computed(() => {
  const desde = props.data.fecha_servicio_desde ? fmtDate(props.data.fecha_servicio_desde) : ''
  const hasta = props.data.fecha_servicio_hasta ? fmtDate(props.data.fecha_servicio_hasta) : ''

  return desde && hasta ? `${desde} – ${hasta}` : (desde || hasta)
})

const esPendiente = computed(() => props.data.estado === 'PENDIENTE')
const codigoResultado = computed(() => String(props.data.codigo_resultado ?? resultado.value?.codigo ?? ''))
// Texto por estado del pendiente: el mismo código que usa la ficha en el backend.
const mensajePendiente = computed(() => {
  if (codigoResultado.value === 'NO_RECIBIDA') {
    return 'La factura no llegó a ARCA. Podés reintentarla o descartarla.'
  }
  if (codigoResultado.value === 'EMISION_INCIERTA') {
    return 'ARCA pudo haberla autorizado. No hagas otra factura por este viaje. Reintentá: el sistema comprueba antes de emitir. Si sigue igual, verificá el comprobante en ARCA.'
  }

  return 'Todavía se está procesando. Consultá el estado en unos minutos; si sigue igual después de 10, reintentá la emisión.'
})
const ambiente = computed(() => String(props.data.ambiente ?? ''))
const ambienteLabel = computed(() => {
  if (ambiente.value === 'produccion') return 'producción'
  if (ambiente.value === 'homologacion') return 'homologación (pruebas)'

  return 'sin configurar'
})
const esProduccion = computed(() => ambiente.value === 'produccion')
const resumenComprobante = computed(() => `${props.data.tipo_label} de ${cliente.value.nombre || 'Cliente'} por ${money(props.data.imp_total)}`)
const confirmarReintento = computed(() => `Se reenvía ${resumenComprobante.value} a ARCA en ambiente ${ambienteLabel.value} con la misma referencia. ${esProduccion.value ? 'En producción es una factura real: confirmá que los datos son correctos.' : 'Es un ambiente de pruebas: no genera una factura real.'}`)
const confirmarDescarte = computed(() => `Se descarta ${resumenComprobante.value}. Quedará con error y se liberará el tramo para poder facturarlo de nuevo. ¿Continuar?`)
</script>

<template>
  <div>
    <PageHeading
      eyebrow="Facturación · Comprobante"
      :title="`${data.tipo_label} ${data.numero_visible}`"
      :description="`${cliente.nombre || 'Cliente'} · ${fmtDate(data.fecha)}`"
      :back="{ href: links.list ?? '/mantenimiento/facturacion', label: 'Volver a comprobantes' }"
    >
      <template #meta>
        <StatusBadge :status="data.estado" />
        <span v-if="data.cae" class="text-xs font-semibold text-success-strong">CAE {{ data.cae }}</span>
        <span v-else class="text-xs font-semibold text-ink-muted">Todavía sin CAE</span>
      </template>
      <template #actions>
        <form v-if="data.puedeConsultar" method="post" :action="`${links.base}${data.id}/consultar`">
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <button type="submit" :class="secondaryButton" data-testid="consultar-estado">
            Consultar estado en ARCA
          </button>
        </form>
        <form
          v-if="data.puedeReintentar"
          method="post"
          :action="`${links.base}${data.id}/reintentar`"
          data-confirm
          data-confirm-title="Reintentar emisión"
          :data-confirm-text="confirmarReintento"
          data-confirm-button="Reintentar emisión"
          data-confirm-cancel="Cancelar"
          data-confirm-danger="true"
          data-testid="reintentar-emision"
        >
          <input type="hidden" :name="csrf.name" :value="csrf.hash" />
          <button type="submit" :class="secondaryButton" data-testid="reintentar-button">
            Reintentar emisión
          </button>
        </form>
        <a
          v-if="data.reimpresionDisponible"
          :href="`${links.base}${data.id}/imprimir`"
          target="_blank"
          rel="noopener"
          :class="secondaryButton"
          data-testid="reimprimir"
        >
          Reimprimir PDF
        </a>
        <a :href="links.portal ?? '/inicio'" :class="primaryButton">Volver al portal</a>
      </template>
    </PageHeading>

    <p v-if="data.avisoReimpresion" class="mb-4 rounded-lg border border-border bg-surface-muted px-3 py-2 text-xs text-ink-muted" data-testid="aviso-reimpresion">
      {{ data.avisoReimpresion }}
    </p>

    <section v-if="resultado" class="mb-4 rounded-xl border px-4 py-3" :class="data.estado === 'RECHAZADO' ? 'border-danger/30 bg-danger-subtle' : 'border-warning/30 bg-warning-subtle'" data-testid="resultado-arca">
      <h2 class="text-sm font-bold" :class="data.estado === 'RECHAZADO' ? 'text-danger-strong' : 'text-warning-foreground'">{{ resultado.titulo }}</h2>
      <p v-if="resultado.codigo" class="mt-1 text-xs font-semibold">Código {{ resultado.codigo }}</p>
      <p class="mt-1 whitespace-pre-line text-sm">{{ resultado.detalle || 'Consultá el historial para ver el detalle registrado.' }}</p>
      <p v-if="esPendiente" class="mt-2 text-xs font-semibold" data-testid="pendiente-mensaje">{{ mensajePendiente }}</p>
    </section>

    <section v-if="esPendiente && (data.puedeReintentar || data.puedeDescartar)" class="mb-4 rounded-xl border border-border bg-surface-muted px-4 py-3" data-testid="pendiente-salida">
      <h2 class="text-sm font-bold text-ink">Qué podés hacer</h2>
      <p class="mt-1 text-sm text-ink-muted">
        Reintentar reenvía la factura a ARCA con la misma referencia, en ambiente {{ ambienteLabel }}.
        <template v-if="esProduccion">En producción es una factura real.</template>
      </p>
      <p v-if="data.puedeReintentar" class="mt-2 text-xs text-ink-muted" data-testid="reintentar-ayuda">
        {{ resumenComprobante }} · Ambiente {{ ambienteLabel }}
      </p>
      <form
        v-if="data.puedeDescartar"
        method="post"
        :action="`${links.base}${data.id}/descartar`"
        class="mt-3 space-y-2"
        data-confirm
        data-confirm-title="Descartar comprobante"
        :data-confirm-text="confirmarDescarte"
        data-confirm-button="Descartar"
        data-confirm-cancel="Cancelar"
        data-confirm-danger="true"
        data-testid="descartar-form"
      >
        <input type="hidden" :name="csrf.name" :value="csrf.hash" />
        <label class="block text-xs font-semibold text-ink" :for="`motivo-${data.id}`">Motivo del descarte</label>
        <textarea
          :id="`motivo-${data.id}`"
          name="motivo"
          rows="2"
          required
          minlength="5"
          maxlength="255"
          class="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-ink"
          placeholder="Ej.: el cliente pidió anularla antes de enviarla"
          data-testid="descartar-motivo"
        ></textarea>
        <button type="submit" :class="secondaryButton" data-testid="descartar-button">
          Descartar comprobante
        </button>
      </form>
    </section>

    <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_22rem]">
      <div class="space-y-4">
        <PanelCard title="Datos del comprobante">
          <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
            <div><dt class="text-xs font-semibold text-ink-muted">Empresa</dt><dd class="mt-0.5 font-semibold text-ink">{{ data.empresa?.nombre || '—' }}</dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Tipo</dt><dd class="mt-0.5 font-semibold text-ink">{{ data.tipo_label }}</dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Punto de venta</dt><dd class="mt-0.5 font-semibold text-ink">{{ data.punto_venta }}</dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Número</dt><dd class="mt-0.5 font-semibold text-ink">{{ data.numero_visible }}</dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Fecha</dt><dd class="mt-0.5 font-semibold text-ink">{{ fmtDate(data.fecha) }}</dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Concepto</dt><dd class="mt-0.5 font-semibold text-ink">{{ data.concepto_label || '—' }}</dd></div>
            <div class="sm:col-span-2"><dt class="text-xs font-semibold text-ink-muted">Cliente</dt><dd class="mt-0.5 font-semibold text-ink">{{ cliente.nombre || '—' }}</dd><dd class="text-xs text-ink-muted">{{ cliente.tipo_documento_label ? `${cliente.tipo_documento_label} ` : '' }}{{ cliente.documento || 'Sin documento fiscal' }}<template v-if="cliente.condicion_iva_label"> · {{ cliente.condicion_iva_label }}</template></dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Moneda</dt><dd class="mt-0.5 font-semibold text-ink">{{ currencyName(data.moneda) }}<span v-if="data.moneda !== 'PES'" class="block text-xs font-normal text-ink-muted">Cotización {{ data.cotizacion }}</span></dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">CAE</dt><dd class="mt-0.5 font-mono text-sm font-semibold text-ink">{{ data.cae || 'Sin CAE' }}</dd><dd v-if="data.cae_vencimiento" class="text-xs text-ink-muted">Vence {{ fmtDate(data.cae_vencimiento) }}</dd></div>
            <div v-if="data.fecha_servicio_desde || data.fecha_servicio_hasta"><dt class="text-xs font-semibold text-ink-muted">Período del servicio</dt><dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-periodo-servicio">{{ periodoServicio }}</dd></div>
            <div v-if="data.fecha_vencimiento_pago"><dt class="text-xs font-semibold text-ink-muted">Vencimiento del pago</dt><dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-vencimiento-pago">{{ fmtDate(data.fecha_vencimiento_pago) }}</dd></div>
            <div><dt class="text-xs font-semibold text-ink-muted">Estado</dt><dd class="mt-1"><StatusBadge :status="data.estado" /></dd></div>
            <div class="sm:col-span-2 lg:col-span-3"><dt class="text-xs font-semibold text-ink-muted">Referencia externa</dt><dd class="mt-0.5 break-all font-mono text-xs text-ink-muted">{{ data.referencia_externa }}</dd></div>
            <div v-if="data.observaciones" class="sm:col-span-2 lg:col-span-3"><dt class="text-xs font-semibold text-ink-muted">Observaciones</dt><dd class="mt-0.5 text-sm text-ink"><RichTextView :html="data.observaciones" /></dd></div>
          </dl>
          <p v-if="data.estado === 'AUTORIZADO'" class="mt-4 rounded-lg border border-success/30 bg-success-subtle px-3 py-2 text-xs text-success-strong">
            Un comprobante autorizado no se reemite. Si necesitás revertirlo, se emite una nota de crédito asociada.
          </p>
        </PanelCard>

        <PanelCard v-if="exportacion" title="Exportación" data-testid="ficha-exportacion">
          <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
            <div>
              <dt class="text-xs font-semibold text-ink-muted">Tipo de exportación</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-tipo">{{ exportacion.tipo_expo_label || exportacion.tipo_expo || '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs font-semibold text-ink-muted">País destino</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-pais">{{ exportacionPais || '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs font-semibold text-ink-muted">Domicilio del receptor</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-domicilio">{{ exportacion.domicilio_cliente || '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs font-semibold text-ink-muted">Identificador</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-identificador">{{ exportacionIdentificador || '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs font-semibold text-ink-muted">Forma de pago</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-forma-pago">{{ exportacion.forma_pago || '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs font-semibold text-ink-muted">Incoterm</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-incoterm">{{ exportacionIncoterm || '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs font-semibold text-ink-muted">Idioma</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-idioma">{{ exportacion.idioma_label || exportacion.idioma_cbte || '—' }}</dd>
            </div>
            <div v-if="exportacion.fecha_pago">
              <dt class="text-xs font-semibold text-ink-muted">Fecha de pago</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-fecha-pago">{{ fmtDate(exportacion.fecha_pago) }}</dd>
            </div>
            <div v-if="exportacion.permiso_existente">
              <dt class="text-xs font-semibold text-ink-muted">Permiso de exportación</dt>
              <dd class="mt-0.5 font-semibold text-ink" data-testid="ficha-exportacion-permiso">{{ exportacion.permiso_existente }}</dd>
            </div>
          </dl>
        </PanelCard>

        <PanelCard v-if="viajes.length > 0" title="Viajes facturados" :count="viajes.length" data-testid="ficha-viajes">
          <div v-for="viaje in viajes" :key="viaje.viaje_id" class="space-y-2 border-b border-border-subtle py-3 first:pt-0 last:border-0 last:pb-0">
            <p class="flex flex-wrap items-center justify-between gap-2 text-sm">
              <a :href="tripUrl(viaje.viaje_id)" class="font-semibold text-primary hover:text-primary-hover">
                Viaje #{{ viaje.viaje_numero ?? viaje.viaje_id }}
              </a>
              <span class="text-xs text-ink-muted">Neto vinculado {{ money(viaje.total) }}</span>
            </p>
            <ul class="space-y-1 text-xs text-ink-muted">
              <li v-for="tramo in viaje.tramos" :key="tramo.tramo_id">
                Tramo {{ tramo.orden ?? '—' }}: {{ tramo.origen ?? '—' }} → {{ tramo.destino ?? '—' }} · {{ money(tramo.importe) }}
              </li>
            </ul>
          </div>
        </PanelCard>

        <PanelCard title="Renglones" :count="renglones.length">
          <p v-if="renglones.length === 0" class="text-sm text-ink-muted">El comprobante no tiene renglones.</p>
          <ul v-else class="divide-y divide-border-subtle sm:hidden">
            <li v-for="line in renglones" :key="line.id" class="space-y-1 py-3 text-sm">
              <p class="font-semibold text-ink"><RichTextView :html="line.descripcion" /></p>
              <p class="text-xs text-ink-muted">{{ line.cantidad }} × {{ money(line.precio_unitario) }} · {{ line.alicuota_nombre || `IVA ${line.alicuota_porcentaje} %` }}</p>
              <p v-if="(line.umed !== null && line.umed !== undefined && line.umed !== '') || (line.codigo_exportacion !== null && line.codigo_exportacion !== undefined && String(line.codigo_exportacion) !== '') || Number(line.bonificacion ?? 0) > 0" class="text-xs text-ink-muted">
                <template v-if="line.umed !== null && line.umed !== undefined && line.umed !== ''">Unidad {{ line.umed }}</template>
                <template v-if="line.codigo_exportacion !== null && line.codigo_exportacion !== undefined && String(line.codigo_exportacion) !== ''"> · Código {{ line.codigo_exportacion }}</template>
                <template v-if="Number(line.bonificacion ?? 0) > 0"> · Bonificación {{ money(line.bonificacion) }}</template>
              </p>
              <p class="font-semibold text-ink">{{ money(line.importe) }}</p>
            </li>
          </ul>
          <div v-if="renglones.length > 0" class="hidden overflow-x-auto sm:block">
            <table class="w-full min-w-[42rem] text-left text-sm">
              <thead class="bg-surface-subtle text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                  <th class="px-3 py-2">#</th>
                  <th class="px-3 py-2">Descripción</th>
                  <th class="px-3 py-2 text-right">Cantidad</th>
                  <th class="px-3 py-2 text-right">Precio unitario</th>
                  <th v-if="tieneUmed" class="px-3 py-2">Unidad</th>
                  <th v-if="tieneCodigoExportacion" class="px-3 py-2">Código export.</th>
                  <th class="px-3 py-2">Alícuota</th>
                  <th v-if="tieneBonificacion" class="px-3 py-2 text-right">Bonificación</th>
                  <th class="px-3 py-2 text-right">Importe</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-border-subtle">
                <tr v-for="line in renglones" :key="line.id" class="align-top">
                  <td class="px-3 py-2 text-ink-muted">{{ line.secuencia }}</td>
                  <td class="whitespace-normal px-3 py-2 font-semibold text-ink"><RichTextView :html="line.descripcion" /></td>
                  <td class="px-3 py-2 text-right text-ink-muted">{{ line.cantidad }}</td>
                  <td class="px-3 py-2 text-right text-ink-muted">{{ money(line.precio_unitario) }}</td>
                  <td v-if="tieneUmed" class="px-3 py-2 text-ink-muted">{{ line.umed ?? '—' }}</td>
                  <td v-if="tieneCodigoExportacion" class="px-3 py-2 text-ink-muted">{{ line.codigo_exportacion || '—' }}</td>
                  <td class="px-3 py-2 text-ink-muted">{{ line.alicuota_nombre || `${line.alicuota_porcentaje} %` }}</td>
                  <td v-if="tieneBonificacion" class="px-3 py-2 text-right text-ink-muted">{{ Number(line.bonificacion ?? 0) > 0 ? money(line.bonificacion) : '—' }}</td>
                  <td class="px-3 py-2 text-right font-semibold text-ink">{{ money(line.importe) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </PanelCard>

        <PanelCard title="Historial de estados" :count="historial.length">
          <p v-if="historial.length === 0" class="text-sm text-ink-muted">Todavía no hay estados registrados para este comprobante.</p>
          <ol v-else class="space-y-3">
            <li v-for="estado in historial" :key="estado.id" class="rounded-lg border border-border-subtle px-3 py-2">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <StatusBadge :status="estado.estado" />
                <span class="text-xs text-ink-muted">{{ fmtDateTime(estado.fecha) }}</span>
              </div>
              <p v-if="estado.codigo" class="mt-1 text-xs font-semibold text-ink">Código {{ estado.codigo }}</p>
            </li>
          </ol>
        </PanelCard>
      </div>

      <aside>
        <PanelCard title="Importes">
          <dl class="space-y-2 text-sm">
            <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Neto</dt><dd class="font-semibold text-ink">{{ money(data.imp_neto) }}</dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-ink-muted">IVA</dt><dd class="font-semibold text-ink">{{ money(data.imp_iva) }}</dd></div>
            <div v-if="Number(data.imp_trib) > 0" class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Tributos</dt><dd class="text-ink">{{ money(data.imp_trib) }}</dd></div>
            <div v-if="Number(data.imp_tot_conc) > 0" class="flex items-center justify-between gap-3"><dt class="text-ink-muted">No gravado</dt><dd class="text-ink">{{ money(data.imp_tot_conc) }}</dd></div>
            <div v-if="Number(data.imp_op_ex) > 0" class="flex items-center justify-between gap-3"><dt class="text-ink-muted">Exento</dt><dd class="text-ink">{{ money(data.imp_op_ex) }}</dd></div>
            <div class="flex items-center justify-between gap-3 border-t border-border-subtle pt-2 text-base"><dt class="font-semibold text-ink">Total</dt><dd class="font-bold text-ink">{{ money(data.imp_total) }}</dd></div>
          </dl>
        </PanelCard>
      </aside>
    </div>
  </div>
</template>
