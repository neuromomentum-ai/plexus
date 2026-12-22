import { describe, expect, it } from 'vitest'
import type { ConversationAnswer, EntryTurn, RunTurn } from '../types'
import { NO_CONVERSATION, NO_MATCH } from './words'
import { bubbles, CONVERSATIONS, conversationPath, conversationPlace, conversationTitle, emptyListSentence, filterQuery, flowOfUnreadList, listFilters, listQuery, placeLine, runsOfThread, threadsPath, withEarlier } from './page'

const ID = '8f3cb2aa-0000-4000-8000-000000000a91'
const run = (over: Partial<RunTurn> = {}): RunTurn => ({
  kind: 'run', key: 'run:1042', run_id: 1042, status: 'done', asked: 'What does it cost?', answered: 'It depends.', at: '2026-12-07T14:02:00Z',
  version: 7, ended_at: 'answered', tag: null, duration_ms: 3100, cost_usd: '0.004000', failure: null, ...over,
})
const entry = (over: Partial<EntryTurn> = {}): EntryTurn => ({ kind: 'ready', key: 'entry:7', asked: null, answered: 'The user read the ready answer.', data: {}, at: '2026-12-07T14:03:00Z', ...over })
const answer = (turns: (RunTurn | EntryTurn)[], earlier: string | null): ConversationAnswer => ({
  thread: { id: ID, key: 'user-42', flow: { slug: 'assistant', name: 'Assistant' }, began: '2026-12-07T14:02:00Z', last: '2026-12-07T14:09:00Z', runs: 1, refused: 0, entries: 1, cost_usd: null },
  turns,
  earlier,
  retention_days: null,
})

describe('CONVERSATIONS', () => {
  it('says what the mockups say', () => {
    expect(CONVERSATIONS.heading).toBe('Its conversations')
    expect(CONVERSATIONS.open).toBe('All conversations')
    expect(CONVERSATIONS.pageHeading('Assistant')).toBe('The conversations of Assistant')
    expect(CONVERSATIONS.conversationHeading('Assistant')).toBe('A conversation with Assistant')
    expect(CONVERSATIONS.runs).toBe('Its runs')
    expect(CONVERSATIONS.refusedOnly).toBe('Only those with a refused turn')
  })
})

describe('listFilters', () => {
  it('reads the filters and the page from the address, the last of a repeated one, as given', () => {
    expect(listFilters({ key: 'user-42', refused: '1', from: '2026-12-01', to: '2026-12-07', page: '2' })).toEqual({ key: 'user-42', refused: '1', from: '2026-12-01', to: '2026-12-07', page: '2' })
    expect(listFilters({ key: ['a', 'b'] })).toEqual({ key: 'b', refused: '', from: '', to: '', page: '' })
    expect(listFilters({ other: 'x', key: null })).toEqual({ key: '', refused: '', from: '', to: '', page: '' })
  })
})

describe('threadsPath', () => {
  it('asks the API for the list with what the address gives, and nothing for what it does not', () => {
    expect(threadsPath('assistant', listFilters({}))).toBe('flows/assistant/threads')
    expect(threadsPath('a b', listFilters({ key: 'user 42', refused: '1', page: '2' }))).toBe('flows/a%20b/threads?key=user+42&refused=1&page=2')
    expect(threadsPath('assistant', listFilters({ from: '2026-12-01', to: 'later' }))).toBe('flows/assistant/threads?from=2026-12-01&to=later')
  })
})

describe('filterQuery', () => {
  it('keeps in the address what the form says, the empty ones left out, and goes back to the first page', () => {
    expect(filterQuery({ key: ' user-42 ', refused: true, from: '2026-12-01', to: '' })).toEqual({ key: 'user-42', refused: '1', from: '2026-12-01' })
    expect(filterQuery({ key: '', refused: false, from: '', to: '' })).toEqual({})
  })
})

describe('listQuery', () => {
  // Fails without: the page number would be kept in the address with the filters, so a changed filter would stay on a later page.
  it('keeps the filters that are set and leaves the page out', () => {
    expect(listQuery(listFilters({ key: 'user-42', page: '3' }))).toEqual({ key: 'user-42' })
  })
})

describe('emptyListSentence', () => {
  const none = { key: '', refused: '', from: '', to: '', page: '' }

  it('says the flow has no conversation when nothing filters the list and it holds none', () => {
    expect(emptyListSentence(none, 0)).toBe(NO_CONVERSATION)
  })

  it('says none matches when a filter is given, or when a page is past the last one', () => {
    expect(emptyListSentence({ ...none, key: 'nobody' }, 0)).toBe(NO_MATCH)
    expect(emptyListSentence({ ...none, refused: '1' }, 0)).toBe(NO_MATCH)
    expect(emptyListSentence({ ...none, from: '2026-12-01' }, 0)).toBe(NO_MATCH)
    expect(emptyListSentence({ ...none, to: '2026-12-01' }, 0)).toBe(NO_MATCH)
    expect(emptyListSentence({ ...none, page: '9' }, 3)).toBe(NO_MATCH)
  })
})

describe('flowOfUnreadList', () => {
  it('reads the flow for its name only when the list could not be read: the list names it otherwise', () => {
    expect(flowOfUnreadList('a b', 'loading')).toBeNull()
    expect(flowOfUnreadList('a b', 'ready')).toBeNull()
    expect(flowOfUnreadList('a b', 'failed')).toBe('flows/a%20b')
    expect(flowOfUnreadList('a b', 'forbidden')).toBe('flows/a%20b')
    expect(flowOfUnreadList('a b', 'missing')).toBe('flows/a%20b')
  })
})

describe('conversationPath', () => {
  it('reads a conversation, and the turns before one of its turns', () => {
    expect(conversationPath(ID)).toBe(`threads/${ID}`)
    expect(conversationPath(ID, 'run:1042')).toBe(`threads/${ID}?before=run%3A1042`)
  })
})

describe('runsOfThread', () => {
  it("leads to the runs list filtered by the thread's id", () => {
    expect(runsOfThread(ID)).toEqual({ name: 'runs', query: { thread: ID } })
  })
})

describe('placeLine', () => {
  it("says a run's place in the words of the run's page, the conversation apart, to be a link", () => {
    expect(placeLine({ turn: 2, of: 4 }, { id: ID, key: 'user-42' })).toEqual({ said: 'Run 2 of 4 in the conversation ', key: 'user-42' })
    expect(placeLine({ turn: 1, of: 3 }, { id: ID, key: null })).toEqual({ said: 'Run 1 of 3 in the conversation ', key: '8f3cb2aa' })
    expect(placeLine({ turn: 2, of: 3 }, { id: ID })).toEqual({ said: 'Run 2 of 3 in the conversation ', key: '8f3cb2aa' })
  })
})

describe('conversationPlace', () => {
  const runs = (...ids: number[]) => ids.map((id) => ({ id }))

  it('names the conversation of every run on a thread, a run alone on it too', () => {
    expect(conversationPlace({ id: ID, key: 'user-42', runs: runs(7) }, 7)).toEqual({ said: 'Run 1 of 1 in the conversation ', key: 'user-42' })
    expect(conversationPlace({ id: ID, key: null, runs: runs(5, 7, 9) }, 7)).toEqual({ said: 'Run 2 of 3 in the conversation ', key: '8f3cb2aa' })
    expect(conversationPlace({ id: ID, runs: runs(5, 7) }, 7)).toEqual({ said: 'Run 2 of 2 in the conversation ', key: '8f3cb2aa' })
  })

  it('says nothing of a run on no thread, or one its thread does not list', () => {
    expect(conversationPlace(null, 7)).toBeNull()
    expect(conversationPlace({ id: ID, key: 'user-42', runs: runs(5) }, 7)).toBeNull()
  })
})

describe('conversationTitle', () => {
  it('names the thread and the flow', () => {
    expect(conversationTitle(answer([], null).thread)).toBe('user-42, a conversation with Assistant · Plexus')
  })
})

describe('bubbles', () => {
  it("draws a run as what the user said on the left and the answer on the right, with its run under it", () => {
    expect(bubbles([run({ tag: 'draft' })])).toEqual([
      { key: 'run:1042:asked', side: 'left', look: 'user', head: 'The user · 14:02', texts: ['What does it cost?'], run: null, foot: null },
      {
        key: 'run:1042', side: 'right', look: 'answer', head: 'The answer · 14:02, 3.10 s', texts: ['It depends.'],
        run: { id: 1042, label: 'Run 1042', rest: 'version 7 · ended at answered · tag draft · 0.00400 USD' }, foot: null,
      },
    ])
  })

  it('says a failed run has no answer, with its failure and its run', () => {
    const [, failed] = bubbles([run({ status: 'failed', answered: null, failure: 'provider', ended_at: null })])

    expect(failed).toMatchObject({ look: 'failed', side: 'right', texts: ["No answer: the run failed (the model's provider)."], run: { id: 1042, label: 'Run 1042' } })
  })

  it('says a run that answered no text so, and draws no bubble of the user when nothing was asked', () => {
    const drawn = bubbles([run({ asked: null, answered: null })])

    expect(drawn).toHaveLength(1)
    expect(drawn[0]).toMatchObject({ look: 'answer', texts: [CONVERSATIONS.noText] })
  })

  it('says a run that is still running or waits on the queue so, and not that it answered no text', () => {
    expect(bubbles([run({ status: 'running', answered: null, ended_at: null })])[1]).toMatchObject({ look: 'answer', texts: ['This run has not finished.'] })
    expect(bubbles([run({ status: 'queued', answered: null, ended_at: null })])[1]).toMatchObject({ look: 'answer', texts: ['This run waits on the queue.'] })
  })

  it("draws a refused turn as what the user said, then the refusal in the warning's look with the limit's line", () => {
    const refused = entry({ kind: 'refused', key: 'entry:9', asked: 'And another draft?', answered: 'You have asked a lot today.', data: { reason: 'rate', period: null, caller: 'user-42', tag: 'draft' }, at: '2026-12-07T14:09:00Z' })

    expect(bubbles([refused])).toEqual([
      { key: 'entry:9:asked', side: 'left', look: 'user', head: 'The user · 14:09', texts: ['And another draft?'], run: null, foot: null },
      {
        key: 'entry:9', side: 'right', look: 'refused', head: 'Refused · 14:09 · a limit of runs', texts: ["The flow's refusal: You have asked a lot today."], run: null,
        foot: 'A limit for the caller user-42 and the tag draft was reached: no model was called, nothing was paid.',
      },
    ])
  })

  it("says a refusal that gave no words so", () => {
    const [, refused] = bubbles([entry({ kind: 'refused', asked: 'Hi', answered: null, data: { reason: 'budget', period: 'day' } })])

    expect(refused!.texts).toEqual(['No words were given for this refusal.'])
  })

  it("draws an entry of the application dashed on the right, with its kind, what it asked and answered, and that no model was called", () => {
    expect(bubbles([entry({ asked: 'Prices', answered: 'Read.' })])).toEqual([
      { key: 'entry:7', side: 'right', look: 'application', head: 'The application · 14:03 · ready', texts: ['Prices', 'Read.'], run: null, foot: 'Added by the application: no model was called.' },
    ])
    expect(bubbles([entry({ asked: '', answered: null })])[0]!.texts).toEqual([])
  })

  it('keeps the order of the turns', () => {
    const drawn = bubbles([run(), entry(), run({ key: 'run:1043', run_id: 1043, asked: null })])

    expect(drawn.map((one) => one.key)).toEqual(['run:1042:asked', 'run:1042', 'entry:7', 'run:1043'])
  })
})

describe('withEarlier', () => {
  it('puts the turns before ahead of those shown, with where the turns before them begin', () => {
    const shown = answer([run({ key: 'run:1043', run_id: 1043 })], 'run:1043')
    const before = answer([run(), entry()], 'entry:3')

    const joined = withEarlier(before, shown)
    expect(joined.turns.map((turn) => turn.key)).toEqual(['run:1042', 'entry:7', 'run:1043'])
    expect(joined.earlier).toBe('entry:3')
    expect(joined.thread).toBe(shown.thread)
  })

  it('shows a turn once when it is in both', () => {
    const shown = answer([entry(), run({ key: 'run:1043', run_id: 1043 })], 'entry:7')

    expect(withEarlier(answer([run(), entry()], null), shown).turns.map((turn) => turn.key)).toEqual(['run:1042', 'entry:7', 'run:1043'])
  })
})
