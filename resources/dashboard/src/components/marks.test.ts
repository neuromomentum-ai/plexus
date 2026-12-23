import { describe, expect, it } from 'vitest'
import { h, nextTick, type Component } from 'vue'
import ChevronMark from './ChevronMark.vue'
import CrossMark from './CrossMark.vue'
import InfoMark from './InfoMark.vue'
import WarnDot from './WarnDot.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

async function drawn(mark: Component): Promise<SVGElement> {
  const { root } = mount({ render: () => h(mark, { class: 'given' }) })
  await nextTick()

  return root.querySelector('svg')!
}

const frame = (svg: SVGElement): (string | null)[] => [svg.getAttribute('aria-hidden'), svg.getAttribute('width'), svg.getAttribute('height'), svg.getAttribute('viewBox')]
const paths = (svg: SVGElement): (string | null)[] => [...svg.querySelectorAll('path')].map((path) => path.getAttribute('d'))

describe('the small marks', () => {
  // Fails without: the warning dot is not drawn, or is read aloud, or the class a place gives it is lost.
  it('draws WarnDot as a circle on a 14 unit frame', async () => {
    const svg = await drawn(WarnDot)

    expect(frame(svg)).toEqual(['true', '14', '14', '0 0 14 14'])
    expect(svg.classList.contains('given')).toBe(true)
    expect([...svg.querySelectorAll('circle')].map((circle) => [circle.getAttribute('cx'), circle.getAttribute('cy'), circle.getAttribute('r')])).toEqual([['7', '7', '3.5']])
  })

  // Fails without: the information mark has no ring or no sign inside it, or the class a place gives it is lost.
  it('draws InfoMark as a ring with a sign on a 16 unit frame', async () => {
    const svg = await drawn(InfoMark)

    expect(frame(svg)).toEqual(['true', '16', '16', '0 0 16 16'])
    expect(svg.classList.contains('given')).toBe(true)
    expect(svg.querySelectorAll('circle')).toHaveLength(1)
    expect(paths(svg)).toEqual(['M8 7.3v3.4M8 5v.2'])
  })

  // Fails without: a select or a disclosure shows no chevron, or the class a place gives it is lost.
  it('draws ChevronMark as one stroke on a 12 unit frame', async () => {
    const svg = await drawn(ChevronMark)

    expect(frame(svg)).toEqual(['true', '12', '12', '0 0 12 12'])
    expect(svg.classList.contains('given')).toBe(true)
    expect(paths(svg)).toEqual(['M3 4.5l3 3 3-3'])
  })

  // Fails without: an errored evaluation shows no cross, or the class a place gives it is lost.
  it('draws CrossMark as two strokes on a 14 unit frame', async () => {
    const svg = await drawn(CrossMark)

    expect(frame(svg)).toEqual(['true', '14', '14', '0 0 14 14'])
    expect(svg.classList.contains('given')).toBe(true)
    expect(paths(svg)).toEqual(['M3 3l8 8M11 3l-8 8'])
  })
})
