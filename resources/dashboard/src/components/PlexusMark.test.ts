import { describe, expect, it } from 'vitest'
import PlexusMark from './PlexusMark.vue'
import { LOGO_PATH, MARK_ROUTES } from '../mark'
import { mountsApps } from '../testing'
import { h } from 'vue'

const { mount } = mountsApps()

const drawn = (props: { size: number; moving?: boolean }): SVGSVGElement => mount({ render: () => h(PlexusMark, props) }).root.querySelector('svg')!

const attributes = (of: Element): Record<string, string> => Object.fromEntries([...of.attributes].map((one) => [one.name, one.value]))

describe('PlexusMark', () => {
  // Fails without: `plexus-mark` alone on the svg where `moving` is not set, and its one path with no class.
  it('the still logo is the head\'s one path', () => {
    const svg = drawn({ size: 22 })

    expect(attributes(svg)).toEqual({ 'aria-hidden': 'true', width: '22', height: '22', viewBox: '0 0 22 22', class: 'plexus-mark' })
    expect([...svg.querySelectorAll('path')].map(attributes)).toEqual([{ d: LOGO_PATH }])
  })

  // Fails without: the mark's classes, the dimmed whole path, the three routes of `pathLength` 1 and `aria-hidden`.
  it('the moving mark draws the whole logo and its three routes', () => {
    const svg = drawn({ size: 40, moving: true })
    const [whole, ...runs] = [...svg.querySelectorAll('path')]

    expect(['plexus-mark', 'plexus-wait'].filter((name) => svg.classList.contains(name))).toHaveLength(2)
    expect([svg.getAttribute('width'), svg.getAttribute('aria-hidden')]).toEqual(['40', 'true'])
    expect([whole!.getAttribute('class'), whole!.getAttribute('d')]).toEqual(['plexus-mark-whole', LOGO_PATH])
    expect(runs.map((path) => [path.getAttribute('class'), path.getAttribute('pathLength'), path.getAttribute('d')])).toEqual(MARK_ROUTES.map((route) => ['plexus-mark-run', '1', route]))
  })
})
