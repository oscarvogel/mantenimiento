import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ComprobanteFichaPage from './ComprobanteFichaPage.vue'

const data = (overrides = {}) => ({
  id: 2,
  tipo_label: 'Factura C',
  numero_visible: '00000104',
  fecha: '2026-12-11',
  estado: 'AUTORIZADO',
  cae: '86501158195563',
  cae_vencimiento: '2026-12-21',
  moneda: 'PES',
  cotizacion: '1.0000',
  cliente: { nombre: 'Acme S.A.' },
  renglones: [],
  historial: [],
  puedeReimprimir: true,
  reimpresionDisponible: true,
  avisoReimpresion: null,
  links: { list: '/mantenimiento/facturacion', base: '/mantenimiento/facturacion/', portal: '/inicio' },
  csrf: { name: 'csrf_test_name', hash: 'hash' },
  ...overrides,
})

describe('ficha de comprobante', () => {
  it('muestra el enlace de reimpresión solo para un autorizado', () => {
    const wrapper = mount(ComprobanteFichaPage, { props: { data: data() } })

    const link = wrapper.get('[data-testid="reimprimir"]')
    expect(link.attributes('href')).toBe('/mantenimiento/facturacion/2/imprimir')
    expect(link.text()).toContain('Reimprimir PDF')
    expect(wrapper.find('[data-testid="aviso-reimpresion"]').exists()).toBe(false)
  })

  it('explica por qué no se puede reimprimir un rechazado', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'RECHAZADO',
          cae: null,
          reimpresionDisponible: false,
          avisoReimpresion: 'Solo se puede reimprimir un comprobante autorizado por ARCA, con número y CAE.',
        }),
      },
    })

    expect(wrapper.find('[data-testid="reimprimir"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="aviso-reimpresion"]').text()).toContain('Solo se puede reimprimir')
  })

  it('no ofrece reimpresión sin el permiso', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          puedeReimprimir: false,
          reimpresionDisponible: false,
          avisoReimpresion: 'No tenés permiso para reimprimir comprobantes de venta.',
        }),
      },
    })

    expect(wrapper.find('[data-testid="reimprimir"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="aviso-reimpresion"]').text()).toContain('No tenés permiso')
  })

  it('muestra sin número cuando el comprobante no fue autorizado', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'RECHAZADO',
          numero_visible: 'Sin número',
          cae: null,
          reimpresionDisponible: false,
        }),
      },
    })

    expect(wrapper.text()).toContain('Sin número')
    expect(wrapper.text()).not.toContain('Borrador')
  })

  it('muestra el período del servicio, el vencimiento de pago y la moneda con su nombre', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          fecha_servicio_desde: '2026-12-01',
          fecha_servicio_hasta: '2026-12-31',
          fecha_vencimiento_pago: '2027-01-15',
        }),
      },
    })

    expect(wrapper.get('[data-testid="ficha-periodo-servicio"]').text()).toBe('01/12/2026 – 31/12/2026')
    expect(wrapper.get('[data-testid="ficha-vencimiento-pago"]').text()).toBe('15/01/2027')
    expect(wrapper.text()).toContain('Pesos')
  })

  it('renderiza la descripción y las observaciones con formato como DOM seguro', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          observaciones: '<strong>Conforme</strong> <em>nota</em>',
          renglones: [{
            id: 1,
            secuencia: 1,
            descripcion: '<strong>Servicio</strong> <span style="font-size:18px">grande</span><br>segunda línea',
            cantidad: '1.0000',
            precio_unitario: '100.0000',
            alicuota_nombre: 'IVA 0%',
            alicuota_porcentaje: '0.000',
            importe: '100.00',
          }],
        }),
      },
    })

    const strongs = wrapper.findAll('strong')
    expect(strongs.some((el) => el.text() === 'Servicio')).toBe(true)
    expect(strongs.some((el) => el.text() === 'Conforme')).toBe(true)
    expect(wrapper.find('em').text()).toBe('nota')
    expect(wrapper.find('span[style*="font-size"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('segunda línea')
  })

  it('neutraliza script e img con onerror en descripción y observaciones', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          observaciones: '<script>alert(1)</script><img src=x onerror=alert(1)>Visible',
          renglones: [{
            id: 1,
            secuencia: 1,
            descripcion: '<script>alert(2)</script><a href="javascript:alert(3)" onclick="x()">Texto</a>',
            cantidad: '1.0000',
            precio_unitario: '100.0000',
            alicuota_nombre: 'IVA 0%',
            alicuota_porcentaje: '0.000',
            importe: '100.00',
          }],
        }),
      },
    })

    expect(wrapper.find('script').exists()).toBe(false)
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.find('a[href*="javascript"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('alert')
    expect(wrapper.text()).toContain('Visible')
    expect(wrapper.text()).toContain('Texto')
  })

  it('muestra las observaciones junto con un resultado de ARCA', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'RECHAZADO',
          cae: null,
          reimpresionDisponible: false,
          observaciones: '<u>Nota del usuario</u>',
          resultado: { titulo: 'ARCA rechazó el comprobante', detalle: 'Detalle de ARCA', codigo: '10016' },
          historial: [{ id: 1, estado: 'RECHAZADO', codigo: '10016', detalle: 'Detalle de ARCA', fecha: '2026-12-11 10:00:00' }],
        }),
      },
    })

    expect(wrapper.text()).toContain('Nota del usuario')
    expect(wrapper.text()).toContain('Detalle de ARCA')
    expect(wrapper.find('u').text()).toBe('Nota del usuario')
  })

  it('los renglones vacíos no rompen la ficha', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          observaciones: '<br><strong> </strong>',
          renglones: [{
            id: 1,
            secuencia: 1,
            descripcion: '',
            cantidad: '1.0000',
            precio_unitario: '100.0000',
            alicuota_nombre: 'IVA 0%',
            alicuota_porcentaje: '0.000',
            importe: '100.00',
          }],
        }),
      },
    })

    expect(wrapper.text()).toContain('Renglones')
  })

  it('no repite el detalle del rechazo en el historial', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'RECHAZADO',
          cae: null,
          reimpresionDisponible: false,
          resultado: { titulo: 'ARCA rechazó el comprobante', detalle: 'El comprobante no cumple los requisitos.', codigo: '10016' },
          historial: [{ id: 1, estado: 'RECHAZADO', codigo: '10016', detalle: 'El comprobante no cumple los requisitos.', fecha: '2026-12-11 10:00:00' }],
        }),
      },
    })

    expect(wrapper.text().match(/El comprobante no cumple los requisitos\./g)).toHaveLength(1)
    expect(wrapper.text()).toContain('Código 10016')
  })

  it('muestra el bloque de exportación y los datos de exportación de los renglones', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          tipo_label: 'Factura E',
          moneda: 'DOL',
          cotizacion: '1191.7390',
          exportacion: {
            tipo_expo: 1,
            tipo_expo_label: 'Bienes',
            dst_cmp: 5,
            dst_cmp_nombre: 'Paraguay',
            domicilio_cliente: 'Av. Siempre Viva 123',
            cuit_pais_cliente: '80012345678',
            id_impositivo: 'RUC-99',
            forma_pago: 'Transferencia bancaria',
            incoterms: 'FOB',
            incoterms_ds: 'Free On Board',
            idioma_cbte: 2,
            idioma_label: 'Inglés',
            fecha_pago: '2026-12-20',
            permiso_existente: 'N',
          },
          renglones: [{
            id: 1,
            secuencia: 1,
            descripcion: 'Mercadería de exportación',
            cantidad: '2.0000',
            precio_unitario: '100.0000',
            alicuota_nombre: 'IVA 0%',
            alicuota_porcentaje: '0.000',
            importe: '190.00',
            umed: 7,
            codigo_exportacion: 'EXPO-01',
            bonificacion: '10.00',
          }],
        }),
      },
    })

    expect(wrapper.get('[data-testid="ficha-exportacion"]').text()).toContain('Exportación')
    expect(wrapper.get('[data-testid="ficha-exportacion-tipo"]').text()).toBe('Bienes')
    expect(wrapper.get('[data-testid="ficha-exportacion-pais"]').text()).toBe('Paraguay · código 5')
    expect(wrapper.get('[data-testid="ficha-exportacion-domicilio"]').text()).toBe('Av. Siempre Viva 123')
    expect(wrapper.get('[data-testid="ficha-exportacion-identificador"]').text()).toBe('CUIT país 80012345678 · ID impositivo RUC-99')
    expect(wrapper.get('[data-testid="ficha-exportacion-forma-pago"]').text()).toBe('Transferencia bancaria')
    expect(wrapper.get('[data-testid="ficha-exportacion-incoterm"]').text()).toBe('FOB · Free On Board')
    expect(wrapper.get('[data-testid="ficha-exportacion-idioma"]').text()).toBe('Inglés')
    expect(wrapper.get('[data-testid="ficha-exportacion-fecha-pago"]').text()).toBe('20/12/2026')
    expect(wrapper.get('[data-testid="ficha-exportacion-permiso"]').text()).toBe('N')
    expect(wrapper.text()).toContain('Unidad 7')
    expect(wrapper.text()).toContain('Código EXPO-01')
    expect(wrapper.text()).toContain('Bonificación USD 10,00')
  })

  it('en pendiente no recibido ofrece reintentar y descartar con motivo obligatorio', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'PENDIENTE',
          cae: null,
          puedeConsultar: true,
          puedeReintentar: true,
          puedeDescartar: true,
          codigo_resultado: 'NO_RECIBIDA',
          ambiente: 'produccion',
          imp_total: '121.00',
          reimpresionDisponible: false,
          resultado: { titulo: 'La emisión quedó pendiente', detalle: 'El portal no tiene el comprobante.', codigo: 'NO_RECIBIDA' },
        }),
      },
    })

    expect(wrapper.get('[data-testid="pendiente-mensaje"]').text()).toBe('La factura no llegó a ARCA. Podés reintentarla o descartarla.')
    const reintentar = wrapper.get('[data-testid="reintentar-emision"]')
    expect(reintentar.attributes('action')).toBe('/mantenimiento/facturacion/2/reintentar')
    expect(reintentar.attributes('data-confirm')).toBeDefined()
    const confirmacion = reintentar.attributes('data-confirm-text')
    expect(confirmacion).toContain('Factura C')
    expect(confirmacion).toContain('Acme S.A.')
    expect(confirmacion).toContain('ARS 121,00')
    expect(confirmacion).toContain('producción')
    expect(confirmacion).toContain('factura real')

    const descartar = wrapper.get('[data-testid="descartar-form"]')
    expect(descartar.attributes('action')).toBe('/mantenimiento/facturacion/2/descartar')
    const motivo = wrapper.get('[data-testid="descartar-motivo"]')
    expect(motivo.attributes('name')).toBe('motivo')
    expect(motivo.attributes('required')).toBeDefined()
    expect(motivo.attributes('minlength')).toBe('5')
    expect(motivo.attributes('maxlength')).toBe('255')
  })

  it('en pendiente incierto avisa que ARCA pudo autorizar y no ofrece descartar', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'PENDIENTE',
          cae: null,
          puedeConsultar: true,
          puedeReintentar: true,
          puedeDescartar: false,
          codigo_resultado: 'EMISION_INCIERTA',
          ambiente: 'homologacion',
          reimpresionDisponible: false,
          resultado: { titulo: 'La emisión quedó pendiente', detalle: 'ARCA pudo haberla autorizado.', codigo: 'EMISION_INCIERTA' },
        }),
      },
    })

    expect(wrapper.get('[data-testid="pendiente-mensaje"]').text()).toBe(
      'ARCA pudo haberla autorizado. No hagas otra factura por este viaje. Reintentá: el sistema comprueba antes de emitir. Si sigue igual, verificá el comprobante en ARCA.',
    )
    expect(wrapper.find('[data-testid="reintentar-emision"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="descartar-form"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="reintentar-emision"]').attributes('data-confirm-text')).toContain('homologación')
  })

  it('en pendiente sin código pide consultar el estado en unos minutos', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'PENDIENTE',
          cae: null,
          puedeConsultar: true,
          puedeReintentar: false,
          puedeDescartar: false,
          reimpresionDisponible: false,
          resultado: { titulo: 'La emisión quedó pendiente', detalle: 'El portal está procesando.', codigo: '' },
        }),
      },
    })

    expect(wrapper.get('[data-testid="pendiente-mensaje"]').text()).toBe(
      'Todavía se está procesando. Consultá el estado en unos minutos; si sigue igual después de 10, reintentá la emisión.',
    )
    expect(wrapper.find('[data-testid="reintentar-emision"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="descartar-form"]').exists()).toBe(false)
  })

  it('en pendiente con salidas titula la sección Qué podés hacer', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'PENDIENTE',
          cae: null,
          puedeConsultar: true,
          puedeReintentar: true,
          puedeDescartar: false,
          codigo_resultado: 'EMISION_INCIERTA',
          ambiente: 'homologacion',
          reimpresionDisponible: false,
          resultado: { titulo: 'La emisión quedó pendiente', detalle: 'ARCA pudo haberla autorizado.', codigo: 'EMISION_INCIERTA' },
        }),
      },
    })

    expect(wrapper.get('[data-testid="pendiente-salida"]').text()).toContain('Qué podés hacer')
    expect(wrapper.get('[data-testid="pendiente-salida"]').text()).not.toContain('Salida del comprobante pendiente')
  })

  it('muestra el descarte como comprobante descartado con su motivo', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          estado: 'ERROR',
          cae: null,
          reimpresionDisponible: false,
          codigo_resultado: 'DESCARTADO',
          resultado: { titulo: 'Comprobante descartado', detalle: 'Se cargó dos veces el mismo viaje.', codigo: 'DESCARTADO' },
          historial: [{ id: 2, estado: 'ERROR', codigo: 'DESCARTADO', detalle: 'Se cargó dos veces el mismo viaje.', fecha: '2026-12-11 10:11:00' }],
        }),
      },
    })

    const resultado = wrapper.get('[data-testid="resultado-arca"]')
    expect(resultado.text()).toContain('Comprobante descartado')
    expect(resultado.text()).toContain('Se cargó dos veces el mismo viaje.')
  })

  it('omite fecha de pago y permiso en la ficha de exportación cuando no vienen', () => {
    const wrapper = mount(ComprobanteFichaPage, {
      props: {
        data: data({
          tipo_label: 'Factura E',
          moneda: 'DOL',
          exportacion: {
            tipo_expo: 2,
            tipo_expo_label: 'Servicios',
            dst_cmp: 5,
            dst_cmp_nombre: 'Paraguay',
            domicilio_cliente: 'Ruta 1',
            cuit_pais_cliente: null,
            id_impositivo: 'RUC-1',
            forma_pago: 'Carta de crédito',
            incoterms: null,
            incoterms_ds: null,
            idioma_cbte: 1,
            idioma_label: 'Español',
            fecha_pago: null,
            permiso_existente: null,
          },
          renglones: [],
        }),
      },
    })

    expect(wrapper.find('[data-testid="ficha-exportacion-fecha-pago"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ficha-exportacion-permiso"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="ficha-exportacion-identificador"]').text()).toBe('ID impositivo RUC-1')
  })
})
