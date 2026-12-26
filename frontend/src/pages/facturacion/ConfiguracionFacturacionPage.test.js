import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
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
    probar: '/mantenimiento/facturacion/configuracion/probar',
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

const control = (clave, titulo, estado, mensaje) => ({ clave, titulo, estado, mensaje })

const resultadoOk = (overrides = {}) => ({
  titulo: 'Todo listo para facturar',
  estado: 'ok',
  ambiente: 'produccion',
  ambiente_label: 'Producción (facturas reales)',
  controles: [
    control('conexion', 'Conexión guardada', 'ok', 'La conexión está guardada.'),
    control('portal', 'Portal Vogel', 'ok', 'El Portal Vogel respondió.'),
    control('clave', 'Clave de API', 'ok', 'El Portal aceptó la clave.'),
    control('empresa', 'Empresa, servicio y ambiente', 'ok', 'La empresa está habilitada.'),
    control('certificado', 'Certificado y ARCA', 'ok', 'El certificado está vigente.'),
    control('emisor', 'Datos del emisor', 'ok', 'Los datos del emisor están cargados.'),
    control('alicuotas', 'Alícuotas de IVA', 'ok', 'Hay alícuotas activas.'),
  ],
  nota: 'No se emitió ninguna factura. La habilitación de cada punto de venta y tipo de comprobante la confirma ARCA al emitir.',
  ...overrides,
})

const respuestaJson = (payload, status = 200) => ({
  ok: status >= 200 && status < 300,
  status,
  headers: { get: (nombre) => (nombre.toLowerCase() === 'content-type' ? 'application/json; charset=utf-8' : null) },
  json: async () => payload,
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('probar conexión en la página de configuración de facturación', () => {
  it('muestra el botón secundario type=button y lo deshabilita sin conexión guardada', () => {
    const sinConexion = mount(ConfiguracionFacturacionPage, { props: { data: data() } })
    const botonSin = sinConexion.get('[data-testid="conexion-probar"]')
    expect(botonSin.attributes('type')).toBe('button')
    expect(botonSin.attributes('disabled')).toBeDefined()
    expect(botonSin.text()).toBe('Probar conexión')

    const conConexion = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })
    const botonCon = conConexion.get('[data-testid="conexion-probar"]')
    expect(botonCon.attributes('type')).toBe('button')
    expect(botonCon.attributes('disabled')).toBeUndefined()
  })

  it('si el formulario de conexión tiene cambios sin guardar avisa y no llama', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    await wrapper.get('[data-testid="conexion-url"]').setValue('https://portal.nuevo.example.test')
    await wrapper.get('[data-testid="conexion-probar"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="conexion-probar-aviso"]').text())
      .toBe('Guardá los cambios antes de probar: se comprueba lo último guardado.')
    expect(fetchMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="conexion-resultado"]').exists()).toBe(false)
  })

  it('al avisar cambios sin guardar oculta el resultado y el error de la prueba anterior', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(respuestaJson(resultadoOk()))
      .mockResolvedValueOnce(respuestaJson({ error: 'No se pudo completar la prueba de conexión.' }, 500))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })
    const boton = wrapper.get('[data-testid="conexion-probar"]')
    const url = wrapper.get('[data-testid="conexion-url"]')

    // Primera prueba: queda un resultado a la vista.
    await boton.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="conexion-resultado"]').exists()).toBe(true)

    // Cambio sin guardar: aparece el aviso y el resultado anterior desaparece.
    await url.setValue('https://portal.nuevo.example.test')
    await boton.trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="conexion-probar-aviso"]').text())
      .toBe('Guardá los cambios antes de probar: se comprueba lo último guardado.')
    expect(wrapper.find('[data-testid="conexion-resultado"]').exists()).toBe(false)
    expect(fetchMock).toHaveBeenCalledTimes(1)

    // Se revierte el cambio y la prueba falla: queda un error a la vista.
    await url.setValue('https://portal.example.test')
    await boton.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="conexion-probar-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="conexion-probar-aviso"]').exists()).toBe(false)

    // Otro cambio sin guardar: el aviso también oculta el error anterior.
    await url.setValue('https://portal.nuevo.example.test')
    await boton.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="conexion-probar-aviso"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="conexion-probar-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="conexion-resultado"]').exists()).toBe(false)
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })

  it('una clave tipeada también cuenta como cambio sin guardar', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    await wrapper.get('[data-testid="conexion-api-key"]').setValue('clave-nueva-sin-guardar')
    await wrapper.get('[data-testid="conexion-probar"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="conexion-probar-aviso"]').text())
      .toContain('Guardá los cambios antes de probar')
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('muestra Probando…, evita el doble clic y reemplaza el resultado al terminar la segunda prueba', async () => {
    let resolver
    const fetchMock = vi.fn(() => new Promise((resolve) => {
      resolver = resolve
    }))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    const boton = wrapper.get('[data-testid="conexion-probar"]')
    await boton.trigger('click')
    await wrapper.vm.$nextTick()

    expect(boton.text()).toBe('Probando…')
    expect(boton.attributes('disabled')).toBeDefined()
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock.mock.calls[0][0]).toBe('/mantenimiento/facturacion/configuracion/probar')
    expect(fetchMock.mock.calls[0][1]).toMatchObject({
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })

    // Segundo clic mientras corre: no dispara otra llamada.
    await boton.trigger('click')
    expect(fetchMock).toHaveBeenCalledTimes(1)

    resolver(respuestaJson(resultadoOk()))
    await flushPromises()

    const panel = wrapper.get('[data-testid="conexion-resultado"]')
    expect(panel.attributes('role')).toBe('status')
    expect(panel.get('[data-testid="conexion-resultado-titulo"]').text()).toBe('Todo listo para facturar')
    expect(panel.get('[data-testid="conexion-ambiente"]').text()).toBe('Producción (facturas reales)')
    expect(panel.get('[data-testid="conexion-control-conexion"]').text()).toContain('Conexión guardada')
    expect(panel.get('[data-testid="conexion-control-conexion"]').text()).toContain('Correcto')
    expect(panel.get('[data-testid="conexion-control-conexion"]').text()).toContain('✔')
    expect(panel.get('[data-testid="conexion-nota"]').text())
      .toBe('No se emitió ninguna factura. La habilitación de cada punto de venta y tipo de comprobante la confirma ARCA al emitir.')
    expect(boton.text()).toBe('Probar conexión')
    expect(boton.attributes('disabled')).toBeUndefined()

    // Segunda prueba: el resultado nuevo reemplaza al anterior.
    fetchMock.mockResolvedValueOnce(respuestaJson(resultadoOk({
      titulo: 'La conexión funciona, con observaciones',
      estado: 'aviso',
      ambiente_label: 'Homologación (pruebas)',
      controles: [control('portal', 'Portal Vogel', 'aviso', 'ARCA no respondió a tiempo.')],
    })))
    await boton.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(2)
    const nuevoPanel = wrapper.get('[data-testid="conexion-resultado"]')
    expect(nuevoPanel.get('[data-testid="conexion-resultado-titulo"]').text())
      .toBe('La conexión funciona, con observaciones')
    expect(nuevoPanel.get('[data-testid="conexion-ambiente"]').text()).toBe('Homologación (pruebas)')
    expect(wrapper.text()).not.toContain('Todo listo para facturar')
    expect(nuevoPanel.get('[data-testid="conexion-control-portal"]').text()).toContain('Aviso')
  })

  it('muestra el resultado con errores, ícono y texto en cada control', async () => {
    const fetchMock = vi.fn(async () => respuestaJson(resultadoOk({
      titulo: 'Hay algo que corregir',
      estado: 'error',
      nota: null,
      controles: [
        control('conexion', 'Conexión guardada', 'ok', 'La conexión está guardada.'),
        control('portal', 'Portal Vogel', 'error', 'La dirección no corresponde al Portal Vogel. Revisá la URL base.'),
        control('emisor', 'Datos del emisor', 'aviso', 'Cargá el CUIT del certificado emisor.'),
        control('alicuotas', 'Alícuotas de IVA', 'sin_comprobar', 'No se comprobó.'),
      ],
    })))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    await wrapper.get('[data-testid="conexion-probar"]').trigger('click')
    await flushPromises()

    const panel = wrapper.get('[data-testid="conexion-resultado"]')
    expect(panel.get('[data-testid="conexion-resultado-titulo"]').text()).toBe('Hay algo que corregir')
    const portal = panel.get('[data-testid="conexion-control-portal"]')
    expect(portal.text()).toContain('Error')
    expect(portal.text()).toContain('✕')
    expect(portal.text()).toContain('La dirección no corresponde al Portal Vogel')
    const emisor = panel.get('[data-testid="conexion-control-emisor"]')
    expect(emisor.text()).toContain('Aviso')
    expect(emisor.text()).toContain('!')
    const alicuotas = panel.get('[data-testid="conexion-control-alicuotas"]')
    expect(alicuotas.text()).toContain('Sin comprobar')
    expect(alicuotas.text()).toContain('…')
    expect(wrapper.find('[data-testid="conexion-nota"]').exists()).toBe(false)
  })

  it('si la respuesta no es JSON avisa que la sesión pudo vencer y ofrece reintentar', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        headers: { get: () => 'text/html; charset=utf-8' },
        json: async () => ({ html: 'login' }),
      })
      .mockResolvedValueOnce(respuestaJson(resultadoOk()))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    await wrapper.get('[data-testid="conexion-probar"]').trigger('click')
    await flushPromises()

    const error = wrapper.get('[data-testid="conexion-probar-error"]')
    expect(error.text()).toContain('sesión')
    expect(wrapper.find('[data-testid="conexion-resultado"]').exists()).toBe(false)
    const reintentar = wrapper.get('[data-testid="conexion-probar-reintentar"]')
    expect(reintentar.attributes('type')).toBe('button')

    await reintentar.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="conexion-probar-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="conexion-resultado"]').text()).toContain('Todo listo para facturar')
  })

  it('si la llamada falla por red muestra un mensaje claro con reintentar', async () => {
    const fetchMock = vi.fn().mockRejectedValueOnce(new Error('Network error'))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    await wrapper.get('[data-testid="conexion-probar"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="conexion-probar-error"]').text()).toContain('No se pudo contactar el servidor')
    expect(wrapper.find('[data-testid="conexion-probar-reintentar"]').exists()).toBe(true)
  })
  it('muestra el error del servidor cuando responde JSON con 500 y permite reintentar', async () => {
    const fetchMock = vi.fn(async () => respuestaJson({ error: 'No se pudo completar la prueba de conexión.' }, 500))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ConfiguracionFacturacionPage, {
      props: { data: data({ conexion: conexionGuardada }) },
    })

    await wrapper.get('[data-testid="conexion-probar"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="conexion-probar-error"]').text())
      .toContain('No se pudo completar la prueba de conexión.')
    expect(wrapper.find('[data-testid="conexion-probar-reintentar"]').exists()).toBe(true)
  })
})
