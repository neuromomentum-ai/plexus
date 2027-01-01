import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listedFlow } from '../flows/testing'
import { button, buttons, configuredAt, mountsApps, openPage, press, settleTimers, type, words } from '../testing'
import type { ListedFlow } from '../types'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

/** 53 flows: every one up to the 32nd has an active version, the first six have failed runs, and three are of the news. */
const FLOWS = Array.from({ length: 53 }, (_, at) =>
  listedFlow(at >= 50 ? `News ${at + 1}` : `Flow ${at + 1}`, `flow-${at + 1}`, { active: at < 32, failed: at < 6 ? 1 : 0 }),
)

const answers = (flows: ListedFlow[]) => get.mockImplementation(async () => ({ flows, can: { edit: false }, unattended_since: '2026-12-25' }))
const open = (address = '/flows') => openPage(mount, router, address)
const field = (root: HTMLElement) => root.querySelector<HTMLInputElement>('input[type="search"]')!
const names = (root: HTMLElement) => [...root.querySelectorAll('article h2')].map(words)

beforeEach(() => {
  get.mockReset()
  answers(FLOWS)
})

describe('Flows', () => {
  // Fails without: a list of twenty, a search through all of them, and an address that keeps both.
  it('shows twenty flows, finds a flow past them as it is typed, and keeps it in the address', async () => {
    const root = await open()

    expect(root.querySelectorAll('article')).toHaveLength(20)
    expect(words(root.querySelector('[role="status"]:not(.sr-only)'))).toBe('53 of 53 flows')

    await type(field(root), 'flow 47')
    await settleTimers()

    expect(names(root)).toEqual(['Flow 47'])
    expect(router.currentRoute.value.query).toEqual({ q: 'flow 47' })
  })

  // Fails without: twenty more on a press, kept in the address, with the focus where the new rows begin.
  it('shows the next twenty, keeps the count in the address and goes to the first of them', async () => {
    const root = await open()

    await press(root, 'Show the next 20')
    await settleTimers()

    expect(root.querySelectorAll('article')).toHaveLength(40)
    expect(router.currentRoute.value.query).toEqual({ rows: '40' })
    expect(buttons(root, 'Show the next 13')).toHaveLength(1)
    expect(document.activeElement).toBe(root.querySelectorAll('article')[20]!.querySelector('h2 a'))
  })

  // Fails without: the list an address names drawn as it was chosen.
  it('opens at the button and the text the address names', async () => {
    const root = await open('/flows?of=inactive&q=news')

    expect(button(root, 'No active version 21').getAttribute('aria-pressed')).toBe('true')
    expect(field(root).value).toBe('news')
    expect(names(root)).toEqual(['News 51', 'News 52', 'News 53'])
  })

  // Fails without: a search that finds nothing saying so of the chosen button's flows, and a way to empty it that keeps the button.
  it('says that no flow is named so and clears the search', async () => {
    const root = await open('/flows?of=active&q=zzz')

    expect(words(root)).toContain('None of these flows is named so.')
    expect(names(root)).toEqual([])

    await press(root, 'Clear the search')
    await settleTimers()

    expect(field(root).value).toBe('')
    expect(router.currentRoute.value.query).toEqual({ of: 'active' })
    expect(document.activeElement).toBe(field(root))
    expect(names(root)).toHaveLength(20)
  })

  // Fails without: one status line that stands before anything is missing, so that its change is heard.
  it('says that nothing is found in a line the page already held', async () => {
    const root = await open()
    const line = [...root.querySelectorAll('[role="status"]')].at(-1)!

    expect(words(line)).toBe('')

    await type(field(root), 'zzz')
    await settleTimers()

    expect(words(line)).toBe('No flow is named so.')
  })

  // Fails without: a chosen button that holds no flow saying which, with nothing to clear.
  it('says why a chosen button lists nothing when nothing is typed', async () => {
    answers([listedFlow('Only', 'only')])
    const root = await open('/flows?of=inactive')

    expect(words(root)).toContain('Every flow has an active version.')
    expect(buttons(root, 'Clear the search')).toEqual([])
  })

  // Fails without: an answer with no flow drawn with no row over it.
  it('draws no row where there is no flow', async () => {
    answers([])
    const root = await open()

    expect(words(root)).toContain('No flows yet.')
    expect(root.querySelector('input[type="search"]')).toBeNull()
  })
})
