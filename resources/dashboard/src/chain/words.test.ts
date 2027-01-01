import { describe, expect, it } from 'vitest'
import type { RunChain } from '../types'
import { bigChain, sevenRuns, spentChain } from './fixture'
import { CHAIN, foot, lead, moreWords, placeLine, startedWords } from './words'

const said = (line: ReturnType<typeof placeLine>): string => `${line.before}${line.run === null ? '' : `Run ${line.run}`}${line.middle}${line.first === null ? '' : `Run ${line.first}`}${line.after}`

describe('placeLine', () => {
  // Fails without: one of the three places a run may have in its chain, or the starter said to wait only where it does.
  it.each<[string, RunChain, number, number | null, string]>([
    ['of a run the first one started', sevenRuns(), 5122, null, 'Started by Run 5120, which began its chain.'],
    ['of a run further down', spentChain(), 5306, null, 'Started by Run 5304, in the chain that Run 5301 began.'],
    ['of the first run', sevenRuns({ starter: null }), 5120, null, 'It began a chain of 7 runs.'],
    ['of the first run with a big chain', bigChain({ starter: null, runs: 4312 }), 6001, null, 'It began a chain of 4,312 runs.'],
    ['of a run the first one waits for', sevenRuns(), 5122, 5120, 'Started by Run 5120, which began its chain and waits for this run.'],
    ['of a run further down that its starter waits for', spentChain(), 5306, 5304, 'Started by Run 5304, which waits for this run, in the chain that Run 5301 began.'],
  ])('says the place %s', (_, chain, own, awaitedBy, words) => {
    expect(said(placeLine(chain, own, awaitedBy))).toBe(words)
  })
})

describe('lead', () => {
  // Fails without: the count, the depth and the beginning, or the words for a first run that is gone.
  it('says how big the chain is and when it began', () => {
    expect(lead(sevenRuns())).toBe('7 runs, the deepest at depth 2. Run 5120 began it on 13 Dec 2026, 10:42 UTC.')
    expect(lead(sevenRuns({ began_at: null }))).toBe('7 runs, the deepest at depth 2. The run that began it is no longer stored.')
  })

  // Fails without: the singular of a chain whose other runs are gone.
  it('says one run as one', () => {
    expect(lead(sevenRuns({ runs: 1, deepest: 1, began_at: null }))).toBe('1 run, the deepest at depth 1. The run that began it is no longer stored.')
  })
})

describe('moreWords', () => {
  // Fails without: the singular of one run more.
  it('counts the runs not shown', () => {
    expect(moreWords(41)).toBe('and 41 more runs that this run itself started: ')
    expect(moreWords(1)).toBe('and 1 more run that this run itself started: ')
  })
})

describe('startedWords', () => {
  // Fails without: the stored word of a start that has no words.
  // Fails without: a draft's run said by who asked for it from the editor.
  it('says what started a run', () => {
    const [first] = sevenRuns().rows
    const by = (triggered_by: string, caller: string | null) => startedWords({ ...first!, triggered_by, caller })

    expect(by('flow', 'flow:order-follow-up')).toBe('by the end of a run of the flow order-follow-up')
    expect(by('record', 'record:orders')).toBe('by an event of the record orders')
    expect(by('draft', 'editor:Ona')).toBe('from the editor by Ona')
    expect(by('chat', null)).toBe('chat')
  })
})

describe('foot', () => {
  const REFUSED = ' A start that would join the chain once it is spent is refused.'

  // Fails without: the sum against its budget, whose budget it is, and the bar's name.
  it('sets what is spent against the budget of the first run\'s flow', () => {
    expect(foot(sevenRuns({ unended: null }))).toEqual({
      soFar: null,
      sum: { label: 'Spent by the chain', spent: '0.01420', of: ' of 0.50 USD', share: 2, reached: false, name: 'Spent by the chain: 0.01420 of 0.50 USD' },
      whose: { before: 'The 0.50 USD is the chain budget of ', flow: { slug: 'order-follow-up', name: 'Order follow-up' }, after: `, the flow of the run that began the chain.${REFUSED}` },
      line: null,
    })
  })

  // Fails without: the sum said as the least where a model call of the chain has no price, with and without a budget, once it is reached, and to a screen reader.
  it('says at least where a model call has no price', () => {
    expect(foot(sevenRuns({ partial: true })).sum).toMatchObject({ spent: 'at least 0.01420', of: ' of 0.50 USD: some calls have no price', name: 'Spent by the chain: at least 0.01420 of 0.50 USD: some calls have no price' })
    expect(foot(spentChain({ partial: true })).sum).toMatchObject({ spent: 'at least 0.50210', reached: true })
    expect(foot(sevenRuns({ partial: true, budget: null })).line).toEqual({ before: 'The chain has spent ', strong: 'at least 0.01420 USD', after: ' so far: some calls have no price. No chain budget bounds it: its depth alone does.' })
    expect(foot(sevenRuns({ partial: true, budget: null, unended: null })).line!.after).toBe(': some calls have no price. No chain budget bounds it: its depth alone does.')
  })

  // Fails without: the default's own sentence, which names no flow though the first run has one.
  it('says when the budget is the application\'s', () => {
    const { budget } = sevenRuns()

    expect(foot(sevenRuns({ budget: { ...budget!, default: true } })).whose).toEqual({ before: `The 0.50 USD is the application's default (plexus.chain.budget).${REFUSED}`, flow: null, after: '' })
  })

  // Fails without: the sentence of a budget reached, in the place of whose it is.
  it('says why a chain can end over its budget once it is reached', () => {
    const read = foot(spentChain())

    expect(read.sum).toMatchObject({ share: 100, reached: true })
    expect(read.whose).toEqual({ before: CHAIN.reached, flow: null, after: '' })
  })

  // Fails without: a bar short of its end while a start may still join.
  it('holds the bar short of full until the budget is reached', () => {
    expect(foot(sevenRuns({ spent_usd: '0.499999' })).sum!.share).toBe(99)
  })

  // Fails without: the first word of a chain that still goes on, by what holds it.
  it.each<[RunChain['unended'], string | null]>([
    ['running', 'So far: a run of the chain is still played. '],
    ['waiting', 'So far: a run of the chain waits. '],
    ['queued', 'So far: a run of the chain is still queued. '],
    [null, null],
  ])('begins by saying that a run is %s', (unended, words) => {
    expect(foot(sevenRuns({ unended })).soFar).toBe(words)
  })

  // Fails without: the line of a chain that nothing bounds, with `so far` only while it goes on.
  it('says that no budget bounds the chain', () => {
    expect(foot(sevenRuns({ budget: null }))).toEqual({
      soFar: null, sum: null, whose: null,
      line: { before: 'The chain has spent ', strong: '0.01420 USD', after: ' so far. No chain budget bounds it: its depth alone does.' },
    })
    expect(foot(sevenRuns({ budget: null, unended: null })).line!.after).toBe('. No chain budget bounds it: its depth alone does.')
  })
})
