import { describe, expect, it } from 'vitest'
import { parsed, written } from './duration'

describe('parsed', () => {
  // Fails without: the server's rule, a whole number from 1 of at most six digits, space, and a unit with or without its s.
  it.each([
    ['2 hours', { count: 2, unit: 'hour' }],
    ['1 hours', { count: 1, unit: 'hour' }],
    ['1 day', { count: 1, unit: 'day' }],
    ['999999 minutes', { count: 999999, unit: 'minute' }],
    ['2  hours', { count: 2, unit: 'hour' }],
    ['2\thours', { count: 2, unit: 'hour' }],
  ])('reads %j', (text, read) => {
    expect(parsed(text)).toEqual(read)
  })

  // Fails without: the trim the server makes before it matches.
  it('reads a text with spaces around it', () => {
    expect(parsed(' 2 hours ')).toEqual({ count: 2, unit: 'hour' })
  })

  // Fails without: refusing what the server refuses.
  it.each(['', '0 hours', '02 hours', '1.5 hours', '1000000 minutes', '2hours', '2 weeks', '2 Hours', 'hours', '2 hours\nmore', '\u00a02 hours'])('does not read %j', (text) => {
    expect(parsed(text)).toBeNull()
  })

  // Fails without: refusing a value that is no text.
  it.each([null, undefined, 2, ['2 hours'], { count: 2 }])('does not read %j', (value) => {
    expect(parsed(value)).toBeNull()
  })
})

describe('written', () => {
  // Fails without: one without its s and more with it, as the server's examples write them.
  it('writes one without an s and more with one', () => {
    expect(written(1, 'hour')).toBe('1 hour')
    expect(written(2, 'hour')).toBe('2 hours')
    expect(written(30, 'day')).toBe('30 days')
  })
})
