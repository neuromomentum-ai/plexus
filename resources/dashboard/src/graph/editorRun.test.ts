import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { STEP_MS } from '../runs/inOrder'
import { inScope } from '../runs/fixture'
import { ApiError } from '../api'
import { FAST_POLL_MS } from '../runs'
import type { RunAnswer } from '../types'
import { useEditorRun } from './editorRun'
import { NO_MARKS } from './marks'
import { portedNode } from './testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const GRAPH = { nodes: [portedNode('start', 'trigger.manual', ['out']), portedNode('collect', 'tool', ['out']), portedNode('send', 'tool', ['out'])], edges: [] }

const step = (sequence: number, node_id: string) => ({ sequence, node_id, type: 'tool', port: 'out', duration_ms: 12 })
const STEPS = [step(1, 'start'), step(2, 'collect'), step(3, 'send')]
const OPEN = { id: 42, number: 1 }
const reading = (status: string, count: number, id = 412, version = OPEN) => ({ run: { id, status, expired: false, version, steps: STEPS.slice(0, count) }, chain: null }) as unknown as RunAnswer
const answers = (...readings: RunAnswer[]) => readings.forEach((read) => get.mockResolvedValueOnce(read))
const settled = () => vi.advanceTimersByTimeAsync(0)
const reads = () => get.mock.calls.length

beforeEach(() => {
  vi.useFakeTimers()
  get.mockReset()
})

afterEach(() => {
  vi.useRealTimers()
})

const watched = (over: { version?: () => number | null; edited?: () => boolean } = {}) =>
  inScope(() => useEditorRun({ graph: () => GRAPH, version: () => 42, edited: () => false, still: () => false, ...over }))

describe('useEditorRun', () => {
  // Fails without: the run asked for in the editor read every second, shown step by step, and its marks gone when the graph is edited.
  it('watches the run it is given and forgets it at the first edit', async () => {
    answers(reading('queued', 0), reading('running', 2), reading('done', 3))
    const edited = ref(false)
    const watching = watched({ edited: () => edited.value })
    expect(watching.marks.value).toEqual(NO_MARKS)

    watching.start(412, OPEN)
    await settled()
    expect(watching.run.value!.status).toBe('queued')
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect([...watching.marks.value.lit!.nodes]).toEqual(['start'])
    await vi.advanceTimersByTimeAsync(STEP_MS)
    expect([...watching.marks.value.lit!.nodes]).toEqual(['start', 'collect'])

    edited.value = true
    await nextTick()
    expect([watching.run.value, watching.marks.value]).toEqual([null, NO_MARKS])
    await vi.advanceTimersByTimeAsync(10_000)
    expect(reads()).toBe(2)
  })

  // Fails without: "Clear the marks" taking the run off the drawing and stopping its reading.
  it('forgets the run it is told to clear', async () => {
    get.mockResolvedValue(reading('running', 2))
    const watching = watched()
    watching.start(412, OPEN)
    await settled()

    watching.clear()
    await nextTick()

    expect([watching.run.value, watching.marks.value]).toEqual([null, NO_MARKS])
    await vi.advanceTimersByTimeAsync(10_000)
    expect(reads()).toBe(1)
  })

  // Fails without: the marks of one version gone when another is opened.
  it('forgets the run when another version is opened', async () => {
    get.mockResolvedValue(reading('running', 2))
    const version = ref(42)
    const watching = watched({ version: () => version.value })
    watching.start(412, OPEN)
    await settled()

    version.value = 43
    await nextTick()

    expect(watching.run.value).toBeNull()
    await vi.advanceTimersByTimeAsync(10_000)
    expect(reads()).toBe(1)
  })

  // Fails without: nothing watched of a run asked for at another version, or of an edited graph.
  it.each([['another version is open', { version: () => 43 }], ['the graph is edited', { edited: () => true }]])('watches nothing where %s', async (_, over) => {
    const watching = watched(over)

    watching.start(412, OPEN)
    await settled()

    expect([reads(), watching.run.value]).toEqual([0, null])
  })

  // Fails without: the marks kept off a run whose version is not the one open, as where the active version moved.
  it('draws no run of another version than the open one', async () => {
    answers(reading('done', 3, 412, { id: 43, number: 2 }))
    const watching = watched()

    watching.start(412, OPEN)
    await settled()

    expect([watching.run.value, watching.marks.value]).toEqual([null, NO_MARKS])
  })

  // Fails without: a run whose first read failed named, and read again until it is read.
  it('keeps the run asked for in sight and reads it again after a first read that fails', async () => {
    get.mockRejectedValueOnce(new ApiError(500)).mockResolvedValue(reading('done', 3))
    const watching = watched()

    watching.start(412, OPEN)
    await settled()
    expect(watching.line.value).toMatchObject({ asked: { run: 412, number: 1 }, run: null, unread: 'failed' })

    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect([watching.line.value!.unread, watching.line.value!.run!.id]).toEqual([null, 412])
  })

  // Fails without: a run that may not be read, or is not there, asked for once.
  it.each([[403, 'forbidden'], [404, 'missing']])('does not read again after %s', async (status, state) => {
    get.mockRejectedValue(new ApiError(status))
    const watching = watched()

    watching.start(412, OPEN)
    await vi.advanceTimersByTimeAsync(60_000)

    expect([reads(), watching.line.value!.unread]).toEqual([1, state])
  })

  // Fails without: a second run asked for taking the place of the first.
  it('shows the run asked for last, alone', async () => {
    answers(reading('done', 3), reading('done', 1, 413))
    const watching = watched()
    watching.start(412, OPEN)
    await settled()

    watching.start(413, OPEN)
    await settled()

    expect(watching.run.value!.id).toBe(413)
    expect([...watching.marks.value.lit!.nodes]).toEqual(['start'])
  })
})

describe('useEditorRun, between its readings', () => {
  // Fails without: the time of the step at work standing still once a reading failed.
  it('stops the time when a reading fails', async () => {
    const working = { run: { id: 412, status: 'running', expired: false, version: OPEN, steps: [{ sequence: 1, node_id: 'collect', type: 'tool', port: null, duration_ms: null, running_ms: 2_000 }] }, chain: null } as unknown as RunAnswer
    get.mockResolvedValueOnce(working).mockRejectedValue(new ApiError(500))
    const watching = watched()
    watching.start(412, OPEN)
    await settled()
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    const stood = watching.workingMs.value

    await vi.advanceTimersByTimeAsync(5_000)

    expect(watching.workingMs.value).toBe(stood)
  })

  // Fails without: the run asked for before not shown as the one asked for now, while that one is being read.
  it('shows no run while the one asked for is not read', async () => {
    get.mockResolvedValueOnce(reading('done', 3)).mockReturnValue(new Promise(() => {}))
    const watching = watched()
    watching.start(412, OPEN)
    await settled()

    watching.start(413, OPEN)
    await settled()

    expect([watching.run.value, watching.line.value!.run]).toEqual([null, null])
  })
})
