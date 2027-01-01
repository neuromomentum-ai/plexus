import { expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mountsApps, settle, stubResizes } from '../testing'
import { sectionInSight, useSectionInSight } from './sections'

const { mount } = mountsApps()

// Fails without: the section in sight being the last one whose head has passed the row of links.
it('says which section is in sight', () => {
  expect(sectionInSight([120, 480, 900], 56)).toBe(0)
  expect(sectionInSight([-300, 40, 500], 56)).toBe(1)
  expect(sectionInSight([-900, -500, -20], 56)).toBe(2)
})

// Fails without: the headings read again on a scroll and a resize, and the window let go when the page is left.
it('follows the window until the page is left', async () => {
  const tops: Record<string, number> = { one: 0, two: 400 }
  let looked = 0
  const Page = defineComponent({
    setup() {
      const current = useSectionInSight(() => ['one', 'two'], () => ((looked += 1), 50))

      return () => h('div', [h('p', String(current.value)), ...['one', 'two'].map((id) => h('h2', { id }))])
    },
  })
  const { root, app } = mount(Page)

  for (const heading of root.querySelectorAll('h2')) {
    heading.getBoundingClientRect = () => ({ top: tops[heading.id]! }) as DOMRect
  }

  const after = async (event: string, two: number): Promise<string> => {
    tops.two = two
    window.dispatchEvent(new Event(event))
    await settle()

    return root.querySelector('p')!.textContent!
  }

  expect(await after('scroll', 30)).toBe('1')
  expect(await after('resize', 400)).toBe('0')

  const before = looked
  app.unmount()
  window.dispatchEvent(new Event('scroll'))
  window.dispatchEvent(new Event('resize'))
  document.dispatchEvent(new Event('focusin'))

  expect(looked).toBe(before)
})

// Fails without: the headings read again where rows shown or taken away change the page's height with no scroll.
it('reads again where the page changes its height', async () => {
  const resized = stubResizes()
  let looked = 0
  const Page = defineComponent({
    setup() {
      useSectionInSight(() => ['one'], () => ((looked += 1), 50))

      return () => h('h2', { id: 'one' })
    },
  })
  const { app } = mount(Page)
  await settle()
  const before = looked

  resized()
  expect(looked).toBe(before + 1)

  app.unmount()
  resized()
  expect(looked).toBe(before + 1)
  vi.unstubAllGlobals()
})

// Fails without: a section too near the page's end to reach the top never being marked.
it('takes the section that holds the focus, else the last, where the page can scroll no further', () => {
  expect(sectionInSight([-300, 40, 500, 700], 56, 2, true)).toBe(2)
  expect(sectionInSight([-300, 40, 500, 700], 56, -1, true)).toBe(3)
  expect(sectionInSight([-300, 40, 500, 700], 56, 0, true)).toBe(3)
  expect(sectionInSight([-300, 40, 500, 700], 56, 2, false)).toBe(1)
  expect(sectionInSight([-300, 40, 500, 700], 56, 1, true)).toBe(1)
  expect(sectionInSight([220, 520, 800], 67, 0, true)).toBe(0)
})

// Fails without: the end of the page and the focus read from the document, and a page that fits left at its first.
it('marks by the focus and the end of the page', async () => {
  const Page = defineComponent({
    setup() {
      const current = useSectionInSight(() => ['one', 'two', 'three'], () => 50)

      return () => h('div', [h('p', String(current.value)), ...['one', 'two', 'three'].map((id) => h('section', [h('h2', { id }), h('input')]))])
    },
  })
  const { root } = mount(Page)
  const tops: Record<string, number> = { one: 100, two: 300, three: 500 }

  for (const heading of root.querySelectorAll('h2')) {
    heading.getBoundingClientRect = () => ({ top: tops[heading.id]! }) as DOMRect
  }

  const page = document.documentElement
  const sized = (name: 'scrollHeight' | 'clientHeight', value: number): void => {
    Object.defineProperty(page, name, { configurable: true, value })
  }
  const marked = async (): Promise<string> => {
    await settle()

    return root.querySelector('p')!.textContent!
  }
  const scrolled = (to: number): Promise<string> => {
    vi.stubGlobal('scrollY', to)
    window.dispatchEvent(new Event('scroll'))

    return marked()
  }

  // A page that fits its window.
  sized('scrollHeight', 800)
  sized('clientHeight', 800)
  expect(await scrolled(0)).toBe('0')
  root.querySelectorAll('input')[1]!.focus()
  expect(await marked()).toBe('1')
  root.querySelectorAll('input')[0]!.focus()
  expect(await marked()).toBe('0')

  // A longer page, scrolled by hand with the focus nowhere in a section.
  root.querySelectorAll('input')[0]!.blur()
  sized('scrollHeight', 2000)
  expect(await scrolled(600)).toBe('0')
  expect(await scrolled(1199.5)).toBe('2')
  root.querySelectorAll('input')[1]!.focus()
  expect(await marked()).toBe('1')

  vi.unstubAllGlobals()
  Reflect.deleteProperty(page, 'scrollHeight')
  Reflect.deleteProperty(page, 'clientHeight')
})

// Fails without: the section passed taken by its place on the page, where the order of the list is not the order down it.
it('takes the section whose top passed the line last where two columns stand beside each other', () => {
  const tops = [100, 900, 100, 700, 1500]

  expect(sectionInSight(tops, 120)).toBe(0)
  expect(sectionInSight(tops, 120, 2)).toBe(2)
  expect(sectionInSight(tops, 750)).toBe(3)
  expect(sectionInSight(tops, 750, 2)).toBe(3)
  expect(sectionInSight(tops, 950)).toBe(1)
  expect(sectionInSight(tops, 50)).toBe(0)
})

// Fails without: a focused section counted as later by its place in the list at the page's end in two columns.
it('reads later down the page at its end', () => {
  const tops = [-700, 100, -700, -100, 500]

  expect(sectionInSight(tops, 120, 3, true)).toBe(4)
  expect(sectionInSight(tops, 120, 1, true)).toBe(1)
  expect(sectionInSight(tops, 120, 4, true)).toBe(4)
  expect(sectionInSight(tops, 120, -1, true)).toBe(4)
})
