import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import type { RunAnswer, RunWait } from '../types'
import { inScope, reading } from './fixture'
import { BEHIND_MS, STEP_MS, stepMs, useInOrder } from './inOrder'

const wait = (step: number, more: Partial<RunWait>): RunWait => ({ id: step, node_id: `step_${step}`, kind: 'person', step, answered_at: null, ...more }) as RunWait

const ordered = (first: RunAnswer, still = false) => {
  const read = ref<RunAnswer | null>(first)
  const { shown } = inScope(() => useInOrder(() => read.value, () => still))

  return { read, shown }
}
const said = (shown: RunAnswer | null) => [shown!.run.status, shown!.run.steps.length]

beforeEach(() => {
  vi.useFakeTimers()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('useInOrder', () => {
  // Fails without: the steps a later reading adds shown one at a time, and the run's end held until the last of them.
  it('shows the steps a reading adds one after another', async () => {
    const { read, shown } = ordered(reading('running', 1, { cost_usd: null, output: null }))
    expect(shown.value!.run.steps).toHaveLength(1)

    read.value = reading('done', 4, { cost_usd: '0.002020', output: { text: 'Sent.' } })
    await nextTick()
    expect([shown.value!.run.status, shown.value!.run.steps.length, shown.value!.run.cost_usd, shown.value!.run.output]).toEqual(['running', 2, null, null])
    await vi.advanceTimersByTimeAsync(STEP_MS)
    expect(said(shown.value)).toEqual(['running', 3])
    await vi.advanceTimersByTimeAsync(STEP_MS)
    expect([...said(shown.value), shown.value!.run.cost_usd]).toEqual(['done', 4, '0.002020'])
  })

  // Fails without: the time so far kept while steps are held and the run's end, which has none, waits.
  it('keeps the time so far while the steps of an ended run are held', async () => {
    const { read, shown } = ordered(reading('running', 1, { running_ms: 4000 }))

    read.value = reading('done', 4, { running_ms: null })
    await nextTick()
    expect(shown.value!.run.running_ms).toBe(4000)
  })

  // Fails without: the time so far counted from when its own reading came, where the newer one has none.
  it('counts the time so far of an older reading up to the newer one', async () => {
    const { read, shown } = ordered(reading('running', 1, { running_ms: 4000 }))

    await vi.advanceTimersByTimeAsync(2000)
    read.value = reading('done', 4, { running_ms: null })
    await nextTick()

    expect(shown.value!.run.running_ms).toBe(6000)
  })

  // Fails without: a first reading shown whole, whether the run has ended or not.
  it('shows what the first reading brings at once', () => {
    expect(said(ordered(reading('done', 50)).shown.value)).toEqual(['done', 50])
  })

  // Fails without: the page never more than two seconds behind what it read.
  it('shows many steps faster', async () => {
    expect([stepMs(1), stepMs(3), stepMs(6), stepMs(20), stepMs(50)]).toEqual([333, 333, 333, 100, 40])
    const { read, shown } = ordered(reading('running', 1))

    read.value = reading('done', 51)
    await vi.advanceTimersByTimeAsync(BEHIND_MS)
    expect(said(shown.value)).toEqual(['done', 51])
  })

  // Fails without: the pace kept while steps are held, so that none waits more than two seconds after it was read.
  it('keeps the pace while steps are held, so that none is shown late', async () => {
    const { read, shown } = ordered(reading('running', 1))

    read.value = reading('running', 21)
    await vi.advanceTimersByTimeAsync(1000)
    read.value = reading('running', 22)
    await vi.advanceTimersByTimeAsync(BEHIND_MS - 1000)

    expect(shown.value!.run.steps.length).toBeGreaterThanOrEqual(21)
  })

  // Fails without: nothing held back where the browser asks for reduced motion.
  it('shows a reading whole at once when nothing is to move', async () => {
    const { read, shown } = ordered(reading('running', 1), true)

    read.value = reading('done', 4)
    await nextTick()
    expect(said(shown.value)).toEqual(['done', 4])
  })

  // Fails without: a reading that comes while steps are held taken as the new aim, from the step shown.
  it('goes on from the step shown when a reading comes while steps are held', async () => {
    const { read, shown } = ordered(reading('running', 1))

    read.value = reading('running', 4)
    await nextTick()
    read.value = reading('done', 6)
    await nextTick()
    expect(said(shown.value)).toEqual(['running', 2])
    await vi.advanceTimersByTimeAsync(STEP_MS)
    expect(said(shown.value)).toEqual(['running', 3])
    await vi.advanceTimersByTimeAsync(BEHIND_MS)
    expect(said(shown.value)).toEqual(['done', 6])
  })

  // Fails without: a reading that follows an ended run's shown whole.
  it('shows whole what follows a reading of an ended run', async () => {
    const { read, shown } = ordered(reading('failed', 2))

    read.value = reading('done', 5)
    await nextTick()
    expect(said(shown.value)).toEqual(['done', 5])
  })

  // Fails without: the waits of the new reading at the steps shown, so no open wait is drawn under a run that plays.
  it('shows a wait answered elsewhere as answered while the steps after it are held', async () => {
    const { read, shown } = ordered(reading('waiting', 2, { waits: [wait(2, {})] }))

    read.value = reading('waiting', 6, { waits: [wait(2, { answered_at: '2026-12-31T09:12:00Z' }), wait(6, {})] })
    await nextTick()
    expect(shown.value!.run.status).toBe('running')
    expect(shown.value!.run.waits!.map((held) => [held.step, held.answered_at !== null])).toEqual([[2, true]])
    await vi.advanceTimersByTimeAsync(BEHIND_MS)
    expect(shown.value!.run.waits!.map((held) => held.step)).toEqual([2, 6])
  })
})

describe('useInOrder, while steps are held', () => {
  // Fails without: no "Go on" offered on a run that is said to be played.
  it('offers no going on', async () => {
    const { read, shown } = ordered(reading('running', 1, { go_on: { can: true } as never }))

    read.value = reading('failed', 4, { go_on: { can: true } as never })
    await nextTick()

    expect(shown.value!.run.go_on).toBeNull()
  })

  // Fails without: the goings on of the new reading said at once, so that the steps they undid are drawn as undone.
  it('says the goings on of the new reading', async () => {
    const halts = [{ failure: 'provider', halted_at: '2026-12-31T08:00:00Z', went_on_at: '2026-12-31T09:00:00Z', after_step: 1 }]
    const { read, shown } = ordered(reading('running', 1))

    read.value = reading('running', 4, { halts })
    await nextTick()

    expect(shown.value!.run.halts).toEqual(halts)
  })

  // Fails without: another run shown whole, and not step by step from the one before.
  it('shows another run whole', async () => {
    const { read, shown } = ordered(reading('running', 1))

    read.value = reading('running', 4, { id: 413 })
    await nextTick()

    expect(said(shown.value)).toEqual(['running', 4])
  })
})
