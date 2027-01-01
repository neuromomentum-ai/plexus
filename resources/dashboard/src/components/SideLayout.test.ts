import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import SideLayout from './SideLayout.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

type Props = InstanceType<typeof SideLayout>['$props']

const part = (name: string) => () => h('p', name)
const all = { before: part('before'), default: part('main'), side: part('side') }
const draw = (props: Props, slots: Record<string, () => unknown> = all): Element =>
  mount({ render: () => h(SideLayout, props, slots) }).root.firstElementChild!

const grid = (root: Element): Element => root.firstElementChild!
const read = (root: Element): string[] => [...grid(root).children].map((child) => child.textContent!)
const wears = (element: Element, ending: string): boolean => [...element.classList].some((name) => name.endsWith(ending))

describe('SideLayout', () => {
  // Fails without: the three parts standing in the document in the order one column reads them.
  it('draws what is before the side, the main part and the side in that order', () => {
    expect(read(draw({ shape: 'read' }))).toEqual(['before', 'main', 'side'])
  })

  // Fails without: a page with no side drawing neither the side nor what stands over it.
  it('draws the main part alone where there is no side', () => {
    const root = draw({ shape: 'read', side: false })

    expect(read(root)).toEqual(['main'])
    expect(wears(grid(root), '_minmax(320px,520px)]')).toBe(false)
  })

  // Fails without: the main part spanning two rows only where something stands over the side.
  it('lays two rows only with something before the side', () => {
    expect(wears(grid(draw({ shape: 'read' })), ':grid-rows-[auto_1fr]')).toBe(true)
    expect(wears(grid(draw({ shape: 'read' }, { default: part('main'), side: part('side') })), ':grid-rows-[auto_1fr]')).toBe(false)
  })

  // Fails without: a form's column staying in view while the form is scrolled.
  it('keeps the side of a form and of a writing form in view', () => {
    for (const shape of ['form', 'writing'] as const) {
      expect(wears(grid(draw({ shape })).lastElementChild!, ':sticky')).toBe(true)
    }
  })

  // Fails without: the side of a page read or of fields staying where it stands.
  it('lets the side of a page read and of a wide page scroll with the page', () => {
    for (const shape of ['read', 'wide'] as const) {
      expect(wears(grid(draw({ shape })).lastElementChild!, ':sticky')).toBe(false)
    }
  })
})
