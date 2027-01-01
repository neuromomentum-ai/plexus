import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { TOKEN } from '../tokens'
import { flush, mountsApps, press, words } from '../testing'
import CopyLine from './CopyLine.vue'

const { mount } = mountsApps()

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('CopyLine', () => {
  // Fails without: the text copied, and a line that says whether it was.
  it.each([
    ['copies', () => Promise.resolve(), TOKEN.copied],
    ['cannot copy', () => Promise.reject(new Error('refused')), TOKEN.notCopied],
  ])('says when it %s', async (_, write, says) => {
    const written = vi.fn(write)
    vi.stubGlobal('isSecureContext', true)
    vi.stubGlobal('navigator', { clipboard: { writeText: written } })
    const { root } = mount(defineComponent({ setup: () => () => h(CopyLine, { label: 'Copy the address', text: 'https://example.test/hook' }) }))
    expect(words(root.querySelector('[role="status"]')!)).toBe('')

    await press(root, 'Copy the address')
    await flush()

    expect(written).toHaveBeenCalledWith('https://example.test/hook')
    expect(words(root.querySelector('[role="status"]')!)).toBe(says)
  })

  // Fails without: a button among several named for what it copies, to one who does not see the page.
  it('takes words that are read and not seen into its name', () => {
    const { root } = mount(defineComponent({ setup: () => () => h(CopyLine, { label: 'Copy', of: 'Asked', text: 'x' }) }))
    const button = root.querySelector('button')!

    expect(button.getAttribute('aria-label')).toBe('Copy, Asked')
    expect(button.textContent).toBe('Copy')
  })
})
