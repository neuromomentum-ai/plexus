import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import StaleRow from './StaleRow.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

const WORDS = { readNow: 'Read it now', newTab: '(new tab)', saving: 'Saving', saveOver: 'Save over it' }

describe('StaleRow', () => {
  // Fails without: the link to the page as it is now, the button saying the save-over words and its emit.
  it('draws the link and the save-over button and emits overwrite', async () => {
    let overwrites = 0
    const { root } = mount({ render: () => h(StaleRow, { href: '/knowledge/a', busy: false, overwriting: false, words: WORDS, onOverwrite: () => overwrites++ }) })
    await nextTick()
    const link = root.querySelector('a')!
    const button = root.querySelector('button')!

    expect(link.getAttribute('href')).toBe('/knowledge/a')
    expect(link.getAttribute('target')).toBe('_blank')
    expect(words(link)).toBe('Read it now (new tab)')
    expect(words(button)).toBe('Save over it')
    expect(button.hasAttribute('aria-disabled')).toBe(false)

    button.click()

    expect(overwrites).toBe(1)
  })

  // Fails without: no link is drawn for a page with no address, and a busy overwrite says Saving and is aria-disabled.
  it('draws no link without an address and says Saving while overwriting', async () => {
    const { root } = mount({ render: () => h(StaleRow, { href: null, busy: true, overwriting: true, words: WORDS }) })
    await nextTick()

    expect(root.querySelector('a')).toBeNull()
    expect(words(root.querySelector('button'))).toBe('Saving')
    expect(root.querySelector('button')!.getAttribute('aria-disabled')).toBe('true')
  })
})
