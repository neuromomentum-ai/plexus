import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps, PlaceStub, words } from '../testing'
import HolderRows from './HolderRows.vue'

const { mount } = mountsApps()

describe('HolderRows', () => {
  // Fails without: a row for each holding version with the way to its canvas, and what its copy comes to in the ink the page's words ask for.
  it('lists the versions that hold a thing, each with what the page says of its copy', () => {
    const holders = [
      { id: 7, number: 3, hash: 'a'.repeat(64), state: 'active', flow: { slug: 'support', name: 'Support' } },
      { id: 8, number: 1, hash: 'b'.repeat(64), state: 'draft', flow: { slug: 'news', name: 'News' } },
    ]
    const said = (holder: { state: string }) => (holder.state === 'active' ? { text: 'Holds another copy.', warn: true } : { text: 'Holds it.', warn: false })
    const { root } = mount({ render: () => h(HolderRows, { holders, words: said }) }, { before: (app) => app.component('RouterLink', PlaceStub) })
    const rows = [...root.querySelectorAll('li')]

    expect(rows.map((row) => words(row.querySelector('a')))).toEqual(['Support, version 3', 'News, version 1'])
    expect(JSON.parse(rows[0]!.querySelector('a')!.getAttribute('href')!)).toEqual({ name: 'canvas', params: { slug: 'support', number: '3' } })
    expect(rows.map((row) => [words(row.lastElementChild), row.lastElementChild?.classList.contains('text-warn-ink')])).toEqual([
      ['Holds another copy.', true],
      ['Holds it.', false],
    ])
  })
})
