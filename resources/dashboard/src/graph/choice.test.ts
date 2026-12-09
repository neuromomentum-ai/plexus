import { describe, expect, it } from 'vitest'
import { follow, inside, toggled } from './choice'

describe('toggled', () => {
  it('adds an id that is not chosen, last', () => {
    // Fails without: the `[...ids, id]` branch of toggled().
    expect(toggled(['a', 'b'], 'c')).toEqual(['a', 'b', 'c'])
    expect(toggled([], 'a')).toEqual(['a'])
  })

  it('takes out an id that is chosen and keeps the order of the rest', () => {
    // Fails without: the `filter` branch of toggled().
    expect(toggled(['a', 'b', 'c'], 'b')).toEqual(['a', 'c'])
    expect(toggled(['a'], 'a')).toEqual([])
  })

  it('does not change the array it is given', () => {
    // Pin: toggled() answers a new array.
    const ids = ['a', 'b']

    toggled(ids, 'c')
    toggled(ids, 'a')

    expect(ids).toEqual(['a', 'b'])
  })
})

describe('inside', () => {
  const rects = new Map([
    ['a', { x: 0, y: 0, width: 100, height: 50 }],
    ['b', { x: 200, y: 0, width: 100, height: 50 }],
    ['c', { x: 0, y: 200, width: 100, height: 50 }],
  ])

  it('gives the cards wholly inside the box, in the map order', () => {
    // Fails without: the four containment tests of inside().
    expect(inside(rects, { x: -10, y: -10, width: 400, height: 300 })).toEqual(['a', 'b', 'c'])
    expect(inside(rects, { x: -10, y: -10, width: 120, height: 70 })).toEqual(['a'])
  })

  it('leaves out a card that is only half inside', () => {
    // Fails without: the right and bottom edge tests of inside().
    expect(inside(rects, { x: 0, y: 0, width: 50, height: 50 })).toEqual([])
    expect(inside(rects, { x: 0, y: 0, width: 100, height: 30 })).toEqual([])
    // Fails without: the left and top edge tests of inside().
    expect(inside(rects, { x: 10, y: 0, width: 400, height: 60 })).toEqual(['b'])
    expect(inside(rects, { x: 0, y: 10, width: 120, height: 60 })).toEqual([])
  })

  it('takes a card that fills the box exactly', () => {
    // Pin: an edge on an edge is inside (<=, not <).
    expect(inside(rects, { x: 0, y: 0, width: 100, height: 50 })).toEqual(['a'])
  })

  it('normalises a box dragged up or left', () => {
    // Fails without: the normalising of a negative width and height in inside().
    expect(inside(rects, { x: 310, y: 60, width: -320, height: -70 })).toEqual(['a', 'b'])
    expect(inside(rects, { x: 110, y: 60, width: -120, height: -70 })).toEqual(['a'])
  })

  it('gives nothing for an empty box and for no cards', () => {
    // A pin: the empty box lies inside card `a`, which two edge tests of inside() shut out at once (left and right, top and
    // bottom), so no one test taken out makes it fail.
    expect(inside(rects, { x: 20, y: 20, width: 0, height: 0 })).toEqual([])
    expect(inside(new Map(), { x: 0, y: 0, width: 500, height: 500 })).toEqual([])
  })
})

describe('follow', () => {
  /** A set that counts what is written to it: the drawing draws a card again for each id added or taken out. */
  class Counted extends Set<string> {
    writes: string[] = []

    override add(id: string): this {
      // Set's constructor adds before the field is made.
      this.writes?.push(`+${id}`)

      return super.add(id)
    }

    override delete(id: string): boolean {
      this.writes.push(`-${id}`)

      return super.delete(id)
    }
  }

  it('makes the set hold the choice, and answers the ids it took out or added', () => {
    // Fails without: the loop of follow() that takes out what is no longer chosen.
    const set = new Counted(['a', 'b'])

    expect(follow(set, ['b', 'c'])).toEqual(['a', 'c'])
    expect([...set].sort()).toEqual(['b', 'c'])
  })

  it('writes only the ids whose state changed: a choice of two hundred that gains one writes one', () => {
    // Fails without: the `has` tests of follow() (a set cleared and filled again writes every id).
    const ids = Array.from({ length: 200 }, (_, i) => `n${i}`)
    const set = new Counted(ids)
    set.writes = []

    expect(follow(set, [...ids, 'n200'])).toEqual(['n200'])
    expect(set.writes).toEqual(['+n200'])

    set.writes = []
    expect(follow(set, [...ids, 'n200'])).toEqual([])
    expect(set.writes).toEqual([])
  })
})
