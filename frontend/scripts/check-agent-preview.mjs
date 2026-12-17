// Inspecciona únicamente el HTML portátil sin levantar el sistema ni acceder a la red.
import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { pathToFileURL } from 'node:url'
import { examples, pending } from '../previews/agent/examples.js'

const browser = await chromium.launch()
try {
  const page = await browser.newPage({ offline: true, reducedMotion: 'reduce' })
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  page.on('request', request => {
    if (/^https?:/.test(request.url())) errors.push(request.url())
  })
  page.setDefaultTimeout(4000)
  const click = name => page.getByRole('button', { name, exact: true }).click()
  const checkWidth = async name => {
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, name)
  }
  for (const [width, height] of [[320, 840], [768, 840], [1280, 840], [1366, 768], [1638, 969]]) {
    await page.setViewportSize({ width, height })
    await page.goto(pathToFileURL('dist/Agente-Vogel.html').href)
    await page.getByRole('heading', { name: /Qué hacemos/ }).waitFor()
    await page.evaluate(() => document.fonts.ready)
    assert.ok(await page.evaluate(() => [...document.images].every(img => img.naturalWidth > 0)))
    await checkWidth('Inicio')
    await page.getByLabel('Mensaje al agente').fill('Texto de ejemplo')
    assert.ok(await page.getByLabel('Enviar mensaje').isDisabled())
    await page.locator('[data-theme-toggle]').click()
    for (const item of [...examples, ...pending]) {
      await click(item.title)
      await checkWidth(item.title)
      if (item.id === 'trip') {
        await page.getByLabel('Chofer').selectOption('Silvia P.')
        await click('Revisar')
        await page.getByText('Silvia P.').waitFor()
        await click('Confirmar')
        await page.getByRole('status').waitFor()
        await page.getByLabel('Ver estado').selectOption('error')
        await page.getByRole('alert').waitFor()
        await click('Reintentar')
        assert.equal(await page.getByLabel('Chofer').inputValue(), 'Silvia P.')
      }
      if (item.rows) {
        await page.getByRole('searchbox').fill('sin coincidencias')
        await page.getByText(/Sin coincidencias/).waitFor()
      }
      await click('Volver al agente')
    }
    for (const name of ['Pendientes', 'Actividad', 'Consumo y costos', 'Configuración']) {
      if (width < 1024) await click('Abrir menú')
      await page.locator('aside').getByText(name, { exact: false }).first().click()
      await checkWidth(name)
      if (name === 'Actividad') {
        const detail = page.locator('details').first()
        await detail.locator('summary').click()
        const text = await detail.innerText()
        assert.ok(text.includes('tokens'), 'Actividad debe mostrar modelo y tokens')
        assert.equal(/USD/.test(text), false, 'Actividad no debe mostrar costos')
      }
      if (name === 'Consumo y costos') {
        await page.getByLabel('Usuario').selectOption('Ana')
        assert.equal(await page.locator('details').count(), 1)
        await click('Limpiar filtros')
        assert.equal(await page.locator('details').count(), 3)
      }
    }
    await page.getByLabel('Proveedor').selectOption({ label: 'Proveedor propio' })
    assert.equal(await page.getByLabel('Modelo').inputValue(), 'Modelo del cliente')
    assert.ok(await page.getByLabel('Clave de API').isDisabled())
    if (width < 1024) {
      await click('Abrir menú')
      await page.keyboard.press('Escape')
      await page.getByLabel('Abrir menú').waitFor()
      await click('Abrir menú')
      await page.setViewportSize({ width: 1200, height: 840 })
      await page.waitForFunction(() => !document.querySelector('main').closest('[inert]'))
    }
    console.log('OK', width)
  }
  assert.deepEqual(errors, [])
} finally {
  await browser.close()
}
