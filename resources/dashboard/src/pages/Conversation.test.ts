import { beforeEach, describe, expect, it, vi } from 'vitest'
import { configuredAt, mountsApps, openPage, words } from '../testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

const run = (id: number) => ({ kind: 'run', key: `run:${id}`, run_id: id, status: 'done', asked: `Question ${id}`, answered: 'Yes.', at: '2026-12-01T14:02:00Z' })
const refused = { kind: 'refused', key: 'entry:1', asked: 'Too much', answered: 'Closed.', data: { reason: 'rate' }, at: '2026-12-01T14:03:00Z' }
const thread = { id: 'abc', key: 'user-42', flow: { slug: 'news', name: 'News' }, began: '2026-12-01T14:02:00Z', last: '2026-12-01T14:08:00Z', runs: 3, refused: 1, entries: 0, cost_usd: null }

async function opened(turns: unknown[], earlier: string | null = null): Promise<HTMLElement> {
  get.mockResolvedValue({ thread, turns, earlier, retention_days: null })
  const root = await openPage(mount, router, '/conversations/abc')
  await vi.waitFor(() => expect(root.querySelector('section')).not.toBeNull())

  return root
}

const box = (root: HTMLElement): HTMLElement | null => [...root.querySelectorAll('h2')].find((one) => words(one) === 'Its runs')?.closest('section') ?? null

beforeEach(() => {
  get.mockReset()
})

describe('Conversation: its runs beside it', () => {
  // Fails without: the box "Its runs" with a row for each run, beside the bubbles.
  it('lists each run of the turns beside the conversation', async () => {
    const root = await opened([run(1), run(2), run(3)])

    expect(box(root)!.querySelectorAll('li')).toHaveLength(3)
    expect(root.querySelector('ol')!.querySelectorAll('li').length).toBeGreaterThan(3)
    expect(box(root)!.querySelector('ol')).toBeNull()
    expect(words(box(root)!.querySelector('h2 + p'))).toBe('3 runs.')
  })

  // Fails without: a box drawn with no run in it, beside turns that hold none.
  it('draws no box where no turn is a run', async () => {
    expect(box(await opened([refused]))).toBeNull()
  })

  // Fails without: a refused turn, an entry of the application, counted as a run.
  it('gives a refused turn no row', async () => {
    const root = await opened([run(1), refused])

    expect(box(root)!.querySelectorAll('li')).toHaveLength(1)
    expect(words(box(root))).not.toContain('Too much')
  })

  // Fails without: the count said as the whole conversation's while earlier turns are unread.
  it('says that it counts the turns shown while earlier ones are unread', async () => {
    expect(words(box(await opened([run(1)], 'run:0'))!.querySelector('h2 + p'))).toBe('1 run in the turns shown.')
  })

  // Fails without: the runs of the conversation just left gone while another is read.
  it('lists no run while another conversation is read', async () => {
    const root = await opened([run(1)])
    get.mockReturnValue(new Promise(() => {}))
    await router.push('/conversations/def')

    await vi.waitFor(() => expect(get.mock.calls.at(-1)![0]).toContain('def'))
    expect(box(root)).toBeNull()
  })
})
