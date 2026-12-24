import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import EmployeesIndexPage from './EmployeesIndexPage.vue'

const baseData = (overrides = {}) => ({
  employees: [{
    id: 5,
    firstName: 'Ana',
    lastName: 'Alvarez',
    fullName: 'Ana Alvarez',
    document: '30000005',
    cuil: null,
    employeeNumber: 'L5',
    phone: null,
    email: null,
    hiredAt: null,
    notes: null,
    hasPhoto: false,
    photoUrl: null,
    active: true,
    terminatedAt: null,
    terminationReason: null,
    importedIncomplete: false,
    updateUrl: '/mantenimiento/empleados/5',
    terminateUrl: '/mantenimiento/empleados/5/baja',
    historyUrl: '/mantenimiento/empleados?chofer_id=5#historial-asignaciones',
    driverAccountUrl: '/viajes/cuentas-choferes/5',
    expirations: [],
  }],
  assignmentHistory: [],
  employeeCatalog: [],
  filters: { q: '', status: 'activos' },
  historyFilters: { employeeId: '', equipment: '', from: '', to: '', status: 'todas' },
  expirationTypes: [],
  expirationRoutes: { create: '/mantenimiento/vencimientos' },
  canEdit: false,
  canViewDriverAccounts: true,
  routes: { index: '/mantenimiento/empleados', create: '/mantenimiento/empleados' },
  csrf: { name: 'csrf', hash: 'x' },
  ...overrides,
})

describe('EmployeesIndexPage · enlace Ver cuenta', () => {
  it('muestra Ver cuenta en los choferes cuando el servidor lo habilita', () => {
    const wrapper = mount(EmployeesIndexPage, { props: { data: baseData() } })

    const links = wrapper.findAll('[data-testid="employee-driver-account"], [data-testid="employee-driver-account-mobile"]')
    expect(links.length).toBeGreaterThan(0)
    for (const link of links) {
      expect(link.text()).toBe('Ver cuenta')
      expect(link.attributes('href')).toBe('/viajes/cuentas-choferes/5')
    }
  })

  it('no muestra Ver cuenta cuando el servidor no lo habilita', () => {
    const wrapper = mount(EmployeesIndexPage, {
      props: { data: baseData({ canViewDriverAccounts: false, employees: [{ ...baseData().employees[0], driverAccountUrl: null }] }) },
    })

    expect(wrapper.find('[data-testid="employee-driver-account"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="employee-driver-account-mobile"]').exists()).toBe(false)
  })
})
