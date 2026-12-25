import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { sevenRuns } from '../chain/fixture'
import { mountsApps } from '../testing'
import ChainTrack from './ChainTrack.vue'

const { mount } = mountsApps()

/** The side of its bar that the word of an ended run stands on. */
function sideOf(from: number, to: number, duration_ms: number, track = 255): 'before' | 'after' | 'inside' {
  const row = { ...sevenRuns().rows[0]!, status: 'done', expired: false, duration_ms }
  const { root } = mount({ render: () => h(ChainTrack, { row, span: { from, to, open: false, mark: false }, intervals: 5, track }) })
  const words = root.querySelector('[data-part="track"] > span:last-child')!

  return words.classList.contains('mr-[7px]') ? 'before' : words.classList.contains('ml-[7px]') ? 'after' : 'inside'
}

describe('the word beside a bar', () => {
  // Fails without: a time that fits right of its bar standing there, however near the axis's end the bar stops.
  it('stands right of an ended bar where it fits', () => {
    expect(sideOf(0.1, 0.78, 1800)).toBe('after')
  })

  // Fails without: the room taken from the track's real width, so that rows of a wide box jump to the left.
  it.each([
    [432, 'after'],
    [255, 'inside'],
    [0, 'inside'],
  ])('on a track of %i px stands %s a bar that begins the axis', (track, side) => {
    expect(sideOf(0, 0.825, 2250, track)).toBe(side)
  })

  // Fails without: the same width deciding for a bar that has room before it.
  it('goes left of the same bar end on the narrowest track', () => {
    expect(sideOf(0.4, 0.825, 2250)).toBe('before')
  })

  // Fails without: the room on the right measured by the word's own length.
  it('goes left when it is too long for the room that is left', () => {
    expect(sideOf(0.5, 0.7, (23 * 60 + 59) * 60_000)).toBe('before')
  })

  // Fails without: a word kept inside the track when its bar reaches the axis's end.
  it("goes left of a bar that ends at the axis's end", () => {
    expect(sideOf(0.6, 1, 1800)).toBe('before')
  })
})
