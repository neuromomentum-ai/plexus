import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import App from './App.vue'
import { remove, write } from './drafts/store'
import { draftEntry } from './drafts/testing'
import { LOGO_PATH } from './mark'
import { configuredAt, mountsApps, settleTimers, words } from './testing'

vi.mock('./runs/waitCount', async () => {
  const { ref } = await import('vue')

  return { useWaitCount: () => ({ count: ref(0), fresh: ref([]), refresh: vi.fn(), seen: vi.fn(), lookAt: vi.fn() }), useWaitPace: () => {} }
})

const entry = (id: string) => draftEntry('skill', id)

const { mount } = mountsApps()

beforeEach(() => {
  localStorage.clear()
  configuredAt('/plexus', 'anna')
})

afterEach(() => {
  localStorage.clear()
})

async function opened(): Promise<HTMLElement> {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { render: () => null } }] })
  await router.push('/flows')
  const { root } = mount({ render: () => h(App) }, { before: (app) => app.use(router) })
  await settleTimers()

  return root
}

const mark = (root: HTMLElement): HTMLAnchorElement | null => root.querySelector('a[href="/unsaved"]')

describe('App: the mark of the unsaved edits', () => {
  // Fails without: edits left yesterday are seen from no page, or the head keeps a mark of none.
  it('stands after the sections with their count, and is not there with none', async () => {
    expect(mark(await opened())).toBeNull()

    write(entry('a'))
    write(entry('b'))
    const root = await opened()

    expect(words(mark(root)!)).toBe('Unsaved edits 2')
    expect(root.querySelector('nav')!.compareDocumentPosition(mark(root)!) & Node.DOCUMENT_POSITION_FOLLOWING).not.toBe(0)
  })

  // Fails without: the count read once, so a save in this tab or another leaves the head saying what is no longer kept.
  it('follows what this tab and another keep and remove', async () => {
    const root = await opened()

    write(entry('a'))
    await nextTick()
    expect(words(mark(root)!)).toBe('Unsaved edits 1')

    localStorage.setItem('plexus:unsaved:/plexus:anna:skill:b', JSON.stringify(entry('b')))
    window.dispatchEvent(new StorageEvent('storage', { key: 'plexus:unsaved:/plexus:anna:skill:b', newValue: JSON.stringify(entry('b')) }))
    await nextTick()
    expect(words(mark(root)!)).toBe('Unsaved edits 2')

    remove('skill', 'a')
    remove('skill', 'b')
    await nextTick()
    expect(mark(root)).toBeNull()
  })

  // Fails without: the last draft removed leaves the focus on the page's body, the reader's place in the head lost.
  it('gives the focus to the last section where the mark had it and goes', async () => {
    write(entry('a'))
    const root = await opened()
    // A closed panel keeps no focus, so the menu is open while its row has it.
    root.querySelector<HTMLButtonElement>('button')!.click()
    await nextTick()
    mark(root)!.focus()

    remove('skill', 'a')
    await settleTimers()

    expect(words(document.activeElement!)).toBe('Settings')
  })

  // Fails without: a line under the head's mark on its own page, which the mockup does not draw; the menu's row keeps the sections' mark.
  it('is current at /unsaved with no line under it, and marked as the other rows under the fold', async () => {
    write(entry('a'))
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { render: () => null } }] })
    await router.push('/unsaved')
    const { root } = mount({ render: () => h(App) }, { before: (app) => app.use(router) })
    await settleTimers()

    expect(mark(root)!.getAttribute('aria-current')).toBe('page')
    expect(mark(root)!.className).toContain('shadow-[inset_3px_0_0_var(--color-accent)]')
    expect(mark(root)!.className).toContain('head:shadow-none')
  })

  // Fails without: under the fold the mark standing outside the panel, or after the way back.
  it('is a row of the menu, before the way back', async () => {
    configuredAt('/plexus', 'anna', { url: '/admin', label: 'Admin panel' })
    write(entry('a'))
    const root = await opened()
    const panel = root.querySelector('.head-rows')!

    expect([...panel.querySelectorAll(':scope > a')].map(words)).toEqual(['Unsaved edits 1', 'Admin panel'])
  })

  // Fails without: the edits of a person the host does not name counted in the head.
  it('is not there where no edits are kept', async () => {
    write(entry('a'))
    configuredAt('/plexus', null)

    expect(mark(await opened())).toBeNull()
  })
})

describe('App: the logo in the head', () => {
  // Fails without: the still `<PlexusMark :size="22" />` in the head's Plexus link of App.vue.
  it('stands still in the Plexus link', async () => {
    const paths = (await opened()).querySelectorAll('a[href="/"] svg path')

    expect([...paths].map((path) => path.getAttribute('d'))).toEqual([LOGO_PATH])
  })
})
