import ComprobantesPage from './ComprobantesPage.vue'
import ComprobanteFormPage from './ComprobanteFormPage.vue'
import ComprobanteFichaPage from './ComprobanteFichaPage.vue'
import ConfiguracionFacturacionPage from './ConfiguracionFacturacionPage.vue'

export {
  ComprobantesPage,
  ComprobanteFormPage,
  ComprobanteFichaPage,
  ConfiguracionFacturacionPage,
}

export const facturacionPageComponents = Object.freeze({
  'facturacion-comprobantes': ComprobantesPage,
  'facturacion-comprobante-form': ComprobanteFormPage,
  'facturacion-comprobante-ficha': ComprobanteFichaPage,
  'facturacion-configuracion': ConfiguracionFacturacionPage,
})

export function resolveFacturacionPage(pageType) {
  return facturacionPageComponents[pageType] ?? null
}
