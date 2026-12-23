import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import InfoNote from './InfoNote.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

describe('InfoNote', () => {
  // Fails without: the note role, the info mark beside the words, and the words the slot gives.
  it('draws the slot beside the info mark as a note', async () => {
    const { root } = mount({ render: () => h(InfoNote, null, () => 'A save adds no version.') })
    await nextTick()
    const note = root.querySelector('div')!

    expect(note.getAttribute('role')).toBe('note')
    expect(note.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true')
    expect(words(note.querySelector('p'))).toBe('A save adds no version.')
  })
})
