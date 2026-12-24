import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import TriangleMark from './TriangleMark.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

async function drawn(props: { size: number } & ({ drawing: 14; split?: boolean } | { drawing: 16 })): Promise<SVGElement> {
  const { root } = mount({ render: () => h(TriangleMark, { ...props, class: 'mark' }) })
  await nextTick()

  return root.querySelector('svg')!
}

describe('TriangleMark', () => {
  // Fails without: the size, the drawing's viewBox or the class a place gives the mark reach the svg, or the mark is read aloud.
  it('draws the svg at its size, on its drawing, with the class it is given, hidden from a reader', async () => {
    const svg = await drawn({ size: 13, drawing: 16 })

    expect(svg.getAttribute('width')).toBe('13')
    expect(svg.getAttribute('height')).toBe('13')
    expect(svg.getAttribute('viewBox')).toBe('0 0 16 16')
    expect(svg.getAttribute('class')).toBe('mark')
    expect(svg.getAttribute('aria-hidden')).toBe('true')
    expect([...svg.querySelectorAll('path')].map((path) => path.getAttribute('d'))).toEqual(['M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2'])
  })

  // Fails without: the 14 unit drawing is not one path with its own viewBox.
  it('draws the 14 unit triangle as one path', async () => {
    const one = await drawn({ size: 14, drawing: 14 })

    expect(one.getAttribute('viewBox')).toBe('0 0 14 14')
    expect([...one.querySelectorAll('path')].map((path) => path.getAttribute('d'))).toEqual(['M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1'])
  })

  // Fails without: `split` leaves the triangle and its sign in one path.
  it('draws the 14 unit triangle as two paths when it is split', async () => {
    const two = await drawn({ size: 12, drawing: 14, split: true })

    expect([...two.querySelectorAll('path')].map((path) => path.getAttribute('d'))).toEqual(['M7 1.5L13 12.5H1Z', 'M7 5.5v3.2M7 10.6v.1'])
  })
})
