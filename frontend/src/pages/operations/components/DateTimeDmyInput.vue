<script setup>
import { computed, ref, useId, watch } from 'vue'
import { fieldClass } from '../helpers.js'

const props = defineProps({
  modelValue: { type: String, default: '' },
  name: { type: String, default: 'fecha' },
  id: { type: String, default: undefined },
})

const emit = defineEmits(['update:modelValue'])

const EMPTY_MESSAGE = 'Ingresá la fecha y hora de la carga.'
const FORMAT_MESSAGE = 'Usá el formato DD/MM/AAAA HH:MM (por ejemplo, 05/12/2026 23:45).'
const HOUR_MESSAGE = 'La hora tiene que estar entre 00:00 y 23:59.'

const pad = (value) => String(value).padStart(2, '0')

const daysInMonth = (year, month) => {
  if (month < 1 || month > 12) return 0
  if (month === 2) {
    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0)
    return leap ? 29 : 28
  }
  return [4, 6, 9, 11].includes(month) ? 30 : 31
}

// Parsea el valor canónico del backend sin pasar por Date: el formato es
// YYYY-MM-DDTHH:MM (también se toleran espacio y segundos).
const parseCanonical = (value) => {
  const raw = String(value ?? '').trim()
  const match = raw.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/)
  if (!match) return null

  const [, year, month, day, hour, minute] = match
  const yearNumber = Number(year)
  const monthNumber = Number(month)
  const dayNumber = Number(day)
  const hourNumber = Number(hour)
  const minuteNumber = Number(minute)
  if (hourNumber > 23 || minuteNumber > 59) return null
  if (dayNumber < 1 || dayNumber > daysInMonth(yearNumber, monthNumber)) return null

  return {
    canonical: `${year}-${month}-${day}T${hour}:${minute}`,
    display: `${day}/${month}/${year} ${hour}:${minute}`,
  }
}

const parseDisplay = (value) => {
  const raw = String(value ?? '').trim()
  if (raw === '') return { valid: false, message: EMPTY_MESSAGE }

  const match = raw.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})\s+(\d{1,2}):(\d{1,2})$/)
  if (!match) return { valid: false, message: FORMAT_MESSAGE }

  const [, dayText, monthText, yearText, hourText, minuteText] = match
  const day = Number(dayText)
  const month = Number(monthText)
  const hour = Number(hourText)
  const minute = Number(minuteText)

  if (hour > 23 || minute > 59) return { valid: false, message: HOUR_MESSAGE }

  if (month < 1 || month > 12 || day < 1 || day > daysInMonth(Number(yearText), month)) {
    return {
      valid: false,
      message: `La fecha ${pad(day)}/${pad(month)}/${yearText} no existe. Revisá el día y el mes.`,
    }
  }

  const dd = pad(day)
  const mm = pad(month)
  const hh = pad(hour)
  const min = pad(minute)

  return {
    valid: true,
    canonical: `${yearText}-${mm}-${dd}T${hh}:${min}`,
    display: `${dd}/${mm}/${yearText} ${hh}:${min}`,
  }
}

const initial = parseCanonical(props.modelValue)
const display = ref(initial?.display ?? '')
const canonical = ref(initial?.canonical ?? '')
const error = ref('')
const inputEl = ref(null)
const errorId = `datetime-dmy-${useId()}-error`

const onInput = (event) => {
  display.value = event.target.value
  const parsed = parseDisplay(display.value)
  if (!parsed.valid) {
    canonical.value = ''
    error.value = ''
    return
  }

  error.value = ''
  canonical.value = parsed.canonical
  emit('update:modelValue', parsed.canonical)
}

const onBlur = () => {
  const parsed = parseDisplay(display.value)
  if (!parsed.valid) {
    canonical.value = ''
    error.value = parsed.message
    return
  }

  display.value = parsed.display
  error.value = ''
  if (parsed.canonical !== canonical.value) {
    canonical.value = parsed.canonical
    emit('update:modelValue', parsed.canonical)
  }
}

const validate = () => {
  const parsed = parseDisplay(display.value)
  if (!parsed.valid) {
    canonical.value = ''
    error.value = parsed.message
    inputEl.value?.focus()
    return false
  }

  display.value = parsed.display
  error.value = ''
  if (parsed.canonical !== canonical.value) {
    canonical.value = parsed.canonical
    emit('update:modelValue', parsed.canonical)
  }
  return true
}

const focus = () => inputEl.value?.focus()

// Sincroniza cuando el padre cambia el valor (reabrir el modal, editar una
// carga existente). Si el canónico coincide con lo que el operador ya está
// escribiendo, no se pisa el texto visible ni el cursor.
watch(() => props.modelValue, (value) => {
  const parsed = parseCanonical(value)
  const nextCanonical = parsed?.canonical ?? ''
  if (nextCanonical === canonical.value) return

  display.value = parsed?.display ?? ''
  canonical.value = nextCanonical
  error.value = ''
})

defineExpose({ validate, focus })
const describedBy = computed(() => (error.value ? errorId : undefined))
</script>

<template>
  <div>
    <input
      :id="id"
      ref="inputEl"
      type="text"
      inputmode="numeric"
      autocomplete="off"
      placeholder="DD/MM/AAAA HH:MM"
      :value="display"
      :class="fieldClass"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="describedBy"
      data-datetime-display
      @input="onInput"
      @blur="onBlur"
    />
    <input type="hidden" :name="name" :value="canonical" />
    <p v-if="error" :id="errorId" class="mt-1.5 text-xs text-danger-strong" role="alert">{{ error }}</p>
  </div>
</template>
