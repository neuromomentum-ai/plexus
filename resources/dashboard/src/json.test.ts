import { describe, expect, it } from 'vitest'
import { cut, lineJson, prettyJson } from './json'

describe('cut', () => {
  it('leaves a value whose strings are short as it is, and says nothing was cut', () => {
    const value = { a: 'abc', b: [1, null, true, 'de'] }

    expect(cut(value, 5)).toEqual({ value, cut: false })
  })

  it('keeps a string of exactly the limit', () => {
    expect(cut('abcde', 5)).toEqual({ value: 'abcde', cut: false })
  })

  it('cuts a string over the limit and counts what is left out', () => {
    expect(cut('abcdefgh', 5)).toEqual({ value: 'abcde… (3 more characters)', cut: true })
  })

  it('says "1 more character" in the singular', () => {
    expect(cut('abcdef', 5).value).toBe('abcde… (1 more character)')
  })

  it('cuts strings however deep they lie', () => {
    const result = cut({ a: [{ b: 'xxxxxxx' }], c: 'y' }, 3)

    expect(result).toEqual({ value: { a: [{ b: 'xxx… (4 more characters)' }], c: 'y' }, cut: true })
  })

  it('does not change the value it was given', () => {
    const value = { a: 'xxxxxxx' }
    cut(value, 3)

    expect(value).toEqual({ a: 'xxxxxxx' })
  })

  it('counts characters, not the halves of a pair', () => {
    expect(cut('😀😀😀😀', 2)).toEqual({ value: '😀😀… (2 more characters)', cut: true })
  })

  it('passes numbers, booleans and null through', () => {
    expect(cut(null, 1)).toEqual({ value: null, cut: false })
    expect(cut(12, 1)).toEqual({ value: 12, cut: false })
    expect(cut(false, 1)).toEqual({ value: false, cut: false })
  })
})

// Fails without: prettyJson writing nothing for a value JSON cannot hold (undefined), where the page shows the word null.
it('writes a value as JSON indented by two, and undefined as null', () => {
  expect(prettyJson({ a: [1] })).toBe('{\n  "a": [\n    1\n  ]\n}')
  expect(prettyJson(undefined)).toBe('null')
})

// Fails without: lineJson writing nothing for a value JSON cannot hold (undefined), or breaking the line.
it('writes a value as JSON on one line, and undefined as null', () => {
  expect(lineJson({ a: [1] })).toBe('{"a":[1]}')
  expect(lineJson(undefined)).toBe('null')
})
