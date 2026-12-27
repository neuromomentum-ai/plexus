import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import PageState from './PageState.vue'
import type { ResourceState } from '../resource'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

const status = (props: { state: ResourceState; look?: 'page' | 'part' }): HTMLElement => mount({ render: () => h(PageState, props) }).root.querySelector('[role="status"]')!

describe('PageState', () => {
  // Fails without: the 40 px mark in the page's status line, and the word's `sr-only plexus-wait` span beside it.
  it('a page that reads holds the mark and says Reading… once', () => {
    const element = status({ state: 'loading' })
    const word = element.querySelector('span')!

    expect(element.textContent).toBe('Reading…')
    expect(element.querySelector('svg.plexus-mark')!.getAttribute('width')).toBe('40')
    expect(['sr-only', 'plexus-wait'].filter((name) => word.classList.contains(name))).toHaveLength(2)
  })

  // Fails without: the part's look in PageState, which draws its words through ReadingMark.
  it('a part that reads holds the small mark before the word', () => {
    const element = status({ state: 'loading', look: 'part' })

    expect(element.querySelector('svg.plexus-mark')!.getAttribute('width')).toBe('16')
    expect(element.querySelector('.sr-only')).toBeNull()
    expect(element.textContent).toBe('Reading…')
  })

  // Fails without: the `loading` condition on the mark's two branches in PageState.
  it('no other state holds the mark', () => {
    const states = ['ready', 'failed', 'missing', 'forbidden'] as const
    const drawn = states.map((state) => status({ state }))

    expect(drawn.map((element) => element.querySelector('svg'))).toEqual([null, null, null, null])
    expect(drawn.map((element) => element.textContent)).toEqual(['', 'The dashboard could not read this. Reload the page.', 'There is no such thing here.', 'You may not view this.'])
  })
})
