import { describe, expect, it } from 'vitest'
import { calculateTotals, formatCents, formatScaled, lineImporteCents, multiplyPriceByRate, parseScaled, rescale } from './netos.js'

describe('cálculo de netos en vivo', () => {
  it('calcula neto, IVA por alícuota y total con la misma regla del dominio', () => {
    const totals = calculateTotals([
      { alicuotaIvaId: 2, alicuotaPorcentaje: '21.000', cantidad: '2', precioUnitario: '100' },
      { alicuotaIvaId: 1, alicuotaPorcentaje: '10.500', cantidad: '1,5', precioUnitario: '33,3333' },
    ])

    expect(totals.neto).toBe(25000n)
    expect(totals.iva).toBe(4725n)
    expect(totals.total).toBe(29725n)
    expect(formatCents(totals.total, 'ARS')).toBe('ARS 297,25')
    expect(totals.alicuotas.map((entry) => [entry.porcentaje, entry.base, entry.importe])).toEqual([
      ['21.000', 20000n, 4200n],
      ['10.500', 5000n, 525n],
    ])
  })

  it('acumula a cuatro decimales y redondea una sola vez al total', () => {
    const totals = calculateTotals([
      { alicuotaIvaId: 3, alicuotaPorcentaje: '0.000', cantidad: '1', precioUnitario: '0,005' },
      { alicuotaIvaId: 3, alicuotaPorcentaje: '0.000', cantidad: '1', precioUnitario: '0,005' },
    ])

    expect(totals.neto).toBe(1n)
    expect(totals.total).toBe(1n)
  })

  it('devuelve cero para importes negativos o inválidos sin romper la vista previa', () => {
    const totals = calculateTotals([
      { alicuotaIvaId: 2, alicuotaPorcentaje: '21.000', cantidad: '-1', precioUnitario: '100' },
      { alicuotaIvaId: 2, alicuotaPorcentaje: '21.000', cantidad: '', precioUnitario: '100' },
    ])

    expect(totals.neto).toBe(0n)
    expect(totals.iva).toBe(0n)
    expect(totals.total).toBe(0n)
  })

  it('calcula el importe del renglón a dos decimales', () => {
    expect(lineImporteCents({ cantidad: '2', precioUnitario: '100' })).toBe(20000n)
    expect(formatCents(lineImporteCents({ cantidad: '3', precioUnitario: '1000' }))).toBe('ARS 3.000,00')
  })

  it('replica el redondeo half-up del dominio', () => {
    expect(parseScaled('1,5', 4)).toBe(15000n)
    expect(parseScaled('1.23456', 4)).toBeNull()
    expect(rescale(5n, 1, 0)).toBe(1n)
    expect(rescale(4n, 1, 0)).toBe(0n)
  })

  it('formatea escalados y convierte precios por cotización con BigInt y half-up', () => {
    expect(formatScaled(50000000n, 4)).toBe('5000.0000')
    expect(formatScaled(5n, 2)).toBe('0.05')
    expect(multiplyPriceByRate('5000.0000', '1000.0000')).toBe('5000000.0000')
    expect(multiplyPriceByRate('2500.5000', '1000.0000')).toBe('2500500.0000')
    expect(multiplyPriceByRate('0.0001', '2.5000')).toBe('0.0003')
    expect(multiplyPriceByRate('0.0001', '2.4999')).toBe('0.0002')
    expect(multiplyPriceByRate('invalido', '1000.0000')).toBeNull()
    expect(multiplyPriceByRate('100.0000', 'invalida')).toBeNull()
  })
})
