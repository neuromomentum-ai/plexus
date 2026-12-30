import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps } from '../testing'
import MapCount from './MapCount.vue'

const { mount } = mountsApps()

const drawn = (said: number | string): Element =>
  mount({ render: () => h(MapCount, { said, waits: false }) }).root.firstElementChild!

describe('MapCount', () => {
  // Fails without: a count drawn as a badge in the card, and a loop's line as it is, under the card.
  it.each<[string | number, string, boolean]>([
    [12, '12×', false],
    ['12 of 12, 1 skipped', '12 of 12, 1 skipped', true],
  ])('draws %j', (said, words, under) => {
    expect(drawn(said).textContent).toBe(words)
    expect(drawn(said).classList.contains('top-full')).toBe(under)
  })
})
