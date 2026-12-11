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
})
