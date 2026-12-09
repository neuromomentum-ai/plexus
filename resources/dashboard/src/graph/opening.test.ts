import { describe, expect, it } from 'vitest'
import { opening, START_MARGIN } from './opening'

const card = (x: number, y: number, width = 240, height = 80) => ({ x, y, width, height })

describe('the view a canvas opens with', () => {
  it('is left to a fit when every card is in view at 100%', () => {
    expect(opening([card(0, 0), card(320, 0)], card(0, 0), { width: 1000, height: 600 })).toBeNull()
  })

  it('is 100% from the start when the cards are wider than the view', () => {
    const start = card(40, 300)

    expect(opening([start, card(2000, 300)], start, { width: 1000, height: 600 })).toEqual({
      x: START_MARGIN - 40,
      y: 600 / 2 - (300 + 80 / 2),
      zoom: 1,
    })
  })

  it('is 100% from the start when the cards are taller than the view', () => {
    const start = card(0, 0)

    expect(opening([start, card(0, 900)], start, { width: 1000, height: 600 })?.zoom).toBe(1)
  })

  it('counts the room a fit leaves around the cards', () => {
    // 920 wide: in view at 100% by itself, and not with the tenth a fit leaves free.
    const start = card(0, 0)

    expect(opening([start, card(680, 0)], start, { width: 1000, height: 600 })).not.toBeNull()
    expect(opening([start, card(660, 0)], start, { width: 1000, height: 600 })).toBeNull()
  })

  it('is left to a fit when there is no start, no card or no view yet', () => {
    expect(opening([card(0, 0), card(5000, 0)], null, { width: 1000, height: 600 })).toBeNull()
    expect(opening([], card(0, 0), { width: 1000, height: 600 })).toBeNull()
    expect(opening([card(0, 0), card(5000, 0)], card(0, 0), { width: 0, height: 0 })).toBeNull()
  })

  it('leaves out a card with no finite place or size', () => {
    const start = card(0, 0)

    expect(opening([start, card(Number.NaN, 0), { x: 0, y: 0, width: Number.POSITIVE_INFINITY, height: 80 }], start, { width: 1000, height: 600 })).toBeNull()
  })
})
