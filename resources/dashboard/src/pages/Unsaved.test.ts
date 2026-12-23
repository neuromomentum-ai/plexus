import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import Unsaved from './Unsaved.vue'
import { read, write, type Entry, type Place } from '../drafts/store'
import { draftEntry, writtenWhileAsked } from '../drafts/testing'
import { pageTitle } from '../navigation'
import { secondaryButton28Class } from '../style'
import { configuredAt, mountsApps, settleTimers, words } from '../testing'

const entry = (place: Place, id: string, over: Partial<Entry> = {}) => draftEntry(place, id, { written: '2026-12-23T09:10:00', ...over })

const { mount } = mountsApps()

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-23T10:00:00'))
  localStorage.clear()
  configuredAt('/plexus', 'anna')
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
  localStorage.clear()
})

async function opened(): Promise<{ root: HTMLElement; at: () => string }> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/unsaved', name: 'unsaved', component: Unsaved },
      { path: '/:rest(.*)*', component: { render: () => null } },
    ],
  })
  await router.push('/unsaved')
  const { root } = mount({ render: () => h(RouterView) }, { tag: 'main', before: (app) => app.use(router) })
  await settleTimers()

  return { root, at: () => router.currentRoute.value.fullPath }
}

/** A row's words: its name, its kind, when it was written and until when it is kept. */
const rows = (root: HTMLElement): string[] => [...root.querySelectorAll('li')].map((row) => [...row.querySelectorAll('[data-said]')].map((one) => words(one)).join(' | '))

describe('Unsaved: the list of kept edits', () => {
  // Fails without: a row that says of its draft another kind, the wrong flow or base, or no day it is kept until.
  it.each([
    ['version', "A flow's version", 'Answering'],
    ['time', 'A time of Answering', 'Answering'],
    ['case', 'A case of Answering', 'Answering'],
    ['case-set', 'The case set of Answering', 'Answering'],
    ['fences', 'The fences of Answering', 'Answering'],
    ['skill', 'A skill', null],
    ['knowledge-base', 'A knowledge base', null],
    ['document', 'A document of prices', 'prices'],
    ['settings', 'The settings', null],
  ] as [Place, string, string | null][])('says of a %s draft what it is and how long it is kept', async (place, kind, of) => {
    write(entry(place, 'one', { name: 'Its name', of }))

    const { root } = await opened()

    expect(rows(root)).toEqual([`Its name | ${kind} | today, 09:10 | kept until 22 Jan 2027`])
  })

  // Fails without: the heading and the note above the card, and buttons of another height, where the mockup has one card and 28 px.
  it.each([['with a row', 1], ['with none', 0]])('stands in one card %s, under its one heading', async (_, count) => {
    if (count > 0) {
      write(entry('skill', 'one', { name: 'Its name' }))
    }

    const { root } = await opened()
    const card = root.querySelector('h1')!.closest('.rounded-xl')!

    expect(root.querySelectorAll('h1')).toHaveLength(1)
    expect(words(card)).toContain('kept in this browser for 30 days.')
    expect(words(card)).toContain(count > 0 ? 'Its name' : 'No unsaved edits are kept in this browser.')

    for (const control of card.querySelectorAll('a, button')) {
      expect(control.className).toContain(secondaryButton28Class)
    }
  })

  // Fails without: "kept until" naming the UTC day, where the browser's is the next one.
  it('says until when by the day of the browser', async () => {
    vi.stubEnv('TZ', 'Europe/Vilnius')

    try {
      // 22:30 UTC on 22 December is 00:30 on the 23rd there.
      vi.setSystemTime(new Date('2026-12-23T08:00:00Z'))
      write(entry('skill', 'one', { name: 'Its name', written: '2026-12-22T22:30:00Z' }))

      const { root } = await opened()

      expect(rows(root)).toEqual(['Its name | A skill | today, 00:30 | kept until 22 Jan 2027'])
    } finally {
      vi.unstubAllEnvs()
    }
  })

  // Fails without: the oldest edits read first, or "Open" going somewhere else than the draft says.
  it('lists the latest first, and opens the place a draft names', async () => {
    write(entry('skill', 'older', { written: '2026-12-22T16:05:00' }))
    write(entry('time', 'f/~new', { to: '/flows/f/versions?time=~new' }))

    const { root, at } = await opened()

    expect(rows(root).map((row) => row.split(' | ')[0])).toEqual(['f/~new', 'older'])
    root.querySelectorAll<HTMLAnchorElement>('li a')[0]!.click()
    await settleTimers()

    expect(at()).toBe('/flows/f/versions?time=~new')
  })

  // Fails without: Discard removing unasked, removing another row, or leaving the focus nowhere.
  it('removes a draft on Discard after its question, and gives the focus to the row beside it', async () => {
    write(entry('skill', 'first', { written: '2026-12-23T09:30:00' }))
    write(entry('skill', 'second'))
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { root } = await opened()
    const discard = (): HTMLButtonElement => root.querySelector<HTMLButtonElement>('li button')!

    discard().click()
    await settleTimers()
    expect(confirm).toHaveBeenCalledWith('Discard the unsaved edits from today, 09:30? They cannot be brought back.')
    expect(read('skill', 'first')).not.toBeNull()

    confirm.mockReturnValue(true)
    discard().click()
    await settleTimers()

    expect(read('skill', 'first')).toBeNull()
    expect(read('skill', 'second')).not.toBeNull()
    expect(document.activeElement).toBe(discard())

    discard().click()
    await settleTimers()

    expect(words(document.activeElement!)).toBe('Unsaved edits')
  })

  // Fails without: a "Discard" that asked about the older edits removing the ones another tab wrote since.
  it('keeps a draft another tab wrote again while the question stood, and shows the newer one', async () => {
    write(entry('skill', 'one'))
    const { root } = await opened()
    writtenWhileAsked('skill', 'one')

    root.querySelector<HTMLButtonElement>('li button')!.click()
    await settleTimers()

    expect(read('skill', 'one')).not.toBeNull()
    expect(rows(root)[0]).toContain('today, 09:11')
  })

  // Fails without: the focus left nowhere once another tab has removed the row while its question stood.
  it.each([true, false])('gives the focus to the row beside one another tab removed while the question stood, answered %s', async (yes) => {
    write(entry('skill', 'first', { written: '2026-12-23T09:30:00' }))
    write(entry('skill', 'second'))
    const { root } = await opened()
    vi.spyOn(window, 'confirm').mockImplementation(() => {
      localStorage.removeItem('plexus:unsaved:/plexus:anna:skill:first')

      return yes
    })

    root.querySelector<HTMLButtonElement>('li button')!.click()
    await settleTimers()

    expect(rows(root)).toHaveLength(1)
    expect(document.activeElement).toBe(root.querySelector('li button'))
  })

  // Fails without: a list a screen reader calls by no name.
  it('names the list by its heading', async () => {
    write(entry('skill', 'one'))
    const { root } = await opened()

    expect(document.getElementById(root.querySelector('ul')!.getAttribute('aria-labelledby')!)).toBe(root.querySelector('h1'))
  })

  // Fails without: an empty list that says nothing, or that goes on showing what another tab removed.
  it('says that none is kept, also once another tab has removed the last', async () => {
    write(entry('skill', 'one'))
    const { root } = await opened()
    expect(root.textContent).not.toContain('No unsaved edits are kept in this browser.')

    localStorage.clear()
    window.dispatchEvent(new StorageEvent('storage', { key: 'plexus:unsaved:/plexus:anna:skill:one', newValue: null }))
    await nextTick()

    expect(rows(root)).toEqual([])
    expect(root.textContent).toContain('No unsaved edits are kept in this browser.')
  })

  // Fails without: the drafts of a person the host does not name listed where the setting is off.
  it('says that none is kept where no edits are kept', async () => {
    write(entry('skill', 'one'))
    configuredAt('/plexus', null)

    const { root } = await opened()

    expect(rows(root)).toEqual([])
    expect(root.textContent).toContain('No unsaved edits are kept in this browser.')
  })

  // Fails without: the list's page titled "Not found" in the tab.
  it('is titled by its heading', () => {
    expect(pageTitle({ name: 'unsaved', params: {} } as never)).toBe('Unsaved edits · Plexus')
  })
})
