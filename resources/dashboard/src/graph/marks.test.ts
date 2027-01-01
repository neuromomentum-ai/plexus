import { afterEach, describe, expect, it, vi } from 'vitest'
import { shallowRef } from 'vue'
import { inScope } from '../runs/fixture'
import type { RunDetail } from '../types'
import { markOf, NO_MARKS, rowWords, useRunMarks, type RunMarks } from './marks'

afterEach(() => vi.useRealTimers())

describe('marks of a run', () => {
  // Fails without: one reading of what a run says of a step, for a dot, a card and a row.
  it('says what a run says of each step', () => {
    const marks: RunMarks = { lit: { nodes: new Set(['start', 'collect', 'write_report']), edges: new Set() }, running: { node: 'write_report', words: 'running 4 s' }, flowing: null, visits: new Map([['collect', '2×']]), failed: new Set(['collect']), earlier: new Set(['start']) }

    expect(markOf('start', marks)).toEqual({ played: true, earlier: true, atWork: false, waits: false, failed: false, chip: null, visits: null })
    expect(markOf('collect', marks)).toMatchObject({ played: true, failed: true, visits: '2×' })
    expect(markOf('write_report', marks)).toMatchObject({ played: true, atWork: true, chip: 'running 4 s' })
    expect(markOf('send', marks)).toEqual({ played: false, earlier: false, atWork: false, waits: false, failed: false, chip: null, visits: null })
    expect(['start', 'collect', 'write_report', 'send'].map((id) => rowWords(markOf(id, marks)))).toEqual(['played', 'failed', 'running 4 s', null])
    expect(markOf('start', NO_MARKS).played).toBe(false)
  })
})

describe('the time of the step at work', () => {
  // Fails without: a step's time counted from when its reading came, and not anew from each step drawn after it.
  it('counts from when the reading came', async () => {
    vi.useFakeTimers()
    const came = Date.now()
    const detail = () => ({ id: 1, status: 'running', expired: false, steps: [{ sequence: 1, node_id: 'write', port: null, running_ms: 2_000 }] }) as unknown as RunDetail
    const run = shallowRef(detail())
    const { workingMs } = inScope(() => useRunMarks(() => run.value, () => null, { came: () => came }))

    await vi.advanceTimersByTimeAsync(1_500)
    run.value = detail()
    await vi.advanceTimersByTimeAsync(0)

    expect(workingMs.value).toBe(3_500)
  })
})
