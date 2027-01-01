import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { configuredAt, mountsApps, words } from '../testing'
import LastChanges from './LastChanges.vue'

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

const LINES = [
  { key: 2, who: 'ada:', said: 'added the judge.' },
  { key: 1, who: 'eve:', said: 'the set was saved.' },
]
const ALL = { to: { name: 'case-changes', params: { slug: 'news' } }, text: 'All changes of its cases' }

const drawn = (level: 2 | 3, lines: typeof LINES): HTMLElement =>
  mount(
    { render: () => h(LastChanges, { id: 'last', level, all: ALL, none: 'No change is recorded.', lines }) },
    { before: (app) => app.use(router) },
  ).root

describe('LastChanges', () => {
  // Fails without: the heading at the level given, the link to all the changes and who in the muted ink before what was said.
  it.each([2, 3] as const)('draws the heading at level %i, the link and a line for each change', (level) => {
    const root = drawn(level, LINES)
    const link = root.querySelector('a')!

    expect([words(root.querySelector(`h${level}#last`)), words(link), link.getAttribute('href')]).toEqual(['Its last changes', ALL.text, '/plexus/flows/news/case-changes'])
    expect([...root.querySelectorAll('li')].map((line) => [words(line.querySelector('span.text-muted')), words(line)])).toEqual([
      ['ada:', 'ada: added the judge.'],
      ['eve:', 'eve: the set was saved.'],
    ])
  })

  // Fails without: the sentence of none in place of an empty list.
  it('says none where there is no change', () => {
    const root = drawn(2, [])

    expect(words(root.querySelector('p'))).toBe('No change is recorded.')
    expect(root.querySelector('ul')).toBeNull()
  })

  // Fails without: the list named by the heading.
  it('names the list by the heading', () => {
    expect(drawn(3, LINES).querySelector('ul')!.getAttribute('aria-labelledby')).toBe('last')
  })
})
