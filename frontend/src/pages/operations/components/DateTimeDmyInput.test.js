import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import DateTimeDmyInput from './DateTimeDmyInput.vue'

const mountInput = (props = {}) => mount(DateTimeDmyInput, { props: { modelValue: '', ...props } })
const displayInput = (wrapper) => wrapper.find('[data-datetime-display]')
const hiddenInput = (wrapper) => wrapper.find('input[type="hidden"]')
const emittedValues = (wrapper) => (wrapper.emitted('update:modelValue') ?? []).map(([value]) => value)

describe('DateTimeDmyInput', () => {
  it('muestra DD/MM/AAAA HH:MM y publica el canónico en el hidden', () => {
    const wrapper = mountInput({ modelValue: '2026-12-05T23:45' })

    expect(displayInput(wrapper).element.value).toBe('05/12/2026 23:45')
    expect(displayInput(wrapper).attributes('name')).toBeUndefined()
    expect(displayInput(wrapper).attributes('placeholder')).toBe('DD/MM/AAAA HH:MM')
    expect(hiddenInput(wrapper).attributes('name')).toBe('fecha')
    expect(hiddenInput(wrapper).element.value).toBe('2026-12-05T23:45')
  })

  it('emite el canónico al escribir una fecha válida y actualiza el hidden', async () => {
    const wrapper = mountInput({ modelValue: '2026-12-05T23:45' })

    await displayInput(wrapper).setValue('05/12/2026 23:45')

    expect(emittedValues(wrapper).at(-1)).toBe('2026-12-05T23:45')
    expect(hiddenInput(wrapper).element.value).toBe('2026-12-05T23:45')
  })

  it('acepta día, mes y hora con un dígito y normaliza al perder foco', async () => {
    const wrapper = mountInput()

    await displayInput(wrapper).setValue('21/12/2026 08:05')
    expect(hiddenInput(wrapper).element.value).toBe('2026-12-21T08:05')

    await displayInput(wrapper).setValue('5/12/2026 23:45')
    expect(emittedValues(wrapper).at(-1)).toBe('2026-12-05T23:45')
    expect(hiddenInput(wrapper).element.value).toBe('2026-12-05T23:45')

    await displayInput(wrapper).trigger('blur')
    expect(displayInput(wrapper).element.value).toBe('05/12/2026 23:45')
  })

  it('rechaza fechas inexistentes como 31/02 y 29/02 en año no bisiesto', async () => {
    for (const value of ['31/02/2026 10:00', '29/02/2026 10:00']) {
      const wrapper = mountInput()

      await displayInput(wrapper).setValue(value)
      await displayInput(wrapper).trigger('blur')

      expect(wrapper.vm.validate()).toBe(false)
      expect(wrapper.emitted('update:modelValue')).toBeUndefined()
      expect(hiddenInput(wrapper).element.value).toBe('')
      expect(wrapper.find('[role="alert"]').text()).toContain('no existe')
      expect(displayInput(wrapper).attributes('aria-invalid')).toBe('true')
    }
  })

  it('acepta el 29 de febrero en un año bisiesto', async () => {
    const wrapper = mountInput()

    await displayInput(wrapper).setValue('29/02/2028 10:00')

    expect(wrapper.vm.validate()).toBe(true)
    expect(emittedValues(wrapper).at(-1)).toBe('2028-02-29T10:00')
    expect(hiddenInput(wrapper).element.value).toBe('2028-02-29T10:00')
  })

  it('rechaza hora 24:00 y minutos 60', async () => {
    for (const value of ['05/12/2026 24:00', '05/12/2026 23:60']) {
      const wrapper = mountInput()

      await displayInput(wrapper).setValue(value)

      expect(wrapper.vm.validate()).toBe(false)
      await nextTick()
      expect(wrapper.emitted('update:modelValue')).toBeUndefined()
      expect(hiddenInput(wrapper).element.value).toBe('')
      expect(wrapper.find('[role="alert"]').text()).toContain('La hora tiene que estar entre 00:00 y 23:59.')
    }
  })

  it('muestra mensajes distintos para vacío y formato', async () => {
    const wrapper = mountInput()

    await displayInput(wrapper).trigger('blur')
    expect(wrapper.vm.validate()).toBe(false)
    await nextTick()
    expect(wrapper.find('[role="alert"]').text()).toContain('Ingresá la fecha y hora de la carga.')

    await displayInput(wrapper).setValue('05-12-2026 23:45')
    expect(wrapper.vm.validate()).toBe(false)
    await nextTick()
    expect(wrapper.find('[role="alert"]').text()).toContain('Usá el formato DD/MM/AAAA HH:MM')
  })

  it('no muestra error mientras se escribe y lo limpia al corregir', async () => {
    const wrapper = mountInput()

    await displayInput(wrapper).setValue('05/12/2026 2')
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)

    await displayInput(wrapper).trigger('blur')
    expect(wrapper.find('[role="alert"]').exists()).toBe(true)

    await displayInput(wrapper).setValue('05/12/2026 23:45')
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.find('[data-datetime-display]').attributes('aria-describedby')).toBeUndefined()
  })

  it('sincroniza el texto cuando cambia modelValue desde el padre', async () => {
    const wrapper = mountInput({ modelValue: '2026-12-05T23:45' })

    await wrapper.setProps({ modelValue: '2026-03-09T08:05' })
    await nextTick()

    expect(displayInput(wrapper).element.value).toBe('09/03/2026 08:05')
    expect(hiddenInput(wrapper).element.value).toBe('2026-03-09T08:05')
  })

  it('no pisa el cursor mientras se escribe cuando el padre confirma el mismo canónico', async () => {
    const wrapper = mountInput({ modelValue: '2026-12-05T23:45' })

    await displayInput(wrapper).setValue('5/12/2026 23:45')
    await wrapper.setProps({ modelValue: '2026-12-05T23:45' })
    await nextTick()

    expect(displayInput(wrapper).element.value).toBe('5/12/2026 23:45')
  })

  it('toleran la entrada con espacio y segundos sin corrimiento de zona horaria', () => {
    const first = mountInput({ modelValue: '2026-12-05 23:45:00' })
    expect(displayInput(first).element.value).toBe('05/12/2026 23:45')
    expect(hiddenInput(first).element.value).toBe('2026-12-05T23:45')

    const second = mountInput({ modelValue: '2026-01-01T00:15' })
    expect(displayInput(second).element.value).toBe('01/01/2026 00:15')
    expect(hiddenInput(second).element.value).toBe('2026-01-01T00:15')
  })
})
