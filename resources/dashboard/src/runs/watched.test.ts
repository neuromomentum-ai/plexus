import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref } from 'vue'
import { FAST_FOR_MS, FAST_POLL_MS, RUNNING_POLL_MS } from '../runs'
import type { RunAnswer } from '../types'
import { inScope, reading } from './fixture'
import { useWatchedRun } from './watched'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const settled = () => vi.advanceTimersByTimeAsync(0)
const reads = () => get.mock.calls.filter(([path]) => path === 'runs/412').length
const answers = (...readings: RunAnswer[]) => readings.forEach((read) => get.mockResolvedValueOnce(read))

beforeEach(() => {
  vi.useFakeTimers()
  get.mockReset()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('useWatchedRun', () => {
  // Fails without: the reading of a run's page in one composable, at the intervals of the first minute.
  it('reads a played run again and stops when it has ended', async () => {
    answers(reading('running', 2), reading('running', 3), reading('done', 4))
    const watched = inScope(() => useWatchedRun(() => '412', () => false))
    await settled()
    expect(watched.shown.value!.run.steps).toHaveLength(2)
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(watched.shown.value!.run.steps).toHaveLength(3)
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(watched.shown.value!.run.status).toBe('done')
    expect(reads()).toBe(3)
  })

  // Fails without: a minute of readings every second from the opening, and anew from a press.
  it('reads every second for a minute, then every 2 seconds, and a press starts the minute anew', async () => {
    get.mockResolvedValue(reading('running', 2))
    const watched = inScope(() => useWatchedRun(() => '412', () => false))
    await settled()
    await vi.advanceTimersByTimeAsync(30_000)
    expect(reads()).toBe(1 + 30)
    expect(watched.fast.value).toBe(true)

    await vi.advanceTimersByTimeAsync(30_500)
    expect(watched.fast.value).toBe(false)
    const afterTheMinute = reads()
    await vi.advanceTimersByTimeAsync(10_000)
    expect(reads() - afterTheMinute).toBe(5)

    watched.pressed()
    const atThePress = reads()
    await vi.advanceTimersByTimeAsync(10_000)
    expect(reads() - atThePress).toBe(10)
  })

  // Fails without: the minute started anew for another run.
  it('starts the minute anew for another run', async () => {
    get.mockResolvedValue(reading('running', 2))
    const id = ref('412')
    const watched = inScope(() => useWatchedRun(() => id.value, () => false))
    await vi.advanceTimersByTimeAsync(FAST_FOR_MS)
    id.value = '413'
    await settled()

    expect(watched.fast.value).toBe(true)
  })

  // Fails without: a null id read as no run.
  it('reads nothing without a run', async () => {
    const watched = inScope(() => useWatchedRun(() => null, () => false))
    await vi.advanceTimersByTimeAsync(RUNNING_POLL_MS)

    expect([watched.shown.value, get.mock.calls.length]).toEqual([null, 0])
  })
})

describe('a press answered after the page is gone', () => {
  // Fails without: no timer left by a press that is answered after the page was left.
  it('starts no minute', async () => {
    get.mockResolvedValue(reading('done', 2))
    const scope = effectScope()
    const watched = scope.run(() => useWatchedRun(() => '412', () => false))!
    await settled()
    scope.stop()

    watched.pressed()

    expect(vi.getTimerCount()).toBe(0)
  })
})
