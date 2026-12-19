import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ExpirationsIndexPage from './ExpirationsIndexPage.vue'

const baseData = () => ({
  csrf: { name: 'csrf_test', hash: 'HASH123' },
  canSeeEquipment: true,
  canSeeEmployees: true,
  canEditEquipment: true,
  canEditEmployees: true,
  canManageTypes: true,
  routes: {
    index: '/mantenimiento/vencimientos',
    types: '/mantenimiento/maestros/vencimientos',
  },
  items: [],
  branches: [
    { id: 1, name: 'TSA Argentina' },
    { id: 2, name: 'TSA Brasil' },
  ],
  expirationTypes: [
    { id: 11, name: 'CRVL', appliesTo: 'EQUIPO', active: true },
    { id: 12, name: 'VTV / ITV', appliesTo: 'EQUIPO', active: true },
  ],
  summary: { total: 0, overdue: 0, next7: 0, next30: 0 },
  filters: {
    subject: 'EQUIPO',
    status: '30',
    branchId: 2,
    expirationTypeId: 11,
    q: '',
  },
})

describe('ExpirationsIndexPage', () => {
  it('las píldoras filtran por estado, marcan la activa y conservan los demás filtros', () => {
    const data = { ...baseData(), summary: { total: 9, overdue: 2, next7: 3, next30: 5 } }
    const nav = mount(ExpirationsIndexPage, { props: { data } }).get('nav[aria-label="Vencimientos por estado"]')

    expect(nav.findAll('a').map((chip) => chip.text())).toEqual(['Todos 9', 'Vencidos 2', 'Próximos 7 días 3', 'Próximos 30 días 5'])
    const active = nav.get('a[aria-current="true"]')
    expect(active.text()).toBe('Próximos 30 días 5')
    expect(active.attributes('href')).toBe('/mantenimiento/vencimientos?tipo=EQUIPO&tipo_vencimiento_id=11&sucursal_id=2&estado=30')
    expect(nav.get('a').attributes('href')).toBe('/mantenimiento/vencimientos?tipo=EQUIPO&tipo_vencimiento_id=11&sucursal_id=2')
  })

  it('separa el sujeto del tipo de documentación y conserva la selección', () => {
    const wrapper = mount(ExpirationsIndexPage, { props: { data: baseData() } })

    const subject = wrapper.find('#expiration-subject')
    const documentation = wrapper.find('#expiration-document-type')

    expect(subject.exists()).toBe(true)
    expect(documentation.exists()).toBe(true)
    expect(subject.attributes('name')).toBe('tipo')
    expect(documentation.attributes('name')).toBe('tipo_vencimiento_id')
    expect(subject.element.value).toBe('EQUIPO')
    expect(documentation.element.value).toBe('11')
    expect(documentation.findAll('option').map((option) => option.text())).toEqual([
      'Todos los documentos',
      'CRVL',
      'VTV / ITV',
    ])
  })

  it('muestra fechas día/mes/año y permite corregirlas desde el listado', async () => {
    const data = baseData()
    data.items = [{
      id: 42,
      subjectType: 'EQUIPO',
      subjectName: 'AF117ZK',
      subjectSubtitle: 'Equipo / móvil',
      typeName: 'VTV / ITV',
      expiresAt: '2027-10-12',
      issuedAt: '2026-10-12',
      daysUntil: 364,
      status: 'VIGENTE',
      branchName: 'TSA Argentina',
      documentNumber: '',
      notes: '',
      updateUrl: '/mantenimiento/vencimientos/42',
      renewUrl: '/mantenimiento/vencimientos/42/renovar',
      detailUrl: '/mantenimiento/equipos/7',
    }]

    const wrapper = mount(ExpirationsIndexPage, { props: { data } })

    expect(wrapper.text()).toContain('12/10/2027')
    const editButton = wrapper.findAll('button').find((button) => button.text().trim() === 'Editar')
    expect(editButton).toBeTruthy()
    await editButton.trigger('click')

    expect(document.body.querySelector('#edit-expiration-date')?.value).toBe('12/10/2027')
  })

  it('oculta la edición cuando el usuario no tiene permiso sobre el equipo', () => {
    const data = baseData()
    data.canEditEquipment = false
    data.items = [{
      id: 42,
      subjectType: 'EQUIPO',
      subjectName: 'AF117ZK',
      subjectSubtitle: 'Equipo / móvil',
      typeName: 'VTV / ITV',
      expiresAt: '2027-10-12',
      daysUntil: 364,
      status: 'VIGENTE',
      branchName: 'TSA Argentina',
      documentNumber: '',
      notes: '',
      updateUrl: '/mantenimiento/vencimientos/42',
      renewUrl: '/mantenimiento/vencimientos/42/renovar',
      detailUrl: '/mantenimiento/equipos/7',
    }]

    const wrapper = mount(ExpirationsIndexPage, { props: { data } })

    expect(wrapper.findAll('button').some((button) => button.text().trim() === 'Editar')).toBe(false)
  })

  it('muestra las regularizaciones pendientes con advertencias y acciones de revisión', () => {
    const data = baseData()
    data.regularizations = [{
      id: 9,
      equipment: 'CAM-01 · HWW968',
      typeName: 'VTV / ITV',
      currentExpiresAt: '2026-11-27',
      proposedExpiresAt: '2027-12-02',
      issuedAt: '2026-12-02',
      documentNumber: 'RTO-1',
      driverName: 'Juan Pérez',
      proposedOn: '2026-11-27',
      warnings: ['La patente leída en la foto (ZZZ999) no coincide con la del equipo (HWW968).'],
      conditionalDeadline: '2027-01-02',
      hasAttachment: true,
      attachmentUrl: '/mantenimiento/vencimientos/regularizaciones/9/adjunto',
      approveUrl: '/mantenimiento/vencimientos/regularizaciones/9/aprobar',
      rejectUrl: '/mantenimiento/vencimientos/regularizaciones/9/rechazar',
    }]

    const wrapper = mount(ExpirationsIndexPage, { props: { data } })

    expect(wrapper.text()).toContain('Regularizaciones pendientes')
    expect(wrapper.text()).toContain('CAM-01 · HWW968')
    expect(wrapper.text()).toContain('27/11/2026')
    expect(wrapper.text()).toContain('02/12/2027')
    expect(wrapper.text()).toContain('ZZZ999')
    expect(wrapper.text()).toContain('02/01/2027')

    const attachment = wrapper.findAll('a').find((link) => link.text().trim() === 'Ver foto del comprobante')
    expect(attachment?.attributes('href')).toBe('/mantenimiento/vencimientos/regularizaciones/9/adjunto')

    const forms = wrapper.findAll('form')
    expect(forms.some((form) => form.attributes('action') === '/mantenimiento/vencimientos/regularizaciones/9/aprobar')).toBe(true)
    const rejectForm = forms.find((form) => form.attributes('action') === '/mantenimiento/vencimientos/regularizaciones/9/rechazar')
    expect(rejectForm).toBeTruthy()
    const motivo = rejectForm.find('input[name="motivo"]')
    expect(motivo.exists()).toBe(true)
    expect(motivo.attributes()).toHaveProperty('required')
  })

  it('oculta la revisión de regularizaciones sin permiso de edición de equipos', () => {
    const data = baseData()
    data.canEditEquipment = false
    data.regularizations = [{
      id: 9,
      equipment: 'CAM-01',
      typeName: 'VTV / ITV',
      currentExpiresAt: '2026-11-27',
      proposedExpiresAt: '2027-12-02',
      warnings: [],
      hasAttachment: false,
    }]

    const wrapper = mount(ExpirationsIndexPage, { props: { data } })

    expect(wrapper.text()).not.toContain('Regularizaciones pendientes')
  })
})
