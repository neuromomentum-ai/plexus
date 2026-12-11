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
})
