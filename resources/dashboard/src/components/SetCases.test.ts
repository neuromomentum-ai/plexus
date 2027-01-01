import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import SetCases from './SetCases.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

const draw = (cases: { id: string; group: string }[], groups: number): Element =>
  mount({ render: () => h(SetCases, { id: 'its', cases, groups }) }).root.firstElementChild!

const rows = (root: Element): string[] => [...root.querySelectorAll('li')].map((row) => words(row))

describe('SetCases', () => {
  // Fails without: the count of the cases and groups, and a row of id and group for each case.
  it('counts the cases and lists each with its group', () => {
    const root = draw(
      [
        { id: 'declining-1', group: 'declining' },
        { id: 'declining-2', group: 'declining' },
        { id: 'answering-1', group: 'answering' },
        { id: 'answering-2', group: 'answering' },
      ],
      2,
    )

    expect(words(root.querySelector('h2'))).toBe('Its cases')
    expect(words(root.querySelector('p'))).toBe('4 cases in 2 groups.')
    expect(rows(root)).toEqual(['declining-1 declining', 'declining-2 declining', 'answering-1 answering', 'answering-2 answering'])
  })

  // Fails without: one case and one group said in the singular.
  it('says one case in one group', () => {
    expect(words(draw([{ id: 'one', group: 'g' }], 1).querySelector('p'))).toBe('1 case in 1 group.')
  })
})
