import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import NameInput from './NameInput.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

const WORDS = { nameLabel: 'Name', nameHelp: 'Lower case, no spaces.', nameFixed: 'A name is fixed once it is made.' }

describe('NameInput', () => {
  // Fails without: the labelled name input with its help and faults, its v-model, its typed emit and its exposed focus.
  it('draws the input with its help and faults, takes what is typed and focuses', async () => {
    const field = ref<InstanceType<typeof NameInput> | null>(null)
    const typed: string[] = []
    const value = ref('')
    const { root } = mount({
      render: () =>
        h(NameInput, {
          ref: field,
          ids: 'f1',
          editing: false,
          faults: ['Taken.'],
          words: WORDS,
          modelValue: value.value,
          'onUpdate:modelValue': (text: string) => (value.value = text),
          onTyped: () => typed.push(value.value),
        }),
    })
    await nextTick()
    const input = root.querySelector('input')!

    expect(words(root.querySelector('label'))).toBe('Name')
    expect(root.querySelector('label')!.getAttribute('for')).toBe('f1-name')
    expect(input.id).toBe('f1-name')
    expect(input.getAttribute('aria-required')).toBe('true')
    expect(input.getAttribute('aria-invalid')).toBe('true')
    expect(input.getAttribute('aria-describedby')).toBe('f1-name-help f1-name-error')
    expect(words(root.querySelector('#f1-name-help'))).toBe('Lower case, no spaces.')
    expect(words(root.querySelector('#f1-name-error'))).toBe('Taken.')

    input.value = 'news'
    input.dispatchEvent(new Event('input'))
    field.value!.focus()

    expect(value.value).toBe('news')
    expect(typed).toEqual(['news'])
    expect(document.activeElement).toBe(input)
  })

  // Fails without: an edited name standing as text with its fixed note and no input.
  it('shows the name as text with its fixed note while editing', async () => {
    const { root } = mount({ render: () => h(NameInput, { ids: 'f1', editing: true, name: 'news', faults: [], words: WORDS, modelValue: 'news' }) })
    await nextTick()

    expect(root.querySelector('input')).toBeNull()
    expect(words(root)).toBe('NamenewsA name is fixed once it is made.')
  })

  // Fails without: a clean new name is not marked invalid and is described by its help alone.
  it('is described by its help alone when nothing is wrong', async () => {
    const { root } = mount({ render: () => h(NameInput, { ids: 'f1', editing: false, faults: [], words: WORDS, modelValue: '' }) })
    await nextTick()
    const input = root.querySelector('input')!

    expect(input.hasAttribute('aria-invalid')).toBe(false)
    expect(input.getAttribute('aria-describedby')).toBe('f1-name-help')
  })
})
