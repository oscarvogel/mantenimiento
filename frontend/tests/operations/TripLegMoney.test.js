import { describe, expect, it } from 'vitest'
import { legMoneyFromServer, onInvoiceCurrencyChange } from '../../src/composables/useTripLegMoney.js'

describe('moneda y cotización de los fletes del tramo (#508)', () => {
  it('en pesos la cotización es 1 aunque el servidor no la mande', () => {
    expect(legMoneyFromServer({ moneda: 'ARS', cotizacion: null }).cotizacion).toBe('1')
    expect(legMoneyFromServer({ moneda: 'ARS' }).cotizacion).toBe('1')
  })

  it('en moneda extranjera no inventa una cotización cuando falta', () => {
    const money = legMoneyFromServer({ moneda: 'USD', cotizacion: null })

    expect(money.cotizacion).toBe('')
  })

  it('conserva la cotización histórica guardada del tramo', () => {
    expect(legMoneyFromServer({ moneda: 'BRL', cotizacion: 290 }).cotizacion).toBe(290)
  })

  it('al cambiar a una divisa pide la cotización en lugar de asumir 1', () => {
    const leg = { moneda: 'ARS', cotizacion: '1', moneda_liquidacion: 'ARS', liquidacion_segue_facturacion: true }

    leg.moneda = 'USD'
    onInvoiceCurrencyChange(leg)

    expect(leg.cotizacion).toBe('')
  })
})
