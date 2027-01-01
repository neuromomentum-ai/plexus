import { beforeEach, describe, expect, it, vi } from 'vitest'
import { configuredAt, mountsApps, openPage, words } from '../testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

const CHANGES = [
  { id: 12, at: '2026-12-05T10:12:00Z', actor: 'ada@example.com', via: 'dashboard', hash_before: 'a'.repeat(64), hash_after: 'b'.repeat(64), changes: [{ what: 'The judge', was: 'none', became: 'model m' }] },
  { id: 9, at: '2026-12-04T09:00:00Z', actor: null, via: 'console', hash_before: null, hash_after: 'a'.repeat(64), changes: [] },
]
const SET = { runs: 1, groups: { plain: { kind: 'rate', threshold: 1 } }, judge: null, cases: [] }

/** Opens the flow's cases over an answer that holds this set and these changes. */
async function opened(set: unknown, changes: unknown[]): Promise<HTMLElement> {
  get.mockImplementation(async (path: string) =>
    path.endsWith('/cases')
      ? { set, stamp: 'c'.repeat(64), problems: [], checks: [], judge_fields: [], changes, can_change: false, active: null }
      : { flow: { slug: 'news', name: 'The news' } },
  )
  const root = await openPage(mount, router, '/flows/news/cases')
  await vi.waitFor(() => expect(root.querySelector('section')).not.toBeNull())

  return root
}

const section = (root: HTMLElement, heading: string): HTMLElement =>
  [...root.querySelectorAll('h2')].find((one) => words(one) === heading)!.closest('section')!

beforeEach(() => {
  get.mockReset()
})

describe('FlowCases: the blocks beside the cases', () => {
  // Fails without: the heading, the link to all the changes and a line for each change of the cases.
  it('lists its last changes', async () => {
    const last = section(await opened(SET, CHANGES), 'Its last changes')
    const link = last.querySelector('a')!

    expect([words(link), link.getAttribute('href')]).toEqual(['All changes of its cases', '/plexus/flows/news/case-changes'])
    expect([...last.querySelectorAll('li')].map((line) => words(line))).toEqual([
      '5 Dec 2026, 10:12, ada@example.com: added the judge.',
      '4 Dec 2026, 09:00, the console: the set was saved.',
    ])
    expect(last.querySelector('ul')!.getAttribute('aria-labelledby')).toBe(last.getAttribute('aria-labelledby'))
  })

  // Fails without: the sentence of none where no change is recorded.
  it('says that no change is recorded', async () => {
    const last = section(await opened(SET, []), 'Its last changes')

    expect(words(last.querySelector('p'))).toBe('No change of its cases is recorded.')
    expect(last.querySelector('ul')).toBeNull()
  })

  // Fails without: the set's groups and hash in the box "The set".
  it('sums up the set', async () => {
    const set = section(await opened(SET, []), 'The set')

    expect(words(set)).toContain('plain, rate: 100% of its plays must pass.')
    expect(words(set)).toContain('cccccc…cccc')
  })
})

describe('FlowCases: a flow with no set', () => {
  // Fails without: the last changes standing in the one part of the layout, with no side beside it.
  it('draws its last changes and no side', async () => {
    const root = await opened(null, [])
    const last = section(root, 'Its last changes')
    const part = last.parentElement!

    expect(part.parentElement!.classList.contains('grid')).toBe(true)
    expect([...part.parentElement!.children]).toEqual([part])
  })
})
