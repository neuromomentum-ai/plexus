import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import SaveFoot from './SaveFoot.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

const WORDS = { saving: 'Saving', save: 'Save it', cancel: 'Cancel' }

describe('SaveFoot', () => {
  // Fails without: the submit and cancel buttons with their words, whose page it is, and the cancel emit.
  it('draws save, cancel and whose page it is and emits cancel', async () => {
    let cancels = 0
    const { root } = mount({ render: () => h(SaveFoot, { busy: false, overwriting: false, whose: 'It is yours.', words: WORDS, onCancel: () => cancels++ }) })
    await nextTick()
    const [save, cancel] = [...root.querySelectorAll('button')]

    expect(save!.type).toBe('submit')
    expect(words(save)).toBe('Save it')
    expect(words(cancel)).toBe('Cancel')
    expect(words(root.querySelector('p'))).toBe('It is yours.')

    cancel!.click()

    expect(cancels).toBe(1)
  })

  // Fails without: a busy save says Saving and is aria-disabled, unless the busy one is the overwrite.
  it('says Saving and is aria-disabled while busy, and keeps its words while overwriting', async () => {
    const busy = mount({ render: () => h(SaveFoot, { busy: true, overwriting: false, whose: '', words: WORDS }) })
    await nextTick()
    const saving = busy.root.querySelector('button')!

    expect(words(saving)).toBe('Saving')
    expect(saving.getAttribute('aria-disabled')).toBe('true')

    const over = mount({ render: () => h(SaveFoot, { busy: true, overwriting: true, whose: '', words: WORDS }) })
    await nextTick()

    expect(words(over.root.querySelector('button'))).toBe('Save it')
  })
})
