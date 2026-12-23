import { describe, expect, it } from 'vitest'
import CrumbSlash from './CrumbSlash.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('CrumbSlash', () => {
  // Fails without: the separator's draw, so a breadcrumb's slash is missing or read aloud by a screen reader.
  it('draws a slash that is hidden from a reader', () => {
    const { root } = mount(CrumbSlash)
    const slash = root.querySelector('span')!

    expect(slash.textContent).toBe('/')
    expect(slash.getAttribute('aria-hidden')).toBe('true')
  })
})
