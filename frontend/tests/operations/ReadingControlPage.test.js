import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import ReadingControlPage from '../../src/pages/operations/ReadingControlPage.vue'

const wrappers = []

const item = (equipmentId, equipmentCode) => ({
  equipmentId,
  equipmentCode,
  equipmentPlate: `AA${equipmentId}`,
  typeName: 'Camión',
  branchName: 'Central',
  driverName: 'Juan Pérez',
  driverPhone: '+54 9 3755 56-7158',
  hasDriver: true,
  hasValidPhone: true,
  canClaim: true,
  hasReading: true,
  lastKm: 180000,
  lastReadingAt: '2026-12-01 08:00:00',
  daysSinceLastReading: 14,
})

const dataFor = () => ({
  results: [item(1, 'CAM-01'), item(2, 'CAM-02')],
  routes: {
    index: '/mantenimiento/lecturas-control',
    claim: '/mantenimiento/lecturas-control/reclamar',
  },
  csrf: { name: 'csrf_test_name', hash: 'token-hash' },
  claim: { enabled: true, reason: null },
  telemetry: { enabled: false, reason: null },
  catalogs: { statusOptions: [], sortOptions: [], branches: [], types: [] },
  summary: { total: 2, sinLectura: 0, antiguos: 2, alDia: 0 },
  pagination: { page: 1, perPage: 25, total: 2, totalPages: 1 },
  filters: { q: '', branchId: '', typeId: '', filter: 'all', sort: 'age_asc' },
})

const render = () => {
  const wrapper = mount(ReadingControlPage, {
    props: { data: dataFor() },
    attachTo: document.body,
  })
  wrappers.push(wrapper)
  return wrapper
}

const openClaim = async (code) => {
  const button = document.body.querySelector(
    `button[aria-label="Reclamar por WhatsApp al chofer de ${code}"]`,
  )
  expect(button).not.toBeNull()
  button.click()
  await nextTick()
}

const dialog = () => document.body.querySelector(
  '[role="dialog"][aria-labelledby="reading-control-claim-title"]',
)

const confirmButton = () => {
  const buttons = Array.from(dialog().querySelectorAll('button'))
  return buttons.find((button) => button.textContent.includes('Enviar') || button.textContent.includes('Enviando'))
}

const sendClaim = async () => {
  confirmButton().click()
  await flushPromises()
  await nextTick()
}

const errorResponse = {
  ok: false,
  json: async () => ({ ok: false, error: 'El chofer no tiene un celular válido.' }),
}

afterEach(() => {
  wrappers.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

describe('ReadingControlPage', () => {
  it('muestra el error y rehabilita el botón cuando el servidor responde con error', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => errorResponse))
    render()
    await openClaim('CAM-01')

    expect(confirmButton().textContent).toContain('Enviar WhatsApp')
    await sendClaim()

    expect(document.body.textContent).toContain('El chofer no tiene un celular válido.')
    expect(confirmButton().textContent).toContain('Enviar WhatsApp')
    expect(confirmButton().textContent).not.toContain('Enviando…')
    expect(confirmButton().disabled).toBe(false)
  })

  it('muestra el error de red y rehabilita el botón cuando fetch rechaza', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new Error('Network down') }))
    render()
    await openClaim('CAM-01')

    await sendClaim()

    expect(document.body.textContent).toContain('No se pudo completar la solicitud. Revisá la conexión e intentá de nuevo.')
    expect(confirmButton().textContent).toContain('Enviar WhatsApp')
    expect(confirmButton().textContent).not.toContain('Enviando…')
    expect(confirmButton().disabled).toBe(false)
  })

  it('arranca limpio el reclamo de otro equipo tras un error', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => errorResponse))
    render()
    await openClaim('CAM-01')
    await sendClaim()

    expect(document.body.textContent).toContain('El chofer no tiene un celular válido.')

    const cancel = Array.from(dialog().querySelectorAll('button'))
      .find((button) => button.textContent.includes('Cancelar'))
    cancel.click()
    await nextTick()
    expect(dialog()).toBeNull()

    await openClaim('CAM-02')

    expect(confirmButton().textContent).toContain('Enviar WhatsApp')
    expect(confirmButton().textContent).not.toContain('Enviando…')
    expect(confirmButton().disabled).toBe(false)
    expect(document.body.textContent).not.toContain('El chofer no tiene un celular válido.')
  })

  it('cierra el modal y muestra el éxito cuando el servidor responde ok', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({
      ok: true,
      json: async () => ({ ok: true, message: 'Reclamo enviado por WhatsApp.' }),
    })))
    render()
    await openClaim('CAM-01')

    await sendClaim()

    expect(dialog()).toBeNull()
    expect(document.body.textContent).toContain('Reclamo enviado por WhatsApp.')
  })
})
