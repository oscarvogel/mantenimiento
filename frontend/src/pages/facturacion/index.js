import ComprobantesPage from './ComprobantesPage.vue'
import ComprobanteFormPage from './ComprobanteFormPage.vue'
import ComprobanteFichaPage from './ComprobanteFichaPage.vue'

export {
  ComprobantesPage,
  ComprobanteFormPage,
  ComprobanteFichaPage,
}

export const facturacionPageComponents = Object.freeze({
  'facturacion-comprobantes': ComprobantesPage,
  'facturacion-comprobante-form': ComprobanteFormPage,
  'facturacion-comprobante-ficha': ComprobanteFichaPage,
})

export function resolveFacturacionPage(pageType) {
  return facturacionPageComponents[pageType] ?? null
}
