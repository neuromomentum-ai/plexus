import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import DescriptionField from './DescriptionField.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

const WORDS = { descriptionLabel: 'Description', descriptionHelp: 'One line.' }

describe('DescriptionField', () => {
  // Fails without: the labelled line with its help and count, its faults, its v-model, its typed emit and its exposed focus.
  it('draws the line with its help, count and faults, takes what is typed and focuses', async () => {
    const field = ref<InstanceType<typeof DescriptionField> | null>(null)
    const typed: string[] = []
    const value = ref('')
    const { root } = mount({
      render: () =>
        h(DescriptionField, {
          ref: field,
          ids: 'f1',
          words: WORDS,
          count: { text: '3 of 255', over: false },
          faults: ['Too long.'],
          modelValue: value.value,
          'onUpdate:modelValue': (text: string) => (value.value = text),
          onTyped: () => typed.push(value.value),
        }),
    })
    await nextTick()
    const input = root.querySelector('input')!

    expect(root.querySelector('label')!.getAttribute('for')).toBe('f1-description')
    expect(words(root.querySelector('label'))).toBe('Description')
    expect(input.id).toBe('f1-description')
    expect(input.hasAttribute('aria-required')).toBe(false)
    expect(input.getAttribute('aria-invalid')).toBe('true')
    expect(input.getAttribute('aria-describedby')).toBe('f1-description-help f1-description-error')
    expect(words(root.querySelector('#f1-description-help'))).toBe('One line. 3 of 255')
    expect(words(root.querySelector('#f1-description-error'))).toBe('Too long.')

    input.value = 'x'
    input.dispatchEvent(new Event('input'))
    field.value!.focus()

    expect(value.value).toBe('x')
    expect(typed).toEqual(['x'])
    expect(document.activeElement).toBe(input)
  })

  // Fails without: aria-required only where asked, the count in the failing ink past the limit, and the slot and the id `after` between help and faults.
  it('marks required, shows the count over the limit in the failing ink, and describes the line by the note in its slot', async () => {
    const { root } = mount({
      render: () =>
        h(
          DescriptionField,
          { ids: 'f1', words: WORDS, count: { text: '300 of 255', over: true }, faults: [], required: true, after: 'f1-breaks', modelValue: '' },
          () => h('p', { id: 'f1-breaks' }, 'Breaks.'),
        ),
    })
    await nextTick()
    const input = root.querySelector('input')!

    expect(input.getAttribute('aria-required')).toBe('true')
    expect(input.hasAttribute('aria-invalid')).toBe(false)
    expect(input.getAttribute('aria-describedby')).toBe('f1-description-help f1-breaks')
    expect(root.querySelector('#f1-description-help span')!.className).toBe('font-medium text-fail-ink')
    expect(root.querySelector('#f1-description-help')!.nextElementSibling!.id).toBe('f1-breaks')
  })
})
