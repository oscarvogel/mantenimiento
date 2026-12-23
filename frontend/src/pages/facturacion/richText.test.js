import { describe, expect, it } from 'vitest'
import {
  RICHTEXT_MAX,
  RICHTEXT_SIZE_COMMANDS,
  RICHTEXT_SIZES,
  richTextLength,
  richTextToPlain,
  sanitizeRichHtml,
  stripToSafeNodes,
} from './richText.js'

describe('richText', () => {
  it('normaliza b/i a strong/em y conserva u y br', () => {
    expect(sanitizeRichHtml('<b>uno</b> <i>dos</i> <u>tres</u><br>cuatro'))
      .toBe('<strong>uno</strong> <em>dos</em> <u>tres</u><br>cuatro')
  })

  it('neutraliza XSS: script, img con onerror, svg y enlaces javascript', () => {
    expect(sanitizeRichHtml('<script>alert(1)</script>Hola')).toBe('Hola')
    expect(sanitizeRichHtml('<img src=x onerror=alert(1)>Hola')).toBe('Hola')
    expect(sanitizeRichHtml('<svg onload=alert(1)><circle/></svg>Hola')).toBe('Hola')
    expect(sanitizeRichHtml('<a href="javascript:alert(1)" onclick="x()">texto</a>')).toBe('texto')
    expect(sanitizeRichHtml('<iframe src="https://example.test"></iframe>Hola')).toBe('Hola')
  })

  it('deja solo el font-size permitido en el span y desenvuelve el resto', () => {
    expect(sanitizeRichHtml('<span style="color:red;font-size:18px;background:url(x)">g</span>'))
      .toBe('<span style="font-size: 18px">g</span>')
    expect(sanitizeRichHtml('<span style="font-size:17px">n</span>')).toBe('n')
    expect(sanitizeRichHtml('<span onclick="x()" class="y">n</span>')).toBe('n')
  })

  it('mapea font size heredado y keywords CSS a px', () => {
    expect(sanitizeRichHtml('<font size="5">g</font>')).toBe('<span style="font-size: 18px">g</span>')
    expect(sanitizeRichHtml('<span style="font-size: x-large">g</span>')).toBe('<span style="font-size: 24px">g</span>')
  })

  it('conserva el tamaño que el editor deja en una etiqueta con formato', () => {
    expect(sanitizeRichHtml('<b style="font-size: large;">grande</b>'))
      .toBe('<strong><span style="font-size: 18px">grande</span></strong>')
    expect(sanitizeRichHtml('<i style="font-size: x-large;">grande</i>'))
      .toBe('<em><span style="font-size: 24px">grande</span></em>')
    expect(sanitizeRichHtml('<u style="font-size: small;">chico</u>'))
      .toBe('<u><span style="font-size: 14px">chico</span></u>')
    expect(sanitizeRichHtml('<b style="color:red;font-size:large">x</b>'))
      .toBe('<strong><span style="font-size: 18px">x</span></strong>')
    expect(sanitizeRichHtml('<b style="font-size: xxx-large">x</b>')).toBe('<strong>x</strong>')
  })

  it('mapea los tamaños ofrecidos a comandos cuyo keyword está en la allowlist', () => {
    expect(RICHTEXT_SIZE_COMMANDS).toEqual({ 12: '1', 14: '2', 18: '4', 24: '5' })
  })

  it('traduce bloques a saltos', () => {
    expect(sanitizeRichHtml('<div>uno</div><div>dos</div>')).toBe('uno<br>dos')
    expect(sanitizeRichHtml('<p>uno</p><p>dos</p>')).toBe('uno<br>dos')
    expect(sanitizeRichHtml('<div>uno</div>\n<div>dos</div>')).toBe('uno<br>dos')
  })

  it('escapa el texto y convierte nbsp en espacio', () => {
    expect(sanitizeRichHtml('a & b')).toBe('a &amp; b')
    expect(sanitizeRichHtml('uno\u00A0dos')).toBe('uno dos')
  })

  it('es idempotente', () => {
    const inputs = [
      '<b>uno</b> <i>dos</i>',
      '<div><strong>uno</strong></div><div><span style="color:red;font-size:18px">dos</span></div>',
      'texto plano & suelto',
      '<p>uno</p>texto<br><br><br>dos',
      '<font size="2">chico</font> y <u>sub</u>',
    ]

    for (const input of inputs) {
      expect(sanitizeRichHtml(sanitizeRichHtml(input))).toBe(sanitizeRichHtml(input))
    }
  })

  it('calcula el texto plano y la longitud visible', () => {
    expect(richTextToPlain('<strong>uno</strong><br>dos   ')).toBe('uno\ndos')
    expect(richTextLength('<strong>áéíó</strong>')).toBe(4)
    expect(richTextLength('  hola  ')).toBe(4)
    expect(richTextLength('a'.repeat(RICHTEXT_MAX))).toBe(RICHTEXT_MAX)
    expect(richTextLength('a'.repeat(RICHTEXT_MAX + 1))).toBe(RICHTEXT_MAX + 1)
    expect(RICHTEXT_SIZES).toEqual([10, 12, 14, 16, 18, 24, 32])
  })

  it('los formatos vacíos son texto vacío', () => {
    expect(sanitizeRichHtml('<br><strong> </strong>')).toBe('')
    expect(richTextToPlain('<br><strong> </strong>')).toBe('')
  })

  it('stripToSafeNodes construye nodos seguros sin crear elementos peligrosos', () => {
    const container = document.createElement('div')
    stripToSafeNodes(
      container,
      '<strong>a</strong> <script>alert(1)</script><img src=x onerror=alert(1)>'
      + '<a href="javascript:alert(1)" onclick="x()">b</a> <span style="font-size:18px">c</span><br>línea2',
    )

    expect(container.querySelector('strong')?.textContent).toBe('a')
    expect(container.querySelector('span')?.style.fontSize).toBe('18px')
    expect(container.querySelectorAll('br')).toHaveLength(1)
    expect(container.querySelector('script')).toBeNull()
    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('a')).toBeNull()
    expect(container.innerHTML).not.toContain('alert')
    expect(container.innerHTML).not.toContain('onerror')
    expect(container.textContent).toContain('línea2')
  })
})
