import { expect, it, vi } from 'vitest'
import { h } from 'vue'
import { mountsApps } from '../testing'
import SettingsLinks from './SettingsLinks.vue'

const { mount } = mountsApps()

const sections = ['Providers', 'Models', 'Limits', 'Keeping and mail', "The application's wiring"].map((words, at) => ({ id: `part-${at}`, words }))
const shown = (go = vi.fn()) => mount({ render: () => h(SettingsLinks, { sections, current: 2, onGo: go }) }).root
const links = (root: ParentNode): HTMLAnchorElement[] => [...root.querySelectorAll('a')]

// Fails without: a link to each section in the page's order, in a list in a named nav.
it('links to the five sections in order', () => {
  const root = shown()

  expect(root.querySelector('nav')!.getAttribute('aria-label')).toBe('Sections of the settings')
  expect(links(root).map((link) => [link.textContent!.trim(), link.getAttribute('href')])).toEqual(sections.map(({ words, id }) => [words, `#${id}`]))
  expect(root.querySelectorAll('nav ul > li > a')).toHaveLength(5)
})

// Fails without: the section in sight marked for the eye and for one who does not see the page, and no other.
it('marks the link of the section in sight alone', () => {
  const root = shown()

  expect(links(root).map((link) => link.getAttribute('aria-current'))).toEqual([null, null, 'location', null, null])
  expect(links(root).map((link) => link.classList.contains('underline'))).toEqual([false, false, true, false, false])
})

// Fails without: the press held and told to the page, so that the address stays as it is.
it('tells which link was pressed and does not follow it', () => {
  const go = vi.fn()
  const press = new MouseEvent('click', { bubbles: true, cancelable: true })
  links(shown(go))[3]!.dispatchEvent(press)

  expect(go).toHaveBeenCalledExactlyOnceWith('part-3')
  expect(press.defaultPrevented).toBe(true)
})
