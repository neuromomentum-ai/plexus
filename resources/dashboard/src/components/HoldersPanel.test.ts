import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { AnchorStub, mountsApps, words } from '../testing'
import HoldersPanel from './HoldersPanel.vue'

const { mount } = mountsApps()

const HOLDER = { id: 1, number: 2, hash: 'd'.repeat(64), state: 'active', flow: { slug: 'news', name: 'The news' } }

const drawn = (holders: (typeof HOLDER)[]): HTMLElement =>
  mount(
    { render: () => h(HoldersPanel, { id: 'held', lead: 'Each keeps its copy.', holders, words: () => ({ text: 'Holds it.', warn: false }) }) },
    { before: (app) => app.component('RouterLink', AnchorStub) },
  ).root

describe('HoldersPanel', () => {
  // Fails without: the sentence of none in place of an empty list of holders.
  it('says none where no version holds it', () => {
    const root = drawn([])

    expect([...root.querySelectorAll('p')].map(words)).toEqual(['Each keeps its copy.', 'No version holds it yet.'])
    expect(root.querySelector('ul')).toBeNull()
  })

  // Fails without: a row for each holder, in the page's words, under the heading that names the panel and its lead.
  it('draws the holders under the heading and the lead', () => {
    const root = drawn([HOLDER])

    expect(words(root.querySelector(`#${root.querySelector('section')!.getAttribute('aria-labelledby')}`))).toBe('Versions that hold it')
    expect(words(root.querySelector('p'))).toBe('Each keeps its copy.')
    expect(root.querySelectorAll('li')).toHaveLength(1)
    expect(words(root.querySelector('li'))).toContain('Holds it.')
  })
})
