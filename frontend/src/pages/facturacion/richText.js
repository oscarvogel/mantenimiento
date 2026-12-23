/**
 * Texto enriquecido de facturación: mismo subconjunto y misma salida
 * canónica que el value object de dominio (`TextoEnriquecido` en PHP).
 *
 * El HTML se parsea con DOM (nunca regex sobre etiquetas) y se reconstruye
 * nodo a nodo: solo sobreviven negrita, cursiva, subrayado, tamaño de letra
 * de la escala permitida y saltos. El visor y el editor construyen nodos con
 * `createElement`/`textContent`, sin `v-html` ni `innerHTML` con HTML crudo.
 */

export const RICHTEXT_SIZES = [10, 12, 14, 16, 18, 24, 32]
export const RICHTEXT_MAX = 5000

export const RICHTEXT_SIZE_OPTIONS = [
  { value: 12, label: 'Chica' },
  { value: 14, label: 'Normal' },
  { value: 18, label: 'Grande' },
  { value: 24, label: 'Muy grande' },
]

// `execCommand('fontSize')` en modo CSS asigna a los valores 1..7 las keywords
// x-small, small, medium, large, x-large, xx-large y xxx-large. La escala del
// editor solo ofrece tamaños equivalentes a 1, 2, 4 y 5 para que el keyword
// resultante esté en `KEYWORD_SIZES` y ambos sanitizadores lo conserven.
export const RICHTEXT_SIZE_COMMANDS = {
  12: '1',
  14: '2',
  18: '4',
  24: '5',
}

const DROP_WITH_CONTENT = new Set([
  'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math',
  'template', 'noscript', 'head', 'title',
])

const BLOCKS = new Set(['div', 'p', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre'])

const KEYWORD_SIZES = {
  'xx-small': 10,
  'x-small': 12,
  small: 14,
  medium: 16,
  large: 18,
  'x-large': 24,
  'xx-large': 32,
}

const FONT_SIZES = { 1: 10, 2: 12, 3: 14, 4: 16, 5: 18, 6: 24, 7: 32 }

const emptyStyle = () => ({ negrita: false, cursiva: false, subrayado: false, tamano: null })

const sameStyle = (a, b) => a.negrita === b.negrita
  && a.cursiva === b.cursiva
  && a.subrayado === b.subrayado
  && a.tamano === b.tamano

function addText(lines, text, style) {
  const cleaned = String(text ?? '')
    .replaceAll('\u00A0', ' ')
    .replace(/\r\n|[\r\n\t]/g, ' ')
  if (cleaned === '') return

  const line = lines[lines.length - 1]
  const last = line[line.length - 1]
  if (last && sameStyle(last, style)) {
    last.texto += cleaned
  } else {
    line.push({ texto: cleaned, ...style })
  }
}

function currentLineHasContent(lines) {
  return lines[lines.length - 1].some((run) => run.texto.trim() !== '')
}

function sizeFromStyle(style) {
  if (!style) return null

  for (const declaration of String(style).split(';')) {
    const colon = declaration.indexOf(':')
    if (colon < 0) continue
    if (declaration.slice(0, colon).trim().toLowerCase() !== 'font-size') continue

    const value = declaration.slice(colon + 1).trim().toLowerCase().replace(/\s*!important$/, '')
    if (Object.hasOwn(KEYWORD_SIZES, value)) return KEYWORD_SIZES[value]

    const match = /^(\d+)(?:\.0+)?px$/.exec(value)
    if (match) {
      const px = Number(match[1])
      return RICHTEXT_SIZES.includes(px) ? px : null
    }

    return null
  }

  return null
}

function walkNode(node, style, lines) {
  if (node.nodeType === 3) {
    addText(lines, node.textContent, style)
    return
  }
  if (node.nodeType !== 1) return

  const tag = node.tagName.toLowerCase()
  if (DROP_WITH_CONTENT.has(tag)) return
  if (tag === 'br') {
    lines.push([])
    return
  }

  const isBlock = BLOCKS.has(tag)
  if (isBlock) {
    if (currentLineHasContent(lines)) {
      lines.push([])
    } else {
      // Solo espacios (p. ej. la indentación entre bloques): no deben
      // quedar como espacio inicial de la línea del bloque.
      lines[lines.length - 1] = []
    }
  }

  const childStyle = { ...style }
  if (tag === 'b' || tag === 'strong') {
    childStyle.negrita = true
  } else if (tag === 'i' || tag === 'em') {
    childStyle.cursiva = true
  } else if (tag === 'u') {
    childStyle.subrayado = true
  } else if (tag === 'font') {
    const size = FONT_SIZES[String(node.getAttribute('size') ?? '').trim()]
    if (size !== undefined) childStyle.tamano = size
  }

  // `styleWithCSS` puede dejar `font-size` en cualquier etiqueta (p. ej.
  // `<b style="font-size: large">` al tamaño aplicado sobre negrita); el
  // subconjunto permitido solo conserva esa propiedad, sin importar la etiqueta.
  const styledSize = sizeFromStyle(node.getAttribute('style'))
  if (styledSize !== null) childStyle.tamano = styledSize

  for (const child of node.childNodes) {
    walkNode(child, childStyle, lines)
  }

  if (isBlock && currentLineHasContent(lines)) lines.push([])
}

function normalizeLines(lines) {
  const normalized = lines.map((line) => {
    const merged = []
    for (const run of line) {
      if (run.texto === '') continue
      const last = merged[merged.length - 1]
      if (last && sameStyle(last, run)) {
        last.texto += run.texto
      } else {
        merged.push({ ...run })
      }
    }

    while (merged.length > 0) {
      const last = merged[merged.length - 1]
      last.texto = last.texto.replace(/[ \t]+$/, '')
      if (last.texto !== '') break
      merged.pop()
    }

    return merged
  })

  while (normalized.length > 0 && normalized[0].length === 0) normalized.shift()
  while (normalized.length > 0 && normalized[normalized.length - 1].length === 0) normalized.pop()

  const collapsed = []
  for (const line of normalized) {
    if (line.length === 0 && collapsed.length > 0 && collapsed[collapsed.length - 1].length === 0) continue
    collapsed.push(line)
  }

  return collapsed
}

function decodeEntities(text) {
  if (typeof document === 'undefined') {
    return String(text)
      .replaceAll('&lt;', '<')
      .replaceAll('&gt;', '>')
      .replaceAll('&quot;', '"')
      .replaceAll('&#39;', "'")
      .replaceAll('&nbsp;', '\u00A0')
      .replaceAll('&amp;', '&')
  }

  const area = document.createElement('textarea')
  area.innerHTML = text
  return area.value
}

function parseLines(html) {
  if (html === null || html === undefined || String(html) === '') return []

  const input = String(html)
  const lines = [[]]

  if (!input.includes('<')) {
    const decoded = decodeEntities(input).replaceAll('\u00A0', ' ')
    const normalized = decoded.replace(/\r\n|\r/g, '\n')
    for (const part of normalized.split('\n')) {
      if (part !== '') {
        lines[lines.length - 1].push({ texto: part, ...emptyStyle() })
      }
      lines.push([])
    }
    // El push final deja una línea vacía de más que la normalización recorta.
    lines.pop()
    return normalizeLines(lines)
  }

  if (typeof document === 'undefined') {
    // Sin DOM no se puede parsear HTML: se descarta todo el marcado.
    return []
  }

  const template = document.createElement('template')
  template.innerHTML = input
  for (const child of template.content.childNodes) {
    walkNode(child, emptyStyle(), lines)
  }

  return normalizeLines(lines)
}

const escapeText = (text) => String(text)
  .replaceAll('&', '&amp;')
  .replaceAll('<', '&lt;')
  .replaceAll('>', '&gt;')

function serializeLines(lines) {
  const htmlLines = lines.map((line) => {
    let html = ''
    let open = []

    for (const run of line) {
      const desired = []
      if (run.negrita) desired.push('strong')
      if (run.cursiva) desired.push('em')
      if (run.subrayado) desired.push('u')
      if (run.tamano !== null && run.tamano !== undefined) desired.push(`span:${run.tamano}`)

      let common = 0
      const limit = Math.min(open.length, desired.length)
      while (common < limit && open[common] === desired[common]) common++

      for (let i = open.length - 1; i >= common; i--) {
        html += `</${open[i].startsWith('span:') ? 'span' : open[i]}>`
      }
      open = open.slice(0, common)

      for (let i = common; i < desired.length; i++) {
        const key = desired[i]
        html += key.startsWith('span:')
          ? `<span style="font-size: ${key.slice(5)}px">`
          : `<${key}>`
        open.push(key)
      }

      html += escapeText(run.texto)
    }

    for (let i = open.length - 1; i >= 0; i--) {
      html += `</${open[i].startsWith('span:') ? 'span' : open[i]}>`
    }

    return html
  })

  return htmlLines.join('<br>')
}

function plainFromLines(lines) {
  return lines
    .map((line) => line.map((run) => run.texto).join('').replace(/[ \t]+$/, ''))
    .join('\n')
}

/** HTML canónico saneado, con la misma allowlist que el dominio. */
export function sanitizeRichHtml(html) {
  return serializeLines(parseLines(html))
}

/** Texto visible, con `\n` por cada salto. */
export function richTextToPlain(html) {
  return plainFromLines(parseLines(html))
}

/** Longitud del texto visible, sin contar espacios al inicio ni al final. */
export function richTextLength(html) {
  return [...richTextToPlain(html).trim()].length
}

/**
 * Construye nodos DOM permitidos dentro del contenedor, sin `innerHTML`
 * con HTML crudo. Lo usan el editor y el visor.
 */
export function stripToSafeNodes(container, html) {
  if (!container) return

  if (typeof container.replaceChildren === 'function') {
    container.replaceChildren()
  } else {
    while (container.firstChild) container.removeChild(container.firstChild)
  }

  const lines = parseLines(html)
  lines.forEach((line, index) => {
    if (index > 0) container.appendChild(document.createElement('br'))

    for (const run of line) {
      let node = document.createTextNode(run.texto)

      if (run.tamano !== null && run.tamano !== undefined) {
        const span = document.createElement('span')
        span.style.setProperty('font-size', `${run.tamano}px`)
        span.appendChild(node)
        node = span
      }
      if (run.subrayado) {
        const element = document.createElement('u')
        element.appendChild(node)
        node = element
      }
      if (run.cursiva) {
        const element = document.createElement('em')
        element.appendChild(node)
        node = element
      }
      if (run.negrita) {
        const element = document.createElement('strong')
        element.appendChild(node)
        node = element
      }

      container.appendChild(node)
    }
  })
}
