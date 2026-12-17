// Produce un HTML autónomo sin modificar el manifiesto ni los assets del portal.
import { mkdir, writeFile } from 'node:fs/promises'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import tailwind from 'tailwindcss'
import autoprefixer from 'autoprefixer'
import theme from '../tailwind.config.js'

const { output } = await build({
  configFile: false,
  plugins: [vue()],
  css: {
    postcss: {
      plugins: [
        tailwind({ ...theme, content: ['./previews/agent/**/*.{vue,js}', './src/ui/buttons.js'] }),
        autoprefixer(),
      ],
    },
  },
  build: {
    write: false,
    assetsInlineLimit: Number.MAX_SAFE_INTEGER,
    cssCodeSplit: false,
    rollupOptions: {
      input: 'previews/agent/preview.js',
      output: { format: 'iife', inlineDynamicImports: true },
    },
  },
})
const js = output.find(file => file.type === 'chunk').code
const css = output.find(file => file.fileName.endsWith('.css')).source
const html = `<!doctype html>
<html lang="es-AR"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'">
<title>Agente IA · Vogel Consultoría</title>
<style>${css}</style></head><body><div id="agent"></div>
<script>${js.replace(/<\/script/gi, '<\\/script')}</script></body></html>`
await mkdir('dist', { recursive: true })
await writeFile('dist/Agente-Vogel.html', html)
