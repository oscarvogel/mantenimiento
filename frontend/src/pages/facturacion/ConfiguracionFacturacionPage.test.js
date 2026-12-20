import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ConfiguracionFacturacionPage from './ConfiguracionFacturacionPage.vue'

const data = (overrides = {}) => ({
  conexion: null,
  emisor: null,
  alicuotas: [],
  ambientes: ['homologacion', 'produccion'],
  condicionesIva: {
    1: 'Responsable Inscripto',
    4: 'Exento',
    5: 'Consumidor Final',
    6: 'Monotributo',
  },
  tiposDocumento: { 80: 'CUIT', 96: 'DNI', 99: 'Otro' },
  old: {},
  urls: {
    conexion: '/mantenimiento/facturacion/configuracion/conexion',
    emisor: '/mantenimiento/facturacion/configuracion/emisor',
    alicuotas: '/mantenimiento/facturacion/configuracion/alicuotas',
    portal: '/inicio',
  },
  csrf: { name: 'csrf_test_name', hash: 'hash' },
  ...overrides,
})

const conexionGuardada = {
  id: 3,
  base_url: 'https://portal.example.test',
  ambiente: 'produccion',
  timeout_segundos: 45,
  cuit_emisor: '20233472035',
  activo: true,
  tiene_api_key: true,
  actualizado_en: '2026-12-20 09:30:00',
}

describe('página de configuración de facturación', () => {
  it('sin datos avisa que falta la conexión, el emisor y las alícuotas, y pide la clave', () => {
    const wrapper = mount(ConfiguracionFacturacionPage, { props: { data: data() } })

    expect(wrapper.get('[data-testid="conexion-sin-datos"]').text()).toContain('Todavía no hay conexión configurada')
    expect(wrapper.get('[data-testid="emisor-sin-datos"]').text()).toContain('el PDF y el QR fiscal quedan incompletos')
    expect(wrapper.get('[data-testid="alicuotas-sin-datos"]').text()).toContain('no se puede emitir sin alícuotas')

    const apiKey = wrapper.get('[data-testid="conexion-api-key"]')
    expect(apiKey.attributes('type')).toBe('password')
    expect(apiKey.attributes('autocomplete')).toBe('new-password')
    expect(apiKey.element.value).toBe('')
    expect(apiKey.attributes('required')).toBeDefined()
  })

  it('con clave guardada nunca la rellena, advierte producción y deja conservarla vacía', async () => {
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    expect(wrapper.get('[data-testid="conexion-estado"]').text()).toContain('clave configurada')
    expect(wrapper.text()).toContain('Clave configurada — dejala vacía para conservar la actual')

    const apiKey = wrapper.get('[data-testid="conexion-api-key"]')
    expect(apiKey.element.value).toBe('')
    expect(apiKey.attributes('required')).toBeUndefined()

    expect(wrapper.get('[data-testid="conexion-url"]').element.value).toBe('https://portal.example.test')
    expect(wrapper.get('[data-testid="conexion-cuit"]').element.value).toBe('20233472035')
    expect(wrapper.get('[data-testid="conexion-produccion-aviso"]').text()).toContain('ambiente de producción')

    await wrapper.get('[data-testid="conexion-ambiente"]').setValue('homologacion')
    expect(wrapper.find('[data-testid="conexion-produccion-aviso"]').exists()).toBe(false)
  })

  it('el input recordado tras un error no rellena la clave tipeada', () => {
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: {
        data: data({
          conexion: conexionGuardada,
          old: {
            conexion: {
              base_url: 'https://portal.ejemplo.test',
              ambiente: 'homologacion',
              api_key: 'clave-que-no-debe-volver',
            },
          },
        }),
      },
    })

    expect(wrapper.get('[data-testid="conexion-api-key"]').element.value).toBe('')
    expect(wrapper.get('[data-testid="conexion-url"]').element.value).toBe('https://portal.ejemplo.test')
  })

  it('precarga el emisor fiscal y ofrece las condiciones de IVA del payload', () => {
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: {
        data: data({
          emisor: {
            cuit: '20233472035',
            razon_social: 'Empresa Ejemplo S.A.',
            nombre_fantasia: 'Ejemplo',
            domicilio: 'Concepción del Uruguay 2064',
            localidad: 'Oberá',
            provincia: 'Misiones',
            codigo_postal: '3360',
            condicion_iva_id: 6,
            ingresos_brutos: null,
            inicio_actividades: '2009-07-01',
          },
        }),
      },
    })

    expect(wrapper.find('[data-testid="emisor-sin-datos"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="emisor-cuit"]').element.value).toBe('20233472035')
    expect(wrapper.get('[data-testid="emisor-condicion-iva"]').element.value).toBe('6')
    expect(wrapper.get('[data-testid="emisor-condicion-iva"]').text()).toContain('Monotributo')
  })

  it('lista las alícuotas activas con nombre y porcentaje', () => {
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: {
        data: data({
          alicuotas: [
            { id: 1, codigo_arca: 5, nombre: 'IVA 21%', porcentaje: '21.000' },
            { id: 2, codigo_arca: 3, nombre: 'IVA 0%', porcentaje: '0.000' },
          ],
        }),
      },
    })

    expect(wrapper.find('[data-testid="alicuotas-sin-datos"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('IVA 21%')
    expect(wrapper.text()).toContain('21 %')
    expect(wrapper.get('[data-testid="alicuotas-cargar"]').text()).toContain('Cargar alícuotas estándar de ARCA')
    expect(wrapper.get('[data-testid="conexion-form"]').element.action).toContain('/configuracion/conexion')
    expect(wrapper.get('[data-testid="emisor-form"]').element.action).toContain('/configuracion/emisor')
    expect(wrapper.get('[data-testid="alicuotas-form"]').element.action).toContain('/configuracion/alicuotas')
  })
})
