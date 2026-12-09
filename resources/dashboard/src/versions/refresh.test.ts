import { effectScope, nextTick, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { REREAD_AFTER_MS, useRefresh } from './refresh'

type Entry = { on: boolean; fault: string | null; next: string | null }

const NOW = new Date('2026-12-08T10:00:00Z')
const at = (ms: number): string => new Date(NOW.getTime() + ms).toISOString()
const entry = (ms: number | null, over: Partial<Entry> = {}): Entry => ({ on: true, fault: null, next: ms === null ? null : at(ms), ...over })

function setVisible(state: 'visible' | 'hidden'): void {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state })
  document.dispatchEvent(new Event('visibilitychange'))
}

beforeEach(() => {
  vi.useFakeTimers()
  vi.setSystemTime(NOW)
  setVisible('visible')
})

afterEach(() => {
  vi.useRealTimers()
})

function start(entries: Entry[], answered: number | null = NOW.getTime()) {
  const read = vi.fn()
  const list = ref(entries)
  const answeredAt = ref<number | null>(answered)
  const held = ref(false)
  const scope = effectScope()
  scope.run(() => useRefresh({ entries: () => list.value, read, answeredAt: () => answeredAt.value, held: () => held.value }))

  return { read, list, answeredAt, held, scope }
}

describe('useRefresh: the timer', () => {
  it('reads at the delay (90 seconds after the earliest next time) and not before', () => {
    const { read, scope } = start([entry(10 * 60_000), entry(30 * 60_000)])

    vi.advanceTimersByTime(11.5 * 60_000 - 1)
    expect(read).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('waits at least 60 seconds for a time that has passed, and does not read again while the time stays the same', async () => {
    const { read, list, scope } = start([entry(-3_600_000)])

    vi.advanceTimersByTime(59_999)
    expect(read).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(read).toHaveBeenCalledTimes(1)

    // The read answers with a new object holding the same time: nothing is armed again.
    list.value = [entry(-3_600_000)]
    await nextTick()
    vi.advanceTimersByTime(10 * 60_000)
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('is armed again when the earliest next time changes, and the old timer does not fire', async () => {
    const { read, list, scope } = start([entry(10 * 60_000)])

    vi.advanceTimersByTime(5 * 60_000)
    list.value = [entry(60 * 60_000)]
    await nextTick()
    vi.advanceTimersByTime(20 * 60_000)
    expect(read).not.toHaveBeenCalled()
    vi.advanceTimersByTime(45 * 60_000)
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('takes no account of an entry that is off or cannot be read, and sets no timer when none runs', async () => {
    const { read, list, scope } = start([entry(60_000, { on: false }), entry(60_000, { fault: 'no' }), entry(null)])

    vi.advanceTimersByTime(24 * 3_600_000)
    expect(read).not.toHaveBeenCalled()
    expect(vi.getTimerCount()).toBe(0)

    list.value = [entry(60_000, { on: false }), entry(20 * 60_000)]
    await nextTick()
    vi.advanceTimersByTime(21.5 * 60_000)
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('is cleared when the scope ends', () => {
    const { read, scope } = start([entry(10 * 60_000)])

    expect(vi.getTimerCount()).toBe(1)
    scope.stop()
    expect(vi.getTimerCount()).toBe(0)
    vi.advanceTimersByTime(60 * 60_000)
    expect(read).not.toHaveBeenCalled()
  })

  it('does not read in a hidden tab, and reads when the tab is seen again', () => {
    const { read, scope } = start([entry(60_000)])

    setVisible('hidden')
    vi.advanceTimersByTime(5 * 60_000)
    expect(read).not.toHaveBeenCalled()
    setVisible('visible')
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })
})

describe('useRefresh: the tab seen again', () => {
  it('reads when the last answer is older than five minutes, and not before', () => {
    const { read, scope } = start([], NOW.getTime())

    vi.advanceTimersByTime(REREAD_AFTER_MS)
    setVisible('visible')
    expect(read).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    setVisible('visible')
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('never reads for a change to hidden, nor before there is an answer', () => {
    const { read, scope } = start([], null)

    vi.advanceTimersByTime(60 * 60_000)
    setVisible('visible')
    expect(read).not.toHaveBeenCalled()
    scope.stop()

    // An answer older than five minutes: only the guard on the tab being visible keeps a change to hidden from reading.
    const second = start([], NOW.getTime() - 10 * 60_000)
    setVisible('hidden')
    expect(second.read).not.toHaveBeenCalled()
    second.scope.stop()
  })

  it('stops listening when the scope ends', () => {
    const { read, scope } = start([], NOW.getTime())

    scope.stop()
    vi.advanceTimersByTime(60 * 60_000)
    setVisible('visible')
    expect(read).not.toHaveBeenCalled()
  })
})

describe('useRefresh: held while a form or a question is open', () => {
  it('does not read for a timer that comes due while held, and reads once when the hold ends', async () => {
    const { read, held, scope } = start([entry(60_000)])

    held.value = true
    await nextTick()
    vi.advanceTimersByTime(60 * 60_000)
    expect(read).not.toHaveBeenCalled()

    held.value = false
    await nextTick()
    expect(read).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(60 * 60_000)
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('does not read for a tab seen again while held, and reads once when the hold ends', async () => {
    const { read, held, scope } = start([], NOW.getTime() - 10 * 60_000)

    held.value = true
    await nextTick()
    setVisible('hidden')
    setVisible('visible')
    setVisible('hidden')
    setVisible('visible')
    expect(read).not.toHaveBeenCalled()

    held.value = false
    await nextTick()
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('reads nothing when the hold ends if nothing came due meanwhile', async () => {
    const { read, held, scope } = start([entry(60 * 60_000)])

    held.value = true
    await nextTick()
    vi.advanceTimersByTime(60_000)
    setVisible('visible')
    held.value = false
    await nextTick()
    expect(read).not.toHaveBeenCalled()

    // The timer is still armed for its own time.
    vi.advanceTimersByTime(2 * 60 * 60_000)
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('leaves a read held to a hidden tab for when the tab is seen again', async () => {
    const { read, held, scope } = start([entry(60_000)])

    held.value = true
    await nextTick()
    vi.advanceTimersByTime(5 * 60_000)
    setVisible('hidden')
    held.value = false
    await nextTick()
    expect(read).not.toHaveBeenCalled()

    setVisible('visible')
    expect(read).toHaveBeenCalledTimes(1)
    scope.stop()
  })
})
