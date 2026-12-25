import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { sevenRuns } from '../chain/fixture'
import { mountsApps, setVisible } from '../testing'
import type { RunAnswer, RunChain } from '../types'
import Run from './Run.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const { mount } = mountsApps()

/** Run 5122, done, as a read answers with it. */
const answerOf = (chain?: RunChain | null, over: Partial<RunAnswer['run']> = {}): RunAnswer => ({
  run: {
    id: 5122, status: 'done', failure: null, flow: { slug: 'paid-order-thanks', name: 'Paid order, thanks' }, version: { id: 9, number: 2, hash: '4be19c07' },
    triggered_by: 'flow', caller: 'flow:order-follow-up', started_at: '2026-12-13T10:42:02Z', finished_at: '2026-12-13T10:42:03Z', duration_ms: 1840, cost_usd: '0.002700',
    asked: 'Order 17', answered: 'Thanks', ended_at: 'end', called_model: true, expired: false, input: { text: 'Order 17' }, output: { text: 'Thanks' }, error: null, fixed: null,
    tag: null, thread_id: null, thread: null, evaluation: null, steps: [], queued_at: '2026-12-13T10:42:02Z', expires_at: null, expired_error: null, ...over,
  },
  chain,
})

const id = ref('5122')
let root: HTMLElement
let answer: RunAnswer

const settled = () => vi.advanceTimersByTimeAsync(0)
const tenSeconds = () => vi.advanceTimersByTimeAsync(10_000)
const reads = (of = 5122) => get.mock.calls.filter(([path]) => path === `runs/${of}`).length

async function opened(chain?: RunChain | null, over: Partial<RunAnswer['run']> = {}): Promise<void> {
  answer = answerOf(chain, over)
  // The graph's version is never answered: its drawing is not looked at here.
  get.mockImplementation((path: string) => (path === `runs/${answer.run.id}` ? Promise.resolve(JSON.parse(JSON.stringify(answer))) : new Promise(() => {})))
  const routes = [['/', 'home'], ['/runs', 'runs'], ['/runs/:id', 'run'], ['/flows/:slug/versions', 'versions'], ['/flows/:slug/versions/:number', 'canvas']]
  const router = createRouter({ history: createMemoryHistory(), routes: routes.map(([path, name]) => ({ path: path!, name: name!, component: { render: () => null } })) })
  ;({ root } = mount({ render: () => h(Run, { id: id.value }) }, { tag: 'main', attach: 'replace', before: (app) => app.use(router) }))
  await settled()
}

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-13T14:20:00Z') })
  get.mockReset()
  id.value = '5122'
})

afterEach(() => {
  setVisible('visible')
  vi.useRealTimers()
})

describe("a run's chain on its page", () => {
  // Fails without: the line under the facts and the box between what was answered and the route.
  it('stands after what was answered and before the route', async () => {
    await opened(sevenRuns())

    expect(root.querySelector('nav[aria-label="Its chain"]')!.textContent).toContain('Started by Run 5120, which began its chain.')
    expect([...root.querySelectorAll('h2')].map((heading) => heading.textContent).slice(1, 4)).toEqual([' Answered at end', 'Its chain', 'The route on the graph'])
  })

  // Fails without: the chain asked for before its line, its box and its reads: null of a run in none, absent from an older application's answer.
  it.each([['of a run in no chain', null], ['where the answer has no chain', undefined]])('is not there %s', async (_, chain) => {
    await opened(chain)
    await tenSeconds()

    expect(root.textContent).not.toContain('Its chain')
    expect(root.querySelector('nav[aria-label="Its chain"]')).toBeNull()
    expect(reads()).toBe(1)
  })

  // Fails without: the reads of an ended run whose chain goes on, and the one read more after the chain is first found ended.
  it('is read until it ends, and once more', async () => {
    await opened(sevenRuns())
    await tenSeconds()
    expect(reads()).toBe(2)

    answer = answerOf(sevenRuns({ unended: null }))
    await tenSeconds()
    expect(reads()).toBe(3)

    await tenSeconds()
    await tenSeconds()
    await tenSeconds()
    expect(reads()).toBe(4)
  })

  // Fails without: the one more read after a run in no chain ends, which finds the runs that its end started.
  it('is found by one more read after the end of a run that was in none', async () => {
    await opened(null, { status: 'running', finished_at: null, duration_ms: null, ended_at: null })
    answer = answerOf(null)
    await vi.advanceTimersByTimeAsync(2000)
    expect(reads()).toBe(2)

    answer = answerOf(sevenRuns({ unended: null }))
    await tenSeconds()
    expect(root.querySelector('nav[aria-label="Its chain"]')).not.toBeNull()

    await tenSeconds()
    await tenSeconds()
    expect(reads()).toBe(3)
  })

  // Fails without: the one more read of a page opened between a run's end and the start of the runs it starts, by the server's times.
  it.each([['once more', 'under a minute', '2026-12-13T10:43:05Z', 2], ['no more', 'a minute', '2026-12-13T10:43:06Z', 1]])('is read %s after arrival when a run of it ended %s before', async (_, _before, read_at, times) => {
    await opened(sevenRuns({ unended: null, read_at }))
    await tenSeconds()
    await tenSeconds()

    expect(reads()).toBe(times)
  })

  // Fails without: the same run asked for on both sides of its end: the page of a run is kept when a link leads to another.
  it('is not read again for the end of another run', async () => {
    await opened(sevenRuns())
    answer = answerOf(null, { id: 5300 })
    id.value = '5300'
    await settled()
    await tenSeconds()

    expect(reads(5300)).toBe(1)
  })

  // Fails without: a hidden tab that leaves a chain alone while it waits for a person or a time.
  it('is not read in a hidden tab while the chain waits', async () => {
    await opened(sevenRuns({ unended: 'waiting' }))
    setVisible('hidden')
    await tenSeconds()
    expect(reads()).toBe(1)

    setVisible('visible')
    await settled()
    expect(reads()).toBe(2)
  })

  /** Where the bar of the run at work ends, in percent of the axis. */
  function barEnd(): number {
    const { left, width } = root.querySelectorAll<HTMLElement>('li')[5]!.querySelector<HTMLElement>('[data-part="track"] > span')!.style

    return parseFloat(left) + parseFloat(width)
  }

  // Fails without: the bar of a run at work growing by the server's clock between two reads.
  it('goes on growing between two reads', async () => {
    await opened(sevenRuns())
    expect(barEnd()).toBeCloseTo(95)

    await vi.advanceTimersByTimeAsync(5000)
    // 12.6 s of the axis's 15 s.
    expect(barEnd()).toBeCloseTo(84)
  })

  // Fails without: the floor under the count, by which a computer's clock set back takes nothing from the server's time.
  it('does not go back with the clock of the computer', async () => {
    await opened(sevenRuns())
    vi.setSystemTime(new Date('2026-12-13T14:19:55Z'))
    await vi.advanceTimersByTimeAsync(1000)

    expect(barEnd()).toBeCloseTo(95)
  })
})
