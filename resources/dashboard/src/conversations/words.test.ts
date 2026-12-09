import { describe, expect, it } from 'vitest'
import type { EntryTurn, RunTurn, ThreadHead, ThreadRow } from '../types'
import {
  ADDED_BY_THE_APPLICATION,
  EARLIER_TURNS,
  NO_CONVERSATION,
  NO_MATCH,
  OLDER_CONVERSATIONS,
  boxLine,
  entryHead,
  failedLine,
  unendedLine,
  headSpan,
  headWords,
  keyShown,
  listBegan,
  listLast,
  placeWords,
  quoted,
  refusalOwnWords,
  refusedHead,
  refusedLimitLine,
  retentionLine,
  rowMeta,
  rowWhen,
  runAnswerHead,
  runMeta,
  userHead,
} from './words'

const row = (over: Partial<ThreadRow> = {}): ThreadRow => ({ id: '8f3cb2aa-0000-4000-8000-000000000a91', key: 'user-42', began: '2026-12-07T14:02:00Z', last: '2026-12-07T14:09:00Z', turns: 4, refused: 1, last_said: 'Hi', ...over })
const head = (over: Partial<ThreadHead> = {}): ThreadHead => ({
  id: '8f3cb2aa-0000-4000-8000-000000000a91', key: 'user-42', flow: { slug: 'assistant', name: 'Assistant' }, began: '2026-12-07T14:02:00Z', last: '2026-12-07T14:09:00Z',
  runs: 3, refused: 1, entries: 2, cost_usd: '0.015300', ...over,
})
const run = (over: Partial<RunTurn> = {}): RunTurn => ({ kind: 'run', key: 'run:1042', run_id: 1042, status: 'done', asked: 'Q', answered: 'A', at: '2026-12-07T14:02:00Z', version: 7, ended_at: 'answered', tag: null, duration_ms: 3100, cost_usd: '0.004000', failure: null, ...over })
const entry = (over: Partial<EntryTurn> = {}): EntryTurn => ({ kind: 'refused', key: 'entry:1', asked: 'Q', answered: 'No.', data: { reason: 'rate', period: null }, at: '2026-12-07T14:09:00Z', ...over })

describe('the fixed sentences', () => {
  it('say what the mockups say', () => {
    expect(NO_CONVERSATION).toBe('This flow has no conversation yet.')
    expect(NO_MATCH).toBe('No conversation of this flow matches.')
    expect(OLDER_CONVERSATIONS).toBe('Older conversations')
    expect(EARLIER_TURNS).toBe('Earlier turns')
    expect(ADDED_BY_THE_APPLICATION).toBe('Added by the application: no model was called.')
  })
})

describe('keyShown', () => {
  it('names a thread by its key, else by the first eight characters of its id', () => {
    expect(keyShown('user-42', 'abc')).toBe('user-42')
    expect(keyShown(null, '8f3cb2aa-0000-4000-8000-000000000a91')).toBe('8f3cb2aa')
    expect(keyShown('', '8f3cb2aa-0000')).toBe('8f3cb2aa')
  })
})

describe('boxLine', () => {
  it('says how many threads and how many had a turn refused', () => {
    expect(boxLine({ count: 128, refused: 14 })).toBe('128 threads; 14 had a turn refused. The newest:')
    expect(boxLine({ count: 1000, refused: 1 })).toBe('1,000 threads; 1 had a turn refused. The newest:')
  })

  it('reads in the singular and when none was refused', () => {
    expect(boxLine({ count: 1, refused: 1 })).toBe('1 thread; 1 had a turn refused. The newest:')
    expect(boxLine({ count: 5, refused: 0 })).toBe('5 threads; none had a turn refused. The newest:')
  })
})

describe('a row', () => {
  it('says when and the turns and the refused', () => {
    expect(rowMeta(row())).toBe('7 Dec, 14:09 · 4 turns, 1 refused')
    expect(rowMeta(row({ turns: 6, refused: 0 }))).toBe('7 Dec, 14:09 · 6 turns')
    expect(rowMeta(row({ turns: 1 }))).toBe('7 Dec, 14:09 · 1 turn, 1 refused')
  })

  it('says its last turn without the day when the list gives it beside the beginning', () => {
    expect(rowWhen('2026-12-07T14:09:00Z')).toBe('7 Dec, 14:09')
    expect(rowWhen(null)).toBe('')
    expect(listBegan('2026-12-07T14:02:00Z')).toBe('7 Dec 2026, 14:02')
    expect(listLast(row())).toBe('14:09')
    expect(listLast(row({ last: '2026-12-08T09:00:00Z' }))).toBe('8 Dec, 09:00')
    expect(listLast(row({ last: null }))).toBe('')
  })

  it('quotes what was last said, and nothing when nothing was', () => {
    expect(quoted('And another draft?')).toBe('“And another draft?”')
    expect(quoted(null)).toBe('')
    expect(quoted('')).toBe('')
  })
})

describe('the head', () => {
  it('says the span, the counts and the cost', () => {
    expect(headWords(head())).toBe('from 7 Dec 2026, 14:02 to 14:09 UTC: 3 runs, 1 refused, 2 entries of the application, 0.02 USD.')
  })

  it('names the end day when the conversation crossed one, and leaves out what is none', () => {
    expect(headWords(head({ last: '2026-12-08T09:00:00Z', runs: 1, refused: 0, entries: 1, cost_usd: null }))).toBe(
      'from 7 Dec 2026, 14:02 to 8 Dec 2026, 09:00 UTC: 1 run, 1 entry of the application.',
    )
    expect(headSpan(head({ last: null }))).toBe('from 7 Dec 2026, 14:02 UTC')
  })

  it('says the retention only when there is one', () => {
    expect(retentionLine(30)).toBe('Turns older than 30 days are removed by the housekeeping.')
    expect(retentionLine(1)).toBe('Turns older than 1 day are removed by the housekeeping.')
    expect(retentionLine(null)).toBeNull()
  })
})

describe('the user and the run', () => {
  it('heads what the user said with its time', () => {
    expect(userHead(run())).toBe('The user · 14:02')
    expect(userHead(run({ at: null }))).toBe('The user')
  })

  it('heads the answer with its time and how long it took', () => {
    expect(runAnswerHead(run())).toBe('The answer · 14:02, 3.10 s')
    expect(runAnswerHead(run({ duration_ms: null }))).toBe('The answer · 14:02')
  })

  it('says the run, its version, end, tag and cost under the answer', () => {
    expect(runMeta(run({ tag: 'draft' }))).toEqual({ label: 'Run 1042', rest: 'version 7 · ended at answered · tag draft · 0.00400 USD' })
    expect(runMeta(run({ version: null, ended_at: null, cost_usd: null }))).toEqual({ label: 'Run 1042', rest: '' })
  })

  it('says a failed run in words, with its failure when it is said', () => {
    expect(failedLine('provider')).toBe("No answer: the run failed (the model's provider).")
    expect(failedLine('limit')).toBe('No answer: the run failed (a limit of steps or time).')
    expect(failedLine(null)).toBe('No answer: the run failed.')
    expect(failedLine(undefined)).toBe('No answer: the run failed.')
    expect(failedLine('')).toBe('No answer: the run failed.')
    expect(failedLine('gone_wrong')).toBe('No answer: the run failed (gone_wrong).')
  })

  it('says a run that has not ended in the run page\'s words: running, or waiting on the queue', () => {
    expect(unendedLine('running')).toBe('This run has not finished.')
    expect(unendedLine('queued')).toBe('This run waits on the queue.')
    expect(unendedLine('done')).toBeNull()
    expect(unendedLine('failed')).toBeNull()
  })
})

describe('an entry of the application', () => {
  it('heads it with its time and kind', () => {
    expect(entryHead(entry({ kind: 'ready' }))).toBe('The application · 14:09 · ready')
  })
})

describe('a refused turn', () => {
  it('heads it with its time and reason', () => {
    expect(refusedHead(entry())).toBe('Refused · 14:09 · a limit of runs')
    expect(refusedHead(entry({ data: {} }))).toBe('Refused · 14:09')
  })

  it("says the flow's words, or that it gave none", () => {
    expect(refusalOwnWords('You have asked a lot today.')).toBe("The flow's refusal: You have asked a lot today.")
    expect(refusalOwnWords('')).toBe('No words were given for this refusal.')
    expect(refusalOwnWords(null)).toBe('No words were given for this refusal.')
  })

  it('names the limit by the reason and the period, ending as the spec says', () => {
    const end = 'no model was called, nothing was paid.'

    expect(refusedLimitLine({ reason: 'rate' })).toBe(`A limit of the flow was reached: ${end}`)
    expect(refusedLimitLine({ reason: 'budget', period: 'day' })).toBe(`The flow's budget for the day was spent: ${end}`)
    expect(refusedLimitLine({ reason: 'budget', period: 'month' })).toBe(`The flow's budget for the month was spent: ${end}`)
    expect(refusedLimitLine({ reason: 'budget', period: null })).toBe(`The flow's budget was spent: ${end}`)
    expect(refusedLimitLine({ reason: 'resting' })).toBe(`The flow was resting after repeated failures of its provider: ${end}`)
    expect(refusedLimitLine({ reason: 'unpriced' })).toBe(`A model the flow calls has no price: ${end}`)
    expect(refusedLimitLine({ reason: 'other' })).toBe(`The flow refused the turn (other): ${end}`)
    expect(refusedLimitLine({})).toBe(`The flow refused the turn: ${end}`)
  })

  it('names the caller and the tag whose limit was met, when the entry holds them', () => {
    const end = 'no model was called, nothing was paid.'

    expect(refusedLimitLine({ reason: 'rate', caller: 'user-42', tag: null })).toBe(`A limit for the caller user-42 was reached: ${end}`)
    expect(refusedLimitLine({ reason: 'rate', caller: null, tag: 'drafts' })).toBe(`A limit for the tag drafts was reached: ${end}`)
    expect(refusedLimitLine({ reason: 'rate', caller: 'user-42', tag: 'drafts' })).toBe(`A limit for the caller user-42 and the tag drafts was reached: ${end}`)
    expect(refusedLimitLine({ reason: 'rate', caller: '', tag: '' })).toBe(`A limit of the flow was reached: ${end}`)
    expect(refusedLimitLine({ reason: 'budget', period: 'day', caller: 'user-42' })).toBe(`The flow's budget for the day was spent (the turn of the caller user-42): ${end}`)
    expect(refusedLimitLine({ reason: 'budget', period: 'month', tag: 'drafts' })).toBe(`The flow's budget for the month was spent (the turn of the tag drafts): ${end}`)
    expect(refusedLimitLine({ reason: 'budget', period: 'day', caller: 'user-42', tag: 'drafts' })).toBe(`The flow's budget for the day was spent (the turn of the caller user-42 and the tag drafts): ${end}`)
  })
})

describe('placeWords', () => {
  it("says a run's place in its conversation", () => {
    expect(placeWords({ turn: 2, of: 4 }, { id: '8f3cb2aa-0000', key: 'user-42' })).toBe('Run 2 of 4 in the conversation user-42')
    expect(placeWords({ turn: 1, of: 2 }, { id: '8f3cb2aa-0000', key: null })).toBe('Run 1 of 2 in the conversation 8f3cb2aa')
  })
})
