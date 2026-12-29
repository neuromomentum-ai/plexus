import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { LinkStub, mountsApps } from '../testing'
import FilterBar from './FilterBar.vue'

const { mount } = mountsApps()

describe('FilterBar', () => {
  // Fails without: the page's choices inside the form, a submit that tells the page and sends nothing itself, and Clear that leads to the list unfiltered.
  it("holds a list's choices, tells the page to show without sending the form, and leads to the list unfiltered", () => {
    const show = vi.fn()
    const { root } = mount(
      { render: () => h(FilterBar, { clear: '/runs', onShow: show }, () => h('select', { 'aria-label': 'Status' })) },
      { before: (app) => app.component('RouterLink', LinkStub) },
    )
    const sent = new Event('submit', { cancelable: true })
    root.querySelector('form')!.dispatchEvent(sent)

    expect(show).toHaveBeenCalledOnce()
    expect(sent.defaultPrevented).toBe(true)
    expect(root.querySelector('form button[type="submit"]')?.textContent).toBe('Show')
    expect(root.querySelector('form select')?.getAttribute('aria-label')).toBe('Status')
    expect(root.querySelector('form a')?.getAttribute('href')).toBe('/runs')
  })
})
