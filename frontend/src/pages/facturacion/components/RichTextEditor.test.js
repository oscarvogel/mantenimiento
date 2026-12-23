import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import RichTextEditor from './RichTextEditor.vue'

const originalExecCommand = document.execCommand

afterEach(() => {
  if (originalExecCommand === undefined) {
    delete document.execCommand
  } else {
    document.execCommand = originalExecCommand
  }
})

const stubExecCommand = () => {
  const calls = []
  document.execCommand = vi.fn((command, _showUi, value) => {
    calls.push([command, value])
    return true
  })
  return calls
}

describe('RichTextEditor', () => {
  it('aplica el tamaño con el comando numérico cuya keyword reconoce el saneador', async () => {
    const calls = stubExecCommand()
    const wrapper = mount(RichTextEditor, {
      props: { modelValue: '', name: 'observaciones' },
    })

    await wrapper.get('select').setValue('18')

    expect(calls).toEqual([
      ['styleWithCSS', true],
      ['fontSize', '4'],
      ['styleWithCSS', false],
    ])
  })

  it('vuelve al modo etiquetas antes de aplicar negrita, cursiva o subrayado', async () => {
    const calls = stubExecCommand()
    const wrapper = mount(RichTextEditor, {
      props: { modelValue: '', name: 'observaciones' },
    })

    await wrapper.get('select').setValue('24')
    await wrapper.get('button[aria-label="Negrita"]').trigger('click')
    await wrapper.get('button[aria-label="Cursiva"]').trigger('click')
    await wrapper.get('button[aria-label="Subrayado"]').trigger('click')

    expect(calls).toEqual([
      ['styleWithCSS', true],
      ['fontSize', '5'],
      ['styleWithCSS', false],
      ['styleWithCSS', false],
      ['bold', null],
      ['styleWithCSS', false],
      ['italic', null],
      ['styleWithCSS', false],
      ['underline', null],
    ])
  })
})
