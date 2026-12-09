import { describe, expect, it } from 'vitest'
import { counted, wideHeading } from './wide'

describe('wideHeading', () => {
  it('names the node and the field', () => {
    expect(wideHeading('answer', 'Instructions')).toBe('answer: Instructions')
  })
})

describe('counted', () => {
  it('counts the characters and the lines of a text', () => {
    expect(counted('')).toBe('0 characters, 1 line')
    expect(counted('a')).toBe('1 character, 1 line')
    expect(counted('ab\ncd')).toBe('5 characters, 2 lines')
    expect(counted('ab\n')).toBe('3 characters, 2 lines')
  })

  it('counts a line ending of two characters as one line', () => {
    expect(counted('a\r\nb\r\nc')).toBe('7 characters, 3 lines')
  })

  it('counts a letter with a mark and a picture as one character each', () => {
    expect(counted('ąžuolas 🌳')).toBe('9 characters, 1 line')
  })

  it('groups the thousands', () => {
    expect(counted('x'.repeat(11842))).toBe('11,842 characters, 1 line')
    expect(counted('x\n'.repeat(1199) + 'x')).toBe('2,399 characters, 1,200 lines')
  })

  it('answers for a text of fifty thousand characters', () => {
    expect(counted('x'.repeat(50000))).toBe('50,000 characters, 1 line')
  })
})
