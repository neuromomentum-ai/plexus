import { describe, expect, it } from 'vitest'
import icon from '../components/TypeIcon.vue?raw'
import { BUILT_IN_TYPES } from './builtIn'
import { typeWords } from './shape'

describe('BUILT_IN_TYPES', () => {
  it('is what the node types are worded by, and a type of the host is worded as stored', () => {
    for (const row of BUILT_IN_TYPES) {
      expect(typeWords(row.type)).toBe(row.words)
    }

    expect(typeWords('acme.own')).toBe('acme.own')
  })

  // Fails without: a built-in type added to the table and left without a mark of its own.
  it('has a mark of its own drawn for each type', () => {
    for (const row of BUILT_IN_TYPES) {
      expect(icon, row.type).toContain(`type === '${row.type}'`)
    }
  })

  // Fails without: the two types that wait left out of the table, or standing in a group of their own out of order.
  it('ends with the two types that wait, in a group of their own after the others', () => {
    expect([...new Set(BUILT_IN_TYPES.map((row) => row.group))]).toEqual(['A model decides', 'Code decides', 'Start and end', 'People and time'])
    expect(BUILT_IN_TYPES.slice(-2)).toEqual([
      { type: 'approval', words: 'Approval', group: 'People and time', line: "Waits for a person's yes or no", waits: true },
      { type: 'delay', words: 'Delay', group: 'People and time', line: 'Waits a set time', waits: true },
    ])
    expect(BUILT_IN_TYPES.filter((row) => row.waits === true)).toHaveLength(2)
  })
})
