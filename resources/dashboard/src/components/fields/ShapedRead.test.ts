import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { nodeOfType } from '../../graph/testing'
import { mountsApps, words } from '../../testing'
import type { ShapedRow } from '../../values/shaped'
import ShapedRead from './ShapedRead.vue'

const { mount } = mountsApps()

const NODE = nodeOfType('reshape', 'transform', {
  gives: [
    { path: 'titles', type: 'string', list: true },
    { path: 'count', type: 'integer' },
    { path: 'odd', type: 'any' },
  ],
})

/** Under each name, the text of each line. */
function drawn(rows: ShapedRow[]): { root: HTMLElement; lines: string[][] } {
  const { root } = mount({ render: () => h(ShapedRead, { label: 'Values', rows, node: NODE }) })

  return { root, lines: [...root.querySelectorAll('dd > *')].map((one) => [...one.children].map(words)) }
}

describe('ShapedRead', () => {
  // Fails without: under each name its value, its actions in words and what it gives, a line each.
  it('draws a value, its actions and what it gives', () => {
    const { root, lines } = drawn([
      { name: 'titles', from: { path: 'nodes.pick.stories' }, then: [{ take: 'title' }, { first: 10 }] },
      { name: 'count', from: { path: 'nodes.pick.stories' }, then: [{ count: true }] },
      { name: 'headline', from: 'Top news of {{ input.day }}' },
      { name: 'odd', from: { path: '' } },
    ])

    expect([...root.querySelectorAll('dt')].map(words)).toEqual(['titles', 'count', 'headline', 'odd'])
    expect([...root.querySelectorAll('[data-path]')].map((piece) => piece.getAttribute('data-path'))).toEqual([
      'nodes.pick.stories',
      'nodes.pick.stories',
      'input.day',
    ])
    expect(lines.map((one) => one.slice(1))).toEqual([
      ['Take one field of each item: title', 'Keep the first: 10', 'Gives a list of texts.'],
      ['Count the items', 'Gives a whole number.'],
      [],
      [],
    ])
    expect(lines[2]![0]).toContain('Top news of')
  })

  // Fails without: a fixed value as it is, a yes or no in words, and the text of a join alone in the code font.
  it('draws a fixed value and what a join puts between the items', () => {
    const tags = { path: 'input.tags' }
    const { root, lines } = drawn([
      { name: 'language', from: { value: 'lt' } },
      { name: 'most', from: { value: 0 } },
      { name: 'open', from: { value: false } },
      { name: 'line', from: tags, then: [{ join: ' - ' }] },
      { name: 'rows', from: tags, then: [{ join: '\n' }] },
    ])

    expect(lines.slice(0, 3)).toEqual([['lt'], ['0'], ['No']])
    expect([lines[3]![1], lines[4]![1]]).toEqual(['Join into one text: -', 'Join into one text: a new line'])
    expect([...root.querySelectorAll('dd .font-mono')].map((one) => one.textContent)).toEqual([' - '])
  })

  // Fails without: a fixed value that is the empty text said as two quotes in the code font.
  it('says a fixed value that is the empty text', () => {
    const { root, lines } = drawn([{ name: 'language', from: { value: '' } }])

    expect(lines).toEqual([['""']])
    expect([...root.querySelectorAll('dd .font-mono')].map(words)).toEqual(['""'])
  })

  // Fails without: the empty text of a join's own said as two quotes, not as nothing.
  it('says the empty text of a join', () => {
    const { root } = drawn([{ name: 'line', from: { path: 'input.tags' }, then: [{ join: '' }] }])

    expect([...root.querySelectorAll('dd .font-mono')].map(words)).toEqual(['""'])
  })
})
