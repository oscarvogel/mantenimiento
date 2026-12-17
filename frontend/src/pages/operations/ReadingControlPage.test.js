import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ReadingControlPage from './ReadingControlPage.vue'

const row = (overrides = {}) => ({
  equipmentId: 10,
  equipmentCode: 'CAM-01',
  equipmentPlate: 'AA123BB',
  typeName: 'Camión',
  branchId: 7,
  branchName: 'TSA Argentina',
  controlsKm: true,
  driverEmployeeId: 55,
  driverName: 'Pérez, Juan',
  driverPhone: '5493514449999',
  lastKm: 185000,
  lastReadingAt: '2026-09-20 08:30:00',
  daysSinceLastReading: 8,
  equipmentUrl: '/mantenimiento/equipos/10',
  hasDriver: true,
  hasValidPhone: true,
  hasReading: true,
  canClaim: true,
  readingMethod: null,
  evidenceUrl: null,
  aiDetectedKm: null,
  aiConfidence: null,
  telemetryKm: null,
  telemetryObservedAt: null,
  telemetryProvider: null,
  telemetryUnit: null,
  telemetryDifference: null,
  telemetryStatus: 'SIN_TELEMETRIA',
  telemetryMessage: null,
  canAcceptTelemetry: false,
  ...overrides,
})

const data = (overrides = {}) => ({
  results: [row()],
  catalogs: {
    branches: [{ id: 7, name: 'TSA Argentina' }],
    types: [{ id: 3, name: 'Camión' }],
    statusOptions: [{ key: 'all', label: 'Todos' }],
    sortOptions: [{ key: 'age_asc', label: 'Más antiguos primero' }],
    reviewReasons: [
      { value: 'FALSO_POSITIVO_IA', label: 'Falso positivo de la IA' },
      { value: 'LECTURA_CORREGIDA', label: 'Lectura corregida' },
      { value: 'REVISAR_MODELO', label: 'Revisar modelo de IA' },
      { value: 'OTRO', label: 'Otro motivo' },
    ],
  },
  csrf: { name: 'csrf_test', hash: 'tok-123' },
  routes: {
    index: '/mantenimiento/mantenimiento/lecturas/control',
    claim: '/mantenimiento/mantenimiento/lecturas/control/reclamar',
    telemetry: '/mantenimiento/mantenimiento/lecturas/control/telemetria',
    equipment: '/mantenimiento/equipos',
    quickReadings: '/mantenimiento/lecturas/rapidas',
  },
  claim: { enabled: true, reason: null },
  telemetry: { enabled: true, reason: null },
  csrf: { name: 'csrf_test', hash: 'tok-123' },
  summary: { total: 1, sinLectura: 0, antiguos: 1, alDia: 0 },
  pagination: { page: 1, perPage: 25, total: 1, totalPages: 1 },
  filters: { q: '', branchId: '', typeId: '', filter: 'all', sort: 'age_asc' },
  ...overrides,
})

const mountPage = (overrides) => mount(ReadingControlPage, { props: { data: data(overrides) } })

const claimButton = (wrapper) =>
  wrapper.findAll('button').find((b) => b.text().includes('Reclamar por WhatsApp'))

// El diálogo vive teletransportado bajo document.body, fuera del contenedor
// de la página (el <main> del shell es containing block de `fixed`): se
// consulta desde el body y no desde el wrapper.
const dialogEl = () => document.body.querySelector('[role="dialog"]')
const dialogText = () => dialogEl()?.textContent ?? ''
const dialogButton = (text) =>
  [...document.body.querySelectorAll('[role="dialog"] button')]
    .map((element) => new DOMWrapper(element))
    .find((button) => button.text().includes(text))

afterEach(() => {
  vi.unstubAllGlobals()
  document.body.querySelectorAll('[role="dialog"]').forEach((element) => element.remove())
})

describe('ReadingControlPage · consulta de lecturas', () => {
  it('sigue mostrando la grilla de lecturas con su antigüedad', () => {
    const wrapper = mountPage()
    const rows = wrapper.findAll('tbody tr')

    expect(rows).toHaveLength(1)
    expect(wrapper.text()).toContain('185.000')
    expect(wrapper.text()).toContain('2026-09-20 08:30')
    expect(wrapper.text()).toContain('hace 8 días')
  })

  it('mantiene la columna de antigüedad y los filtros', () => {
    const wrapper = mountPage()

    expect(wrapper.text()).toContain('Antigüedad')
    expect(wrapper.find('#reading-control-filter').exists()).toBe(true)
    expect(wrapper.find('#reading-control-sort').exists()).toBe(true)
  })
})

describe('ReadingControlPage · evidencia', () => {
  it('abre la foto dentro de un modal sin navegar a otra pestaña', async () => {
    const wrapper = mountPage({
      results: [row({
        readingMethod: 'FOTO_IA_CORREGIDA',
        evidenceUrl: '/mantenimiento/lecturas/99/evidencia',
        aiDetectedKm: 184950,
        aiConfidence: 0.92,
      })],
    })

    const evidenceButton = wrapper.findAll('button').find((button) => button.text().includes('Foto · IA corregida'))
    expect(evidenceButton).toBeDefined()
    await evidenceButton.trigger('click')

    const dialog = dialogEl()
    expect(dialog).not.toBeNull()
    expect(dialogText()).toContain('Evidencia de lectura')
    expect(dialogText()).toContain('184.950')
    expect(dialogText()).toContain('92%')
    expect(dialogText()).toContain('(descartado)')
    expect(dialog.querySelector('img')?.getAttribute('src')).toBe('/mantenimiento/lecturas/99/evidencia')
    expect(wrapper.find('a[target="_blank"][href="/mantenimiento/lecturas/99/evidencia"]').exists()).toBe(false)

    await dialogButton('Cerrar').trigger('click')
    await flushPromises()
    expect(dialogEl()).toBeNull()
  })

  it('etiqueta la evidencia dudosa de IA sin odómetro y permite revisarla', async () => {
    const wrapper = mountPage({
      results: [row({
        readingMethod: 'FOTO_EVIDENCIA_DUDOSA',
        evidenceUrl: '/mantenimiento/lecturas/100/evidencia',
        aiDetectedKm: null,
        aiConfidence: 0.2,
        canReview: true,
        reviewUrl: '/mantenimiento/lecturas/100/evidencia/revisar',
        evidenceReviewedAt: null,
      })],
    })

    const evidenceButton = wrapper.findAll('button').find((button) => button.text().includes('Foto · IA sin odómetro, revisar'))
    expect(evidenceButton).toBeDefined()
    await evidenceButton.trigger('click')

    expect(dialogText()).toContain('Foto · IA sin odómetro, revisar')
    expect(dialogText()).toContain('Revisar detección de IA')
    expect(dialogEl().querySelector('form[action="/mantenimiento/lecturas/100/evidencia/revisar"]')).not.toBeNull()
  })

  it('permite marcar como revisada una detección descartada', async () => {
    const wrapper = mountPage({
      results: [row({
        readingMethod: 'FOTO_IA_CORREGIDA',
        evidenceUrl: '/mantenimiento/lecturas/99/evidencia',
        aiDetectedKm: 17,
        aiConfidence: 0.92,
        canReview: true,
        reviewUrl: '/mantenimiento/lecturas/99/evidencia/revisar',
        evidenceReviewedAt: null,
      })],
    })

    const evidenceButton = wrapper.findAll('button').find((button) => button.text().includes('Foto · IA corregida'))
    await evidenceButton.trigger('click')

    expect(dialogText()).toContain('Revisar detección de IA')
    expect(dialogEl().querySelector('form[action="/mantenimiento/lecturas/99/evidencia/revisar"]')).not.toBeNull()
    expect(dialogEl().querySelector('select[name="motivo"]')).not.toBeNull()
  })
})

describe('ReadingControlPage · botón de reclamo', () => {
  it('muestra el botón cuando hay chofer con teléfono válido', () => {
    expect(claimButton(mountPage())).toBeDefined()
  })

  it('oculta el botón cuando la fila no tiene chofer', () => {
    const wrapper = mountPage({
      results: [row({ canClaim: false, hasDriver: false, driverName: '(sin chofer)' })],
    })

    expect(claimButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('Sin chofer')
  })

  it('oculta el botón cuando el chofer no tiene teléfono', () => {
    const wrapper = mountPage({
      results: [row({ canClaim: false, hasValidPhone: false, driverPhone: null })],
    })

    expect(claimButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('Sin teléfono')
  })

  it('oculta el botón cuando el operador no tiene permiso o WhatsApp no está disponible', () => {
    const wrapper = mountPage({ claim: { enabled: false, reason: 'Las notificaciones por WhatsApp no están habilitadas para esta empresa.' } })

    expect(claimButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('No disponible')
    expect(wrapper.text()).toContain('Las notificaciones por WhatsApp no están habilitadas')
  })

  it('no envía nada al abrir la pantalla', async () => {
    const fetchSpy = vi.fn()
    vi.stubGlobal('fetch', fetchSpy)

    mountPage()
    await flushPromises()

    expect(fetchSpy).not.toHaveBeenCalled()
  })
})

describe('ReadingControlPage · elegibilidad del reclamo', () => {
  it('no ofrece reclamo para lectura de hoy y muestra Al día', () => {
    const wrapper = mountPage({
      results: [row({ canClaim: false, daysSinceLastReading: 0, lastReadingAt: '2026-09-28 08:30:00' })],
    })

    expect(claimButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('Al día')
  })

  it('no ofrece reclamo para equipo al día y muestra Al día', () => {
    const wrapper = mountPage({
      results: [row({ canClaim: false, daysSinceLastReading: 2, lastReadingAt: '2026-09-26 08:30:00' })],
    })

    expect(claimButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('Al día')
  })

  it('ofrece reclamo para equipo atrasado con chofer y teléfono', () => {
    const wrapper = mountPage({
      results: [row({ canClaim: true, daysSinceLastReading: 8 })],
    })

    expect(claimButton(wrapper)).toBeDefined()
  })

  it('ofrece reclamo para equipo sin lectura con chofer y teléfono', () => {
    const wrapper = mountPage({
      results: [row({
        canClaim: true,
        hasReading: false,
        lastKm: null,
        lastReadingAt: null,
        daysSinceLastReading: null,
      })],
    })

    expect(claimButton(wrapper)).toBeDefined()
    expect(wrapper.text()).toContain('Sin lectura')
  })
})

describe('ReadingControlPage · confirmación y envío', () => {
  it('pide confirmación con chofer, equipo, km, fecha y días', async () => {
    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')

    const dialog = dialogEl()
    expect(dialog).not.toBeNull()
    expect(dialogText()).toContain('Enviar recordatorio a')
    expect(dialogText()).toContain('CAM-01')
    expect(dialogText()).toContain('185.000')
    expect(dialogText()).toContain('2026-09-20 08:30')
    expect(dialogText()).toContain('8 días')
    expect(dialogText()).toContain('Cancelar')
    expect(dialogText()).toContain('Enviar WhatsApp')
  })

  it('centra el diálogo en el viewport con altura máxima y scroll interno', async () => {
    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')

    const overlay = dialogEl()
    expect(overlay).not.toBeNull()
    expect(overlay.classList.contains('fixed')).toBe(true)
    expect(overlay.classList.contains('inset-0')).toBe(true)
    expect(overlay.classList.contains('items-center')).toBe(true)
    expect(overlay.classList.contains('justify-center')).toBe(true)
    expect(overlay.classList.contains('items-end')).toBe(false)

    const panel = overlay.querySelector('div')
    expect(panel).not.toBeNull()
    expect(panel.classList.contains('max-h-[90vh]')).toBe(true)
    expect(panel.classList.contains('overflow-y-auto')).toBe(true)
  })

  it('teletransporta el diálogo a document.body, fuera del contenedor de la página', async () => {
    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')

    const dialog = document.body.querySelector('[role="dialog"]')
    expect(dialog).not.toBeNull()
    // El <main> del shell conserva transform de la animación de entrada y se
    // vuelve containing block de `fixed`: el diálogo NO debe quedar adentro.
    expect(wrapper.element.contains(dialog)).toBe(false)
    expect(dialog.className).toContain('fixed')
    expect(dialog.className).toContain('inset-0')

    await dialogButton('Cancelar').trigger('click')
    await flushPromises()

    expect(document.body.querySelector('[role="dialog"]')).toBeNull()
  })

  it('envía solo equipmentId y el token CSRF, nunca un teléfono', async () => {
    const fetchSpy = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ ok: true, message: 'Reclamo enviado por WhatsApp.', messageId: 'wamid.1' }),
    })
    vi.stubGlobal('fetch', fetchSpy)

    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')
    await dialogButton('Enviar WhatsApp').trigger('click')
    await flushPromises()

    const [url, options] = fetchSpy.mock.calls[0]
    expect(url).toBe('/mantenimiento/mantenimiento/lecturas/control/reclamar')
    expect(options.method).toBe('POST')

    const body = options.body
    expect(body.get('equipmentId')).toBe('10')
    expect(body.get('csrf_test')).toBe('tok-123')
    expect([...body.keys()]).not.toContain('phone')
    expect([...body.keys()]).not.toContain('telefono')
  })

  it('muestra estado de carga y evita el doble clic', async () => {
    let resolveFetch
    const fetchSpy = vi.fn(() => new Promise((resolve) => { resolveFetch = resolve }))
    vi.stubGlobal('fetch', fetchSpy)

    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')

    const sendButton = () => dialogButton('Enviar') ?? dialogButton('Enviando')
    await sendButton().trigger('click')
    await flushPromises()

    expect(dialogText()).toContain('Enviando')
    expect(sendButton().attributes('disabled')).toBeDefined()

    // Segundo clic durante el envío: no debe dispararse otra petición.
    await sendButton().trigger('click')
    await flushPromises()
    expect(fetchSpy).toHaveBeenCalledTimes(1)

    resolveFetch({ ok: true, json: async () => ({ ok: true, message: 'Reclamo enviado por WhatsApp.' }) })
    await flushPromises()
  })

  it('confirma el éxito y avisa cuando fue solo al teléfono piloto', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({
        ok: true,
        message: 'Reclamo registrado y enviado solo al teléfono piloto.',
        pilotMode: 'piloto',
      }),
    }))

    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')
    await dialogButton('Enviar WhatsApp').trigger('click')
    await flushPromises()

    expect(dialogEl()).toBeNull()
    expect(wrapper.text()).toContain('Reclamo registrado y enviado solo al teléfono piloto')
    expect(wrapper.text()).toContain('no al chofer real')
  })

  it('muestra el error del servidor sin cerrar el diálogo', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 422,
      json: async () => ({ ok: false, error: 'El equipo no tiene un chofer activo asignado.' }),
    }))

    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')
    await dialogButton('Enviar WhatsApp').trigger('click')
    await flushPromises()

    expect(dialogEl()).not.toBeNull()
    expect(wrapper.text()).toContain('El equipo no tiene un chofer activo asignado')
  })

  it('informa un fallo de red sin romper la pantalla', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('network')))

    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')
    await dialogButton('Enviar WhatsApp').trigger('click')
    await flushPromises()

    expect(wrapper.findAll('tbody tr').length).toBe(1)
    expect(wrapper.text()).toContain('No se pudo completar la solicitud')
  })

  it('permite cancelar sin enviar', async () => {
    const fetchSpy = vi.fn()
    vi.stubGlobal('fetch', fetchSpy)

    const wrapper = mountPage()
    await claimButton(wrapper).trigger('click')
    await dialogButton('Cancelar').trigger('click')
    await flushPromises()

    expect(dialogEl()).toBeNull()
    expect(fetchSpy).not.toHaveBeenCalled()
  })

  // Seis columnas de ancho fijo solo entran desde 2xl: antes dejaban "Aplicar" fuera de la pantalla.
  it('el filtro se reparte en filas hasta que entran las seis columnas', () => {
    const classes = mountPage().get('form[method="get"]').classes()

    expect(classes).toContain('grid-cols-1')
    expect(classes).toContain('lg:grid-cols-3')
    expect(classes.filter((name) => name.includes('13rem_13rem'))).toEqual([expect.stringMatching(/^2xl:/)])
  })
})

const telemetryRow = (overrides = {}) => row({
  telemetryKm: 188000,
  telemetryObservedAt: '2026-09-28 09:00:00',
  telemetryProvider: 'wialon',
  telemetryUnit: 'U-10',
  telemetryDifference: 3000,
  telemetryStatus: 'ACEPTABLE',
  canAcceptTelemetry: true,
  ...overrides,
})

const telemetryButton = (wrapper) =>
  wrapper.findAll('button').find((b) => b.text().includes('Aceptar km'))

describe('ReadingControlPage · telemetría manual', () => {
  it('muestra el km de telemetría y ofrece aceptar solo cuando corresponde', () => {
    const wrapper = mountPage({ results: [telemetryRow()] })
    const text = wrapper.text()

    expect(text).toContain('188.000')
    expect(text).toContain('2026-09-28 09:00')
    expect(text).toContain('wialon')
    expect(text).toContain('Disponible para aceptar')
    expect(telemetryButton(wrapper)).toBeDefined()
  })

  it('oculta la acción cuando el operador no tiene permiso y explica el motivo', () => {
    const wrapper = mountPage({
      results: [telemetryRow()],
      telemetry: { enabled: false, reason: 'No tenés permiso para aceptar lecturas desde telemetría.' },
    })

    expect(telemetryButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('No tenés permiso para aceptar lecturas desde telemetría')
  })

  it('muestra el estado cuando la telemetría no es aceptable', () => {
    const wrapper = mountPage({
      results: [telemetryRow({ telemetryStatus: 'TELEMETRIA_MENOR', canAcceptTelemetry: false })],
    })

    expect(telemetryButton(wrapper)).toBeUndefined()
    expect(wrapper.text()).toContain('Telemetría menor')
  })

  it('pide confirmación con antes/después y envía solo equipmentId y CSRF', async () => {
    const fetchSpy = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ ok: true, message: 'Lectura aceptada desde telemetría: 188.000 km.', kilometers: 188000 }),
    })
    vi.stubGlobal('fetch', fetchSpy)

    const wrapper = mountPage({ results: [telemetryRow()] })
    await telemetryButton(wrapper).trigger('click')
    await flushPromises()

    expect(dialogText()).toContain('Aceptar lectura desde telemetría')
    expect(dialogText()).toContain('185.000')
    expect(dialogText()).toContain('188.000')
    expect(dialogText()).toContain('wialon')
    expect(dialogText()).toContain('+3.000 km')
    expect(dialogText()).toContain('Aceptar km de telemetría')

    await dialogButton('Aceptar km de telemetría').trigger('click')
    await flushPromises()

    const [url, options] = fetchSpy.mock.calls[0]
    expect(url).toBe('/mantenimiento/mantenimiento/lecturas/control/telemetria')
    expect(options.method).toBe('POST')
    const body = options.body
    expect(body.get('equipmentId')).toBe('10')
    expect(body.get('csrf_test')).toBe('tok-123')
    expect([...body.keys()]).not.toContain('kilometers')
    expect([...body.keys()]).not.toContain('telemetryKm')
  })

  it('confirma el éxito y quita el botón de esa fila', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ ok: true, message: 'Lectura aceptada desde telemetría: 188.000 km.' }),
    }))

    const wrapper = mountPage({ results: [telemetryRow()] })
    await telemetryButton(wrapper).trigger('click')
    await dialogButton('Aceptar km de telemetría').trigger('click')
    await flushPromises()

    expect(dialogEl()).toBeNull()
    expect(wrapper.text()).toContain('Lectura aceptada desde telemetría: 188.000 km.')
    expect(telemetryButton(wrapper)).toBeUndefined()
  })

  it('muestra el error del servidor sin cerrar el diálogo', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 422,
      json: async () => ({ ok: false, error: 'La telemetría marca menos kilómetros que la última lectura.' }),
    }))

    const wrapper = mountPage({ results: [telemetryRow()] })
    await telemetryButton(wrapper).trigger('click')
    await dialogButton('Aceptar km de telemetría').trigger('click')
    await flushPromises()

    expect(dialogEl()).not.toBeNull()
    expect(dialogText()).toContain('La telemetría marca menos kilómetros que la última lectura')
  })

  it('no envía nada al abrir la pantalla', async () => {
    const fetchSpy = vi.fn()
    vi.stubGlobal('fetch', fetchSpy)

    mountPage({ results: [telemetryRow()] })
    await flushPromises()

    expect(fetchSpy).not.toHaveBeenCalled()
  })
})
