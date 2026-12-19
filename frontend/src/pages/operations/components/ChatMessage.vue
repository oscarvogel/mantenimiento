<template>
  <div class="flex" :class="message.role === 'user' ? 'justify-end' : 'justify-start'">
    <div
      class="min-w-0 max-w-[92%] rounded-2xl px-4 py-3 text-sm leading-6 [overflow-wrap:anywhere] sm:max-w-[85%] sm:px-5"
      :class="message.role === 'user'
          ? 'rounded-tr-sm bg-primary text-primary-foreground whitespace-pre-wrap'
        : message.role === 'assistant'
          ? 'rounded-tl-sm border border-border bg-surface-raised text-ink'
          : 'bg-warning-subtle text-warning-foreground text-xs'"
    >
      <div v-if="message.role === 'assistant' && !streaming" class="prose prose-sm max-w-none break-words">
        <div class="my-1 min-h-2" v-for="(line, lineIndex) in renderedLines" :key="`line-${lineIndex}`">
          <template v-for="(token, tokenIndex) in line" :key="`token-${lineIndex}-${tokenIndex}`">
            <a
              v-if="token.type === 'link'"
              :href="token.href"
              :class="isActionLine(line)
                ? 'mt-1 inline-flex items-center rounded-lg bg-primary px-3 py-1.5 font-semibold text-primary-foreground shadow-sm transition hover:bg-primary-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/60'
                : 'font-medium text-primary underline decoration-primary/60 underline-offset-2 hover:text-primary-hover'"
              target="_self"
              rel="noopener noreferrer"
            >{{ token.label }}</a>
            <strong v-else-if="token.type === 'strong'">{{ token.text }}</strong>
            <em v-else-if="token.type === 'em'">{{ token.text }}</em>
            <span v-else>{{ token.text }}</span>
          </template>
        </div>
      </div>
      <div v-else>{{ message.content }}</div>
      <div v-for="(table, i) in message.tables" :key="i" class="mt-3 overflow-x-auto">
        <table class="w-full text-left text-xs">
          <caption class="mb-1 text-left font-semibold">{{ table.title }}</caption>
          <thead><tr><th v-for="label in table.columns" :key="label" class="p-2">{{ label }}</th></tr></thead>
          <tbody>
            <tr v-for="(row, n) in table.rows" :key="n" class="border-t border-border">
              <td v-for="(value, j) in row.cells" :key="j" class="p-2">
                <a v-if="j === 0 && internalLink(row.url)" :href="row.url" class="text-primary underline">{{ value }}</a>
                <template v-else>{{ value }}</template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="message.role === 'assistant' && streaming" class="ml-0.5 inline-block h-4 w-2 animate-pulse bg-ink-subtle" />
    </div>
  </div>
</template>

<script setup>
function internalLink(url) {
  if (!url) return false
  try {
    const target = new URL(url, location.href)
    return target.origin === location.origin && ['http:', 'https:'].includes(target.protocol)
  } catch { return false }
}
import { computed } from 'vue'

// Una línea de acciones (solo enlaces separados por «·», «|», «-» o espacios)
// se renderiza como botones; un enlace dentro de una frase queda como link.
const isActionLine = (tokens) => tokens.some(token => token.type === 'link')
  && tokens.every(token => token.type === 'link'
    || (token.type === 'text' && /^[\s·•|,:\/-]*$/.test(token.text)))

const props = defineProps({
  message: { type: Object, required: true },
  streaming: { type: Boolean, default: false },
})

const safeHref = (rawHref) => {
  const href = String(rawHref || '').trim()
  if (!href) return null

  try {
    const isAbsolute = /^https?:\/\//i.test(href)
    if (isAbsolute) {
      const schemes = href.match(/https?:\/\//gi) || []
      if (schemes.length !== 1) return null
    } else if (!href.startsWith('/mantenimiento/')) {
      return null
    }

    const origin = typeof window !== 'undefined' ? window.location.origin : ''
    if (!isAbsolute && !origin) return href

    const url = isAbsolute ? new URL(href) : new URL(href, `${origin}/`)
    if (!['http:', 'https:'].includes(url.protocol)) return null

    // Compatibilidad con respuestas antiguas: en el deploy plano, los links
    // históricos de planes/equipos requieren el grupo /mantenimiento adicional.
    // Se aplica igual a links absolutos y relativos, pero solo al mismo origen.
    if (
      typeof window !== 'undefined'
      && url.origin === window.location.origin
      && window.location.pathname.startsWith('/mantenimiento/')
      && /^\/mantenimiento\/(?:planes|equipos)(?:\/|$)/.test(url.pathname)
    ) {
      url.pathname = `/mantenimiento${url.pathname}`
    }

    return url.href
  } catch (_) {
    return null
  }
}

const tokenizeLine = (line) => {
  const tokens = []
  // Solo un subconjunto seguro de Markdown: links http(s), negrita e itálica.
  // El contenido siempre se renderiza mediante interpolación Vue; no se usa v-html.
  const pattern = /\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/mantenimiento\/[^\s)]+)\)|(\*\*([^*]+)\*\*)|(\*([^*]+)\*)|(https?:\/\/[^\s<>()]+|\/mantenimiento\/[A-Za-z0-9_\-\/.?&=#%]+)/g
  let lastIndex = 0
  let match

  while ((match = pattern.exec(line)) !== null) {
    if (match.index > lastIndex) {
      tokens.push({ type: 'text', text: line.slice(lastIndex, match.index) })
    }

    if (match[1] && match[2]) {
      const href = safeHref(match[2])
      tokens.push(href
        ? { type: 'link', href, label: match[1] }
        : { type: 'text', text: match[0] })
    } else if (match[3] && match[4]) {
      tokens.push({ type: 'strong', text: match[4] })
    } else if (match[5] && match[6]) {
      tokens.push({ type: 'em', text: match[6] })
    } else if (match[7]) {
      const href = safeHref(match[7])
      tokens.push(href
        ? { type: 'link', href, label: match[7] }
        : { type: 'text', text: match[0] })
    }

    lastIndex = pattern.lastIndex
  }

  if (lastIndex < line.length) {
    tokens.push({ type: 'text', text: line.slice(lastIndex) })
  }

  if (tokens.length === 0) {
    tokens.push({ type: 'text', text: line })
  }

  return tokens
}

const renderedLines = computed(() => String(props.message.content || '').split('\n').map(tokenizeLine))
</script>
