import { effectScope, type EffectScope } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resetWaitCount, useWaitCount, useWaitPace, WAIT_POLL_MS } from './waitCount'
import { READ_LIMIT_MS } from '../poll'
import type { WaitListed, WaitsPage } from '../types'
import { configuredAt, setVisible } from '../testing'

const NOW = new Date('2026-12-11T10:00:00Z')

const wait = (id: number, change: Partial<WaitListed> = {}): WaitListed => ({
  id, node_id: 'review', kind: 'person', round: 1, rounds: 3, question: 'Publish this?', shown: null, due_at: '2026-12-13T14:20:00Z', answer: null, note: null,
  answered_by: null, answered_at: null, resumed_at: null, step: 3, waiting_since: '2026-12-10T07:00:41Z', run: null, run_id: id + 2000, flow: { slug: 'daily-news', name: 'Daily news' }, ...change,
})

/** The API's answer: these waits open, soonest limit first as given, and the one with the greatest id the newest. */
const open = (waits: WaitListed[] = [], change: Partial<WaitsPage> = {}): WaitsPage => ({
  waits, newest: [...waits].sort((a, b) => b.id - a.id)[0] ?? null, page: 1, pages: 1, total: waits.length, can: { approve: true }, ...change,
})

const answerOf = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })

/** A sign-in page answered as a success, in place of the API's answer. */
const SIGN_IN = '<!doctype html><title>Sign in</title>'

/** An answer whose connection is lost before its body has come whole. */
const CUT = Symbol('a body cut off')

/**
 * The requests sent, each answered by the next of `answers`: a page, a status that refuses, an HTML page, a body cut
 * off, or an error; the last one answers every later request.
 */
function served(...answers: (WaitsPage | number | string | typeof CUT | Error)[]) {
  const asked = vi.fn((_url: string, _init?: RequestInit) => {
    const next = answers.length > 1 ? answers.shift()! : answers[0]!

    if (next instanceof Error) {
      return Promise.reject(next)
    }

    if (typeof next === 'string') {
      return Promise.resolve(new Response(next, { status: 200, headers: { 'Content-Type': 'text/html' } }))
    }

    if (next === CUT) {
      return Promise.resolve(new Response(new ReadableStream({ start: (controller) => controller.error(new TypeError('network error')) })))
    }

    return Promise.resolve(typeof next === 'number' ? answerOf({}, next) : answerOf(next))
  })
  vi.stubGlobal('fetch', asked)

  return asked
}

let scope: EffectScope

beforeEach(() => {
  vi.useFakeTimers()
  vi.setSystemTime(NOW)
  setVisible('visible')
  scope = effectScope()
  configuredAt()
  resetWaitCount()
})

afterEach(() => {
  scope.stop()
  vi.unstubAllGlobals()
  vi.useRealTimers()
  document.body.innerHTML = ''
})

describe('useWaitCount: the count', () => {
  it('is the total of the waits for a person, one value for every caller', async () => {
    const asked = served(open([], { total: 2 }))
    const head = useWaitCount()
    expect(head.count.value).toBeNull()
    await head.refresh()

    expect(head.count.value).toBe(2)
    expect(useWaitCount().count.value).toBe(2)
    expect(asked.mock.calls.map(([url]) => url)).toEqual(['/plexus/api/waits?kind=person'])
  })

  it('gives the newest wait beside it, also to one who may not approve, which tells another wait from the same number', async () => {
    const cannot = { can: { approve: false } }
    served(open([wait(1)], cannot), open([wait(2)], cannot), open([], cannot), 403)
    const { count, newest, refresh } = useWaitCount()
    const said: (number | null)[][] = []
    for (let reads = 0; reads < 4; reads += 1) {
      await refresh()
      said.push([count.value, newest.value])
    }

    expect(said).toEqual([[1, 1], [1, 2], [0, null], [null, null]])
  })

  // Fails without: `shows`; a page first read with its run waiting would leave the head's count as it was for 30 seconds.
  it("is read again for a wait a run's page shows that is newer than the last read, and not for one it holds", async () => {
    const asked = served(open([wait(4)]), open([wait(4), wait(9)]))
    const { count, refresh, shows } = useWaitCount()
    await refresh()

    shows(4)
    await vi.advanceTimersByTimeAsync(0)
    expect(asked).toHaveBeenCalledTimes(1)

    shows(9)
    await vi.advanceTimersByTimeAsync(0)
    expect(asked).toHaveBeenCalledTimes(2)
    expect(count.value).toBe(2)
  })

  // Fails without: the refusal kept; every page of a waiting run opened after it would send one more read to be refused.
  it("is not read again for a wait a run's page shows once a read has been refused", async () => {
    const asked = served(403)
    const { refresh, shows } = useWaitCount()
    await refresh()

    shows(9)
    await vi.advanceTimersByTimeAsync(0)
    expect(asked).toHaveBeenCalledTimes(1)
  })

  it('joins the read in flight, unless a new one is asked for, whose answer alone is then kept', async () => {
    const answers: ((body: WaitsPage) => void)[] = []
    const asked = vi.fn((_url: string, _init?: RequestInit) => new Promise<Response>((resolve) => answers.push((body) => resolve(answerOf(body)))))
    vi.stubGlobal('fetch', asked)
    const { count, refresh } = useWaitCount()
    const reads = [refresh(), refresh()]
    expect(asked).toHaveBeenCalledTimes(1)

    reads.push(refresh(true))
    expect(asked).toHaveBeenCalledTimes(2)
    expect(asked.mock.calls[0]![1]?.signal?.aborted).toBe(true)
    answers[1]!(open([], { total: 1 }))
    answers[0]!(open([], { total: 2 }))
    await Promise.all(reads)
    expect(count.value).toBe(1)
  })

  it('reads again once a read that never settled is 30 seconds old', () => {
    const asked = vi.fn((_url: string, _init?: RequestInit) => new Promise<Response>(() => undefined))
    vi.stubGlobal('fetch', asked)
    const { refresh } = useWaitCount()
    void refresh()
    vi.advanceTimersByTime(READ_LIMIT_MS - 1)
    void refresh()
    expect(asked).toHaveBeenCalledTimes(1)

    vi.advanceTimersByTime(1)
    void refresh()
    expect(asked).toHaveBeenCalledTimes(2)
  })

  it.each([401, 403, 404, 419, SIGN_IN])('is gone when the read cannot succeed (%s), and kept when it fails otherwise', async (answer) => {
    served(open([], { total: 2 }), 500, new TypeError('Failed to fetch'), answer)
    const { count, refresh } = useWaitCount()
    await refresh()
    await refresh()
    expect(count.value).toBe(2)
    await refresh()
    expect(count.value).toBe(2)
    await refresh()
    expect(count.value).toBeNull()
  })
})

describe('useWaitPace', () => {
  it('reads again 30 seconds after the last read, whoever asked it, until its scope ends', async () => {
    const asked = served(open())
    const { refresh } = useWaitCount()
    scope.run(useWaitPace)
    await refresh()
    await vi.advanceTimersByTimeAsync(WAIT_POLL_MS - 1)
    expect(asked).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(asked).toHaveBeenCalledTimes(2)

    await vi.advanceTimersByTimeAsync(20_000)
    await refresh()
    await vi.advanceTimersByTimeAsync(WAIT_POLL_MS - 1)
    expect(asked).toHaveBeenCalledTimes(3)
    await vi.advanceTimersByTimeAsync(1)
    expect(asked).toHaveBeenCalledTimes(4)

    scope.stop()
    await vi.advanceTimersByTimeAsync(5 * WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(4)
  })

  it('asks nothing in a hidden tab, and at once in one shown again whose last read is older than that', async () => {
    const asked = served(open())
    scope.run(useWaitPace)
    await useWaitCount().refresh()
    setVisible('hidden')
    await vi.advanceTimersByTimeAsync(10_000)
    setVisible('visible')
    expect(asked).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(WAIT_POLL_MS - 10_000)
    expect(asked).toHaveBeenCalledTimes(2)

    setVisible('hidden')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(asked).toHaveBeenCalledTimes(2)
    setVisible('visible')
    expect(asked).toHaveBeenCalledTimes(3)
  })

  it('goes on after a read that failed or never settled, and stops at a refused one until the count is asked for again', async () => {
    const asked = served(open([], { total: 2 }), 500, 403, open([], { total: 3 }))
    const { count, refresh } = useWaitCount()
    scope.run(useWaitPace)
    await refresh()
    await vi.advanceTimersByTimeAsync(2 * WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(3)
    expect(count.value).toBeNull()
    setVisible('hidden')
    await vi.advanceTimersByTimeAsync(5 * WAIT_POLL_MS)
    setVisible('visible')
    expect(asked).toHaveBeenCalledTimes(3)

    await refresh()
    expect(count.value).toBe(3)
    asked.mockImplementation(() => new Promise(() => undefined))
    await vi.advanceTimersByTimeAsync(2 * WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(6)
  })
})

describe('useWaitPace: a read that cannot succeed', () => {
  // Fails without: every refusal, and a page that is not the API's, ending the pace until a page is opened.
  it.each([401, 404, 419, 429, SIGN_IN])('stops at %s until the count is asked for again', async (answer) => {
    const asked = served(open(), answer, open())
    const { refresh } = useWaitCount()
    scope.run(useWaitPace)
    await refresh()
    await vi.advanceTimersByTimeAsync(5 * WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(2)

    await refresh()
    await vi.advanceTimersByTimeAsync(WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(4)
  })

  // Fails without: the pace kept when the next read may succeed.
  it.each([503, new TypeError('Failed to fetch')])('goes on after %s', async (answer) => {
    const asked = served(open(), answer)
    scope.run(useWaitPace)
    await useWaitCount().refresh()
    await vi.advanceTimersByTimeAsync(3 * WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(4)
  })

  // Fails without: an answer whose connection was lost on the way told from a page that is not the API's.
  it('keeps the count when an answer is cut off, and reads again in its time', async () => {
    const asked = served(open([], { total: 2 }), CUT, open([], { total: 3 }))
    const { count, refresh } = useWaitCount()
    scope.run(useWaitPace)
    await refresh()
    await vi.advanceTimersByTimeAsync(WAIT_POLL_MS)
    expect(asked).toHaveBeenCalledTimes(2)
    expect(count.value).toBe(2)
    await vi.advanceTimersByTimeAsync(WAIT_POLL_MS)
    expect(count.value).toBe(3)
  })
})

describe('useWaitCount: what is new', () => {
  const ids = () => useWaitCount().fresh.value.map((one) => one.id)

  it('is what started to wait after the first read, newest first, until it is seen or answered', async () => {
    served(open([wait(5)]), open([wait(5), wait(8), wait(7)]), open([wait(7), wait(5)]), open([wait(5), wait(7)]), open([wait(7), wait(9)]))
    const { refresh, seen } = useWaitCount()
    await refresh()
    expect(ids()).toEqual([])
    await refresh()
    expect(ids()).toEqual([8, 7])
    // The newest was answered: what is open and new is told still, and the mark has not moved.
    await refresh()
    expect(ids()).toEqual([7])

    seen()
    expect(ids()).toEqual([])
    await refresh()
    expect(ids()).toEqual([])
    await refresh()
    expect(ids()).toEqual([9])
  })

  it('holds the newest also when the page of waits leaves it out', async () => {
    served(open(), open([wait(3)], { newest: wait(60), total: 51 }))
    const { refresh } = useWaitCount()
    await refresh()
    await refresh()
    expect(ids()).toEqual([60, 3])
  })

  it('leaves out every wait of a run whose page has been opened, also once it is left, and only those', async () => {
    served(open(), open([wait(1), wait(2)]), open([wait(1), wait(2), wait(3, { run_id: 2001 })]))
    const { refresh, lookAt } = useWaitCount()
    await refresh()
    await refresh()
    lookAt(2001)
    expect(ids()).toEqual([2])
    // Its next round begins while its page is open.
    await refresh()
    expect(ids()).toEqual([2])
    lookAt(null)
    expect(ids()).toEqual([2])
  })

  it('is empty for one who may not approve, whose count is told all the same, and after a refused read', async () => {
    const cannot = { can: { approve: false } }
    served(open([], cannot), open([wait(1)], cannot), open([wait(1)]), 403)
    const { count, refresh } = useWaitCount()
    await refresh()
    await refresh()
    expect(ids()).toEqual([])
    expect(count.value).toBe(1)
    await refresh()
    expect(ids()).toEqual([1])
    await refresh()
    expect(ids()).toEqual([])
  })
})
