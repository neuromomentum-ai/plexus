import { effectScope, nextTick, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { usePoll, useTicker } from './poll'

beforeEach(() => {
  vi.useFakeTimers()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('useTicker', () => {
  it('ticks every interval while active, and not before', () => {
    const tick = vi.fn()
    const scope = effectScope()
    scope.run(() => useTicker(() => true, tick, 10_000))

    vi.advanceTimersByTime(9_999)
    expect(tick).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(tick).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(20_000)
    expect(tick).toHaveBeenCalledTimes(3)
    scope.stop()
  })

  it('starts when it becomes active, stops when it is not, and never stacks timers', async () => {
    const tick = vi.fn()
    const active = ref(false)
    const scope = effectScope()
    scope.run(() => useTicker(() => active.value, tick, 10_000))

    vi.advanceTimersByTime(30_000)
    expect(tick).not.toHaveBeenCalled()

    active.value = true
    await nextTick()
    active.value = false
    await nextTick()
    active.value = true
    await nextTick()
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(1)

    active.value = false
    await nextTick()
    vi.advanceTimersByTime(60_000)
    expect(tick).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('stops when its scope does', () => {
    const tick = vi.fn()
    const scope = effectScope()
    scope.run(() => useTicker(() => true, tick, 10_000))
    scope.stop()
    vi.advanceTimersByTime(60_000)
    expect(tick).not.toHaveBeenCalled()
  })

  it('starts again at the new interval when the interval changes while it is active', async () => {
    const tick = vi.fn()
    const ms = ref(10_000)
    const scope = effectScope()
    scope.run(() => useTicker(() => true, tick, () => ms.value))

    vi.advanceTimersByTime(4_000)
    ms.value = 2_000
    await nextTick()
    vi.advanceTimersByTime(1_999)
    expect(tick).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(tick).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(4_000)
    expect(tick).toHaveBeenCalledTimes(3)
    expect(vi.getTimerCount()).toBe(1)
    scope.stop()
    expect(vi.getTimerCount()).toBe(0)
  })
})

describe('usePoll', () => {
  it('ticks every interval while active, and reads again once the read has settled', async () => {
    const tick = vi.fn(() => Promise.resolve())
    const scope = effectScope()
    scope.run(() => usePoll(() => true, tick, 10_000))

    vi.advanceTimersByTime(9_999)
    expect(tick).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(tick).toHaveBeenCalledTimes(1)
    await Promise.resolve()
    await Promise.resolve()
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(2)
    scope.stop()
  })

  it('refuses a tick that drops its read', () => {
    const scope = effectScope()
    // Fails without: the tick's type `() => Promise<unknown>` in poll.ts (vue-tsc reports the unused directive).
    // @ts-expect-error a tick must return its read
    scope.run(() => usePoll(() => false, () => void Promise.resolve(), 10))
    scope.stop()
  })

  it('skips a tick while the read of the last one has not come back, and reads again once it has', async () => {
    let done: () => void = () => {}
    const tick = vi.fn(() => new Promise<void>((resolve) => (done = resolve)))
    const scope = effectScope()
    scope.run(() => usePoll(() => true, tick, 10_000))

    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(10_000)
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(1)

    done()
    await Promise.resolve()
    await Promise.resolve()
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(2)
    scope.stop()
  })

  it('reads again once a read that never settles is 30 seconds old, and the old read does not release the new one', async () => {
    const dones: (() => void)[] = []
    const tick = vi.fn(() => new Promise<void>((resolve) => dones.push(resolve)))
    const scope = effectScope()
    scope.run(() => usePoll(() => true, tick, 10_000))

    vi.advanceTimersByTime(10_000)
    vi.advanceTimersByTime(10_000)
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(1)

    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(2)

    // The first read settles late: the second is still in flight, so the next tick is skipped.
    dones[0]!()
    await Promise.resolve()
    await Promise.resolve()
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(2)
    scope.stop()
  })

  it('reads again after a read that failed', async () => {
    const tick = vi.fn(() => Promise.reject(new Error('no')))
    const scope = effectScope()
    scope.run(() => usePoll(() => true, tick, 10_000))

    vi.advanceTimersByTime(10_000)
    await Promise.resolve()
    await Promise.resolve()
    vi.advanceTimersByTime(10_000)
    expect(tick).toHaveBeenCalledTimes(2)
    scope.stop()
  })
})
