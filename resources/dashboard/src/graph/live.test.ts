import { describe, expect, it } from 'vitest'
import { atWork, into, visits } from './live'

const step = (sequence: number, node_id: string, port: string | null, duration_ms: number | null, running_ms?: number | null, undone?: boolean) => ({
  sequence,
  node_id,
  port,
  duration_ms,
  ...(running_ms === undefined ? {} : { running_ms }),
  ...(undone === undefined ? {} : { undone }),
})

const nodes = [{ id: 'start' }, { id: 'read' }, { id: 'pick' }, { id: 'facts' }, { id: 'published' }]
const edges = [
  { from: 'start', port: 'out', to: 'read' },
  { from: 'read', port: 'out', to: 'pick' },
  { from: 'pick', port: 'out', to: 'facts' },
  { from: 'facts', port: 'fail', to: 'pick' },
  { from: 'facts', port: 'pass', to: 'published' },
]

describe('atWork', () => {
  const steps = [step(1, 'start', 'out', 0, null), step(2, 'read', 'out', 1400, null), step(3, 'facts', null, null, 12000)]

  it('is the last step of a run being played, while the server says it runs', () => {
    expect(atWork('running', steps)?.sequence).toBe(3)
  })

  it('is none for a run that is not being played, though its last step never ended', () => {
    for (const status of ['done', 'failed', 'refused', 'queued']) {
      expect(atWork(status, steps)).toBeNull()
    }
  })

  it('is none when the last step has ended and the next is not written yet', () => {
    expect(atWork('running', [step(1, 'start', 'out', 0, null)])).toBeNull()
  })

  it('reads an older application, which says no time, by the step having no duration yet', () => {
    expect(atWork('running', [step(1, 'start', 'out', 0), step(2, 'read', null, null)])?.sequence).toBe(2)
    expect(atWork('running', [step(1, 'start', 'out', 0)])).toBeNull()
  })

  it('is none for a run with no step', () => {
    expect(atWork('running', [])).toBeNull()
  })
})

describe('into', () => {
  it('is the connection from the step before into the step at work', () => {
    const steps = [step(1, 'start', 'out', 0), step(2, 'read', 'out', 1), step(3, 'pick', null, null, 5)]

    expect(into(steps, edges, nodes, steps[2]!)).toBe('read\u0000out\u0000pick')
  })

  it('is a connection back when the run went back', () => {
    const steps = [step(1, 'pick', 'out', 1), step(2, 'facts', 'fail', 1), step(3, 'pick', null, null, 5)]

    expect(into(steps, edges, nodes, steps[2]!)).toBe('facts\u0000fail\u0000pick')
  })

  // Fails without: the failed step of a run that went on looked past, so that the connection into the step at work flows again.
  it('looks past the steps a going on undid to the step that led there', () => {
    const steps = [step(1, 'start', 'out', 0), step(2, 'read', 'out', 1), step(3, 'pick', null, 1, undefined, true), step(4, 'pick', null, null, 5)]

    expect(into(steps, edges, nodes, steps[3]!)).toBe('read\u0000out\u0000pick')
  })

  it('is none for the first step, for a port the graph has no connection for, and with no step at work', () => {
    const first = [step(1, 'start', null, null, 5)]
    const nowhere = [step(1, 'start', 'other', 1), step(2, 'read', null, null, 5)]

    expect(into(first, edges, nodes, first[0]!)).toBeNull()
    expect(into(nowhere, edges, nodes, nowhere[1]!)).toBeNull()
    expect(into(nowhere, edges, nodes, null)).toBeNull()
  })
})

describe('visits', () => {
  it('counts the nodes of the graph that a run visited more than once, in the order first visited', () => {
    const steps = [
      step(1, 'start', 'out', 0),
      step(2, 'pick', 'out', 1),
      step(3, 'facts', 'fail', 1),
      step(4, 'pick', 'out', 1),
      step(5, 'facts', 'pass', 1),
      step(6, 'gone', 'out', 1),
      step(7, 'gone', 'out', 1),
    ]

    expect([...visits(steps, nodes)]).toEqual([
      ['pick', 2],
      ['facts', 2],
    ])
  })
})
