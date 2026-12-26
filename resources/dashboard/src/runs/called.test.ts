import { describe, expect, it } from 'vitest'
import { wordsOf } from '../lineParts'
import type { CalledRun, RunStep } from '../types'
import { awaitedWords, calledWords, endsWords, usdCell } from './called'

const run = (change: Partial<CalledRun> = {}): CalledRun => ({
  id: 5401, stored: true, flow: { slug: 'order-checker', name: 'Order checker' }, version: 4, status: 'done', failure: null, duration_ms: 1840, cost_usd: 0.0042, called_model: true, wait: null, ...change,
})

const GONE: Partial<CalledRun> = { stored: false, flow: null, version: null, status: null, duration_ms: null, cost_usd: null, called_model: null }

/** A step of a sub-flow node that called run 5401 and left by its port. */
const step = (port: string | null, called: CalledRun | null = run(), change: Partial<RunStep> = {}): RunStep => ({
  sequence: 2, node_id: 'check', type: 'subflow', port, duration_ms: 12, cost_usd: null, provider: null, model: null, input_tokens: 0, output_tokens: 0, cache_read_tokens: 0, cache_write_tokens: 0,
  input: null, output: null, error: null, failure: null, loaded_skills: [], called, said: false, ...change,
})

const refused = (failure: string | null, error: string | null = null, called = run({ status: 'refused', failure })) => step('refused', called, { output: { run: 5401, failure, error } })

const said = (one: RunStep, own: number | null = 0.0061) => {
  const words = calledWords(one, own)

  return words === null ? null : wordsOf(words.parts)
}

describe('calledWords', () => {
  // Fails without: the sentence of a call that ended done, both sums with five decimals, and the way to the called run.
  it('says what a done run took and cost, and that the cost is its own', () => {
    expect(said(step('out'))).toBe(
      "It called Run 5401 of Order checker, version 4, which ended done after 1.84 s and cost 0.00420 USD. That cost is the called run's own: it is not in this run's 0.00610 USD. The chain's box adds them.",
    )
    expect(calledWords(step('out'), null)!.parts[1]).toEqual({ text: 'Run 5401 of Order checker', to: '/runs/5401' })
  })

  // Fails without: the words for a sum that is not there, of this run and of the called one.
  it('says no sum that is not there', () => {
    expect(said(step('out'), null)).toContain("it is not in this run's cost. The chain's box adds them.")
    expect(said(step('out', run({ cost_usd: null, called_model: false })))).toBe('It called Run 5401 of Order checker, version 4, which ended done after 1.84 s and cost nothing.')
    expect(said(step('out', run({ cost_usd: 0 })))).toContain('and cost nothing.')
  })

  // Fails without: a cost that is not known told from none, of a done run and of a failed one, and nothing said where the answer does not tell them apart.
  it('says that the cost is not known when a model it called has no price', () => {
    const failed = (change: Partial<CalledRun>) => said(step('failed', run({ status: 'failed', failure: 'limit', cost_usd: null, ...change }), { output: { run: 5401, failure: 'limit', error: 'It broke.' } }))

    expect(said(step('out', run({ cost_usd: null })))).toBe(
      'It called Run 5401 of Order checker, version 4, which ended done after 1.84 s. Its cost is not known: a model it called has no price.',
    )
    expect(failed({})).toBe(
      'It called Run 5401 of Order checker, version 4, which failed after 1.84 s: a limit of steps or time. Its cost is not known: a model it called has no price. The node left by failed.',
    )
    expect(said(step('out', run({ cost_usd: null, called_model: undefined })))).toBe('It called Run 5401 of Order checker, version 4, which ended done after 1.84 s.')
  })

  // Fails without: the failed form, its reason from the step's output, and its cost only where there is one.
  it('says why a called run failed', () => {
    const failed = (failure: string | null, change: Partial<CalledRun> = {}) => step('failed', run({ status: 'failed', failure, ...change }), { output: { run: 5401, failure, error: 'It broke.' } })

    expect(said(failed('limit'))).toBe('It called Run 5401 of Order checker, version 4, which failed after 1.84 s: a limit of steps or time. It cost 0.00420 USD of its own. The node left by failed.')
    expect(said(failed('limit', { duration_ms: null, cost_usd: null, called_model: false }))).toBe('It called Run 5401 of Order checker, version 4, which failed: a limit of steps or time. The node left by failed.')
    expect(said(failed(null, { cost_usd: null, called_model: false }))).toBe('It called Run 5401 of Order checker, version 4, which failed after 1.84 s. The node left by failed.')
  })

  // Fails without: a refusal told by what refused it: the called flow's fences, the chain, or the input.
  it('says what refused a call', () => {
    expect(said(refused('budget'))).toBe(
      "It asked for a run of Order checker, and that flow's fences refused it: its budget was spent. Run 5401 is stored as refused; nothing was played or paid. The node left by refused.",
    )
    expect(said(refused('chain'))).toBe(
      'It asked for a run of Order checker, and it was refused: the chain of runs reached its depth. Run 5401 is stored as refused; nothing was played or paid. The node left by refused.',
    )
    expect(said(refused('chain_budget'))).toContain("and it was refused: the chain's budget was spent.")
    expect(said(refused('input', 'order is required; tone must be a text'))).toBe(
      'The call was refused: its input did not fit version 4 of Order checker. order is required; tone must be a text. Run 5401 keeps the input it would have had. The node left by refused.',
    )
    expect(calledWords(refused('budget'), null)!.parts[1]).toEqual({ text: 'Run 5401', to: '/runs/5401' })
  })

  // Fails without: the case's answer told before the called run is looked for, since there is none.
  it("says that a case answered in the called flow's place, and by which port", () => {
    expect(said(step('failed', null, { said: true }))).toBe('The case answered for this call, so the called flow was not played. The node left by failed.')
  })

  // Fails without: the line of a called run that is gone, which has no name, no version and no page to lead to.
  it('says that the called run is no longer stored', () => {
    expect(calledWords(step('out', run(GONE)), 0.0061)).toEqual({ parts: ['It called run 5401, which is no longer stored.'] })
  })

  // Fails without: null for a step that still waits, for one that called nothing, and for another node's.
  it('says nothing of a step that has not left, called nothing or is of another node', () => {
    expect(calledWords(step(null), null)).toBeNull()
    expect(calledWords(step('refused', null), null)).toBeNull()
    expect(calledWords(step('out', run(), { type: 'agent' }), null)).toBeNull()
  })
})

describe('usdCell', () => {
  // Fails without: the called run named where a step's cost stands, while it waits too, and null where the step has a cost of its own.
  it('says in which run the cost is', () => {
    expect(usdCell(step(null))).toBe('in run 5401')
    expect(usdCell(step('out', null))).toBeNull()
  })
})

describe('awaitedWords', () => {
  // Fails without: what the awaited run does now, by its own wait and status, and a run that is gone said as gone.
  it('says what the awaited run does', () => {
    expect(awaitedWords(run({ status: 'waiting', wait: { kind: 'person', due_at: null } }))).toBe(' waits for a person')
    expect(awaitedWords(run({ status: 'waiting', wait: { kind: 'time', due_at: '2026-12-14T08:00:00Z' } }))).toBe(' waits until 14 Dec, 08:00')
    expect(awaitedWords(run({ status: 'waiting', wait: { kind: 'run', due_at: null } }))).toBe(' waits for a run')
    expect(awaitedWords(run({ status: 'running' }))).toBe(' is being played')
    expect(awaitedWords(run({ status: 'done' }))).toBe(' has ended')
    expect(awaitedWords(run(GONE))).toBe(' is no longer stored')
  })

  // Fails without: a run whose wait is over and that no job has taken on said as one that goes on soon, a person's answer named.
  it.each([
    ['yes', ' was answered and goes on soon'],
    ['no', ' was answered and goes on soon'],
    ['none', ' goes on soon'],
    ['passed', ' goes on soon'],
    ['ended', ' goes on soon'],
    [undefined, ' goes on soon'],
  ])('says that a run whose wait ended with %s goes on soon', (answer, words) => {
    expect(awaitedWords(run({ status: 'waiting', answer }))).toBe(words)
  })
})

describe('endsWords', () => {
  // Fails without: the line of a called run's box about the run that waits for it.
  it('says how the waiting run goes on', () => {
    expect(endsWords(5400)).toBe('When this run ends, run 5400 goes on: by out when it ended done, by failed when it was stopped or failed.')
  })
})
