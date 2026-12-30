import { describe, expect, it } from 'vitest'
import { ApiError, UnreadAnswer } from '../api'
import type { CalledRun, RunWait } from '../types'
import {
  NO_NOTE,
  NOTE_TOO_LONG,
  WAIT,
  answerProblem,
  chipWords,
  closedWords,
  countLabel,
  earlierRounds,
  lateListWords,
  latestWait,
  listLine,
  noted,
  noteNotKept,
  nothingYetWords,
  nowWaitingWords,
  refusalOf,
  roundWords,
  stopNoteNotKept,
  stopProblem,
  stoppedLine,
  waitOfStep,
  waitedMs,
} from './waits'

function wait(change: Partial<RunWait> = {}): RunWait {
  return {
    id: 7,
    node_id: 'review',
    kind: 'person',
    round: 2,
    rounds: 3,
    question: 'Publish this?',
    shown: 'A draft.',
    due_at: '2026-12-13T14:20:00Z',
    answer: null,
    note: null,
    answered_by: null,
    answered_at: null,
    resumed_at: null,
    step: 6,
    waiting_since: '2026-12-10T07:00:41Z',
    run: null,
    ...change,
  }
}

/** The run that a node asked for, still played. */
const called: CalledRun = { id: 5411, stored: true, flow: { slug: 'order-checker', name: 'Order checker' }, version: 4, status: 'running', failure: null, duration_ms: null, cost_usd: null, wait: null }

/** A wait for that run. Its `due_at` is the moment the wait began, which nobody waits for. */
const forRun = (change: Partial<RunWait> = {}): RunWait => wait({ node_id: 'check', kind: 'run', round: 1, rounds: null, question: null, shown: null, step: 2, run: called, ...change })

describe('a wait for a run that the node called', () => {
  // Fails without: the kind `run` in each of the page's lines, which say a person's words of any kind but a time's.
  it('is said by the run it waits for, with no round and no day', () => {
    expect(nowWaitingWords(forRun(), { sequence: 2, node_id: 'check' })).toBe('Now waiting: step 2, check, for run 5411.')
    expect(nothingYetWords(forRun())).toBe('Nothing yet: it waits for run 5411.')
    expect(chipWords(forRun())).toBe('waiting for a run')
    expect(listLine({ kind: 'run', round: 1, rounds: null, due_at: '2026-12-13T12:10:00Z', late_minutes: null, run: called })).toBe('for run 5411')
  })

  // Fails without: the words for a wait whose run the answer does not name.
  it('is said without a number where the run is not known', () => {
    expect(nothingYetWords(forRun({ run: null }))).toBe('Nothing yet: it waits for a run.')
  })

  // Fails without: the answer `ended` in closedWords(), and roundWords() null for the kind.
  it('ends when the called run ended, and is listed so among the earlier rounds', () => {
    expect(earlierRounds([forRun({ answer: 'ended', answered_at: '2026-12-13T12:31:00Z' })], null)).toEqual([{ said: 'The called run ended, 13 Dec 12:31', note: null }])
  })
})

describe('the question before a stop', () => {
  // Fails without: each of the two questions.
  it.each([
    [true, 'Stop run 829? It ends as failed. You can let it go on later.'],
    [false, 'Stop run 829? It ends as failed and cannot go on.'],
  ])('says, where a going on is kept: %s, %s', (goOn, question) => {
    expect(WAIT.stopAsk(829, goOn)).toBe(question)
  })
})

describe('nothingYetWords', () => {
  // Fails without: the words of a person's and of a time's wait beside those of a run's.
  it('says what a step without an output waits for', () => {
    expect(nothingYetWords(wait())).toBe('Nothing yet: it waits for an answer.')
    expect(nothingYetWords(wait({ kind: 'time' }))).toBe('Nothing yet: it waits until 13 Dec, 14:20.')
  })
})

describe('the sentences of a refused answer', () => {
  // Fails without: the page would say another sentence than the server's.
  it('keep the server\'s own words for a no without a note and a note too long', () => {
    expect(NO_NOTE).toBe('A no needs a note that says what should change.')
    expect(NOTE_TOO_LONG).toBe('The note is too long: 2000 characters at most.')
  })
})

describe('answerProblem and stopProblem', () => {
  // Fails without: a no with a blank note would be sent and refused.
  it('refuses a no whose note is blank once trimmed as PHP trims', () => {
    expect(answerProblem(false, '')).toBe(NO_NOTE)
    expect(answerProblem(false, ' \n\t')).toBe(NO_NOTE)
    expect(answerProblem(false, ' ')).toBeNull()
    expect(answerProblem(true, '')).toBeNull()
  })

  // Fails without: a note over 2000 characters would be sent, or one of 2000 with a newline refused.
  it('counts a note trimmed, in characters as the server counts them', () => {
    expect(answerProblem(true, '😀'.repeat(2000))).toBeNull()
    expect(answerProblem(true, `${'a'.repeat(2000)}\n`)).toBeNull()
    expect(answerProblem(true, 'a'.repeat(2001))).toBe(NOTE_TOO_LONG)
    expect(stopProblem('')).toBeNull()
    expect(stopProblem('a'.repeat(2001))).toBe(NOTE_TOO_LONG)
  })

  // Fails without: a blank note would be sent as a note.
  it('sends a note only when it is not blank', () => {
    expect(noted(' ')).toEqual({})
    expect(noted('Fine.')).toEqual({ note: 'Fine.' })
  })
})

describe('roundWords', () => {
  // Fails without: the box has no round to say.
  it('says the round of the most a person meets, and none for a time', () => {
    expect(roundWords(wait())).toBe('Round 2 of 4')
    expect(roundWords(wait({ rounds: null }))).toBe('Round 2')
    expect(roundWords(wait({ kind: 'time' }))).toBeNull()
  })
})

describe('closedWords', () => {
  const by = { answered_by: 'gediminas', answered_at: '2026-12-11T09:12:00Z' }

  // Fails without: a closed wait cannot be told in words.
  it('says each way a wait closed', () => {
    expect(closedWords(wait({ answer: 'yes', ...by }))).toBe('Answered yes by gediminas, 11 Dec 09:12')
    expect(closedWords(wait({ answer: 'no', ...by }))).toBe('Answered no by gediminas, 11 Dec 09:12')
    expect(closedWords(wait({ answer: 'none' }))).toBe('No answer by 13 Dec, 14:20')
    expect(closedWords(wait({ kind: 'time', answer: 'passed' }))).toBe('Waited until 13 Dec, 14:20')
    expect(closedWords(wait({ answer: 'stopped', ...by }))).toBe('Stopped by gediminas, 11 Dec 09:12')
    expect(closedWords(wait())).toBe('')
  })
})

describe('earlierRounds and stoppedLine', () => {
  const noted1 = wait({ id: 5, round: 1, answer: 'no', note: 'Shorter, and lead with what changed.', answered_by: 'gediminas', answered_at: '2026-12-10T14:19:00Z' })
  const open = wait({ id: 7, round: 2 })

  // Fails without: the rounds before the open one cannot be listed.
  it('lists the closed waits but the shown one, with their notes', () => {
    expect(earlierRounds([noted1, open], open)).toEqual([{ said: 'Round 1 · Answered no by gediminas, 10 Dec 14:19', note: 'Shorter, and lead with what changed.' }])
  })

  // Fails without: a delay's line would say a round, and two nodes' rounds would read as one count.
  it('names the node when the waits are of more than one, and gives a delay no round', () => {
    const review = (id: number, round: number) => wait({ id, round, answer: 'no', note: 'Again.', answered_by: 'ada', answered_at: '2026-12-10T14:19:00Z' })
    const delay = wait({ id: 9, node_id: 'pause', kind: 'time', round: 1, rounds: null, answer: 'passed' })

    expect(earlierRounds([review(1, 1), delay, review(3, 1)].map((one, index) => (index === 2 ? { ...one, node_id: 'second' } : one)), null).map((line) => line.said)).toEqual([
      'review · Round 1 · Answered no by ada, 10 Dec 14:19',
      'pause · Waited until 13 Dec, 14:20',
      'second · Round 1 · Answered no by ada, 10 Dec 14:19',
    ])
    expect(earlierRounds([delay], null)[0]?.said).toBe('Waited until 13 Dec, 14:20')
  })

  // Fails without: the item each wait of a loop stood in, by which two rounds alike are told apart.
  it('opens a line with the item of the loop the wait stood in', () => {
    const inItem = (number: number) => ({ ...noted1, id: number, item: { loop: 'each_item', number, of: 5 } })

    expect(earlierRounds([inItem(1), inItem(2), noted1], null).map((line) => line.said)).toEqual([
      'Item 1 of 5 · Round 1 · Answered no by gediminas, 10 Dec 14:19',
      'Item 2 of 5 · Round 1 · Answered no by gediminas, 10 Dec 14:19',
      'Round 1 · Answered no by gediminas, 10 Dec 14:19',
    ])
  })

  // Fails without: a stopped wait would be told twice, in the list and in the run's band.
  it('leaves out a wait that was stopped, which stoppedLine tells', () => {
    const stopped = wait({ id: 8, round: 3, answer: 'stopped', note: 'Enough.', answered_by: 'gediminas', answered_at: '2026-12-11T09:12:00Z' })

    expect(earlierRounds([noted1, stopped], null)).toHaveLength(1)
    expect(stoppedLine([noted1, stopped])).toEqual({ said: 'Stopped by gediminas, 11 Dec 09:12', note: 'Enough.' })
    expect(stoppedLine([noted1])).toBeNull()
  })

  // Fails without: when a run was stopped whose wait keeps the answer it was given.
  it('says when the run ended if no wait holds the stop', () => {
    expect(stoppedLine([noted1], '2026-12-11T09:13:00Z')).toEqual({ said: 'Stopped 11 Dec 09:13', note: null })
    expect(stoppedLine([wait({ answer: 'stopped', answered_by: 'ada', answered_at: '2026-12-11T09:12:00Z' })], '2026-12-11T09:13:00Z')?.said).toBe('Stopped by ada, 11 Dec 09:12')
  })

  // Fails without: a run stopped, sent on, answered and stopped again is told by its first stop.
  it('looks only at the last wait for the stop', () => {
    const first = wait({ id: 5, answer: 'stopped', note: 'Enough.', answered_by: 'ada', answered_at: '2026-12-10T09:12:00Z' })
    const answered = wait({ id: 7, answer: 'yes', answered_by: 'ada', answered_at: '2026-12-11T09:12:00Z' })

    expect(stoppedLine([first, answered], '2026-12-11T09:13:00Z')).toEqual({ said: 'Stopped 11 Dec 09:13', note: null })
  })
})

describe('what a wait says of its step', () => {
  // Fails without: the step's wait cannot be found or timed.
  it('finds a wait by its step and says how long it waited', () => {
    expect(waitOfStep([wait()], 6)?.id).toBe(7)
    expect(waitOfStep([wait()], 5)).toBeNull()
    expect(waitedMs(wait({ answered_at: '2026-12-10T14:19:41Z' }))).toBe(26_340_000)
    expect(WAIT.soFar('41 s')).toBe('41 s so far')
    expect(WAIT.waited(26_340_000)).toBe('waited 7 h 19 min')
    expect(waitedMs(wait({ answered_at: '2026-12-10T14:19:41Z', waiting_since: null }))).toBeNull()
  })

  // Fails without: the page has no line for what the run waits on now.
  it('says what the run waits for now, and the map\'s chip', () => {
    expect(nowWaitingWords(wait(), { sequence: 6, node_id: 'review' })).toBe('Now waiting: step 6, review, for a person.')
    expect(nowWaitingWords(wait({ kind: 'time', node_id: 'wait', step: 3 }), { sequence: 3, node_id: 'wait' })).toBe('Now waiting: step 3, wait, until 13 Dec, 14:20.')
    expect(chipWords(wait())).toBe('waiting for a person')
    expect(chipWords(wait({ kind: 'time' }))).toBe('waiting for a time')
  })
})

describe('the list\'s words', () => {
  // Fails without: the list's grey line under Waiting has no words.
  it('says a listed waiting run in one line', () => {
    expect(listLine({ kind: 'person', round: 2, rounds: 3, due_at: '2026-12-13T14:20:00Z', late_minutes: null, run: null })).toBe('for a person · round 2 of 4 · until 13 Dec, 14:20')
    expect(listLine({ kind: 'time', round: 1, rounds: null, due_at: '2026-12-12T08:00:00Z', late_minutes: null, run: null })).toBe('until 12 Dec, 08:00')
    expect(listLine({ kind: 'person', round: 2, rounds: null, due_at: null, late_minutes: null, run: null })).toBe('for a person · round 2')
    expect(lateListWords(7)).toBe('late: should have gone on 7 minutes ago')
    expect(lateListWords(1)).toBe('late: should have gone on 1 minute ago')
  })

  // Fails without: a screen reader would hear a bare number.
  it('says the head\'s count for a screen reader', () => {
    expect(countLabel(2)).toBe('2 runs wait for a person')
    expect(countLabel(1)).toBe('1 run waits for a person')
  })
})

describe('latestWait', () => {
  // Fails without: a run that has ended would show a box.
  it('is the last wait while the run waits, and none otherwise', () => {
    const [a, b] = [wait({ id: 1 }), wait({ id: 2 })]

    expect(latestWait({ status: 'done', waits: [a] })).toBeNull()
    expect(latestWait({ status: 'waiting', waits: [a, b] })).toBe(b)
    expect(latestWait({ status: 'waiting' })).toBeNull()
  })
})

describe('noteNotKept', () => {
  // Fails without: the words for a note the server dropped, which name whose answer was first.
  it('says whose answer was first when the note sent is not the one stored', () => {
    const stored = wait({ answer: 'no', note: 'Shorter.', answered_by: 'bob@example.com' })

    expect(noteNotKept('Longer.', stored)).toEqual({ sentence: 'The wait was already answered no by bob@example.com. Your note was not kept.', readAgain: true, kept: false })
    expect(noteNotKept('\tShorter. ', stored)).toBeNull()
    expect(noteNotKept(' ', stored)).toBeNull()
    expect(noteNotKept('Longer.', undefined)).toBeNull()
  })
})

describe('stopNoteNotKept', () => {
  // Fails without: the words for a stop's note the server dropped, which say what closed the wait and that the run was stopped.
  it.each<[string, Partial<RunWait>, string]>([
    ['a yes', { answer: 'yes', answered_by: 'bob@example.com' }, 'The wait was already answered yes by bob@example.com.'],
    ['a no with the very same note', { answer: 'no', answered_by: null, note: 'Not this week.' }, 'The wait was already answered no.'],
    ['the limit', { answer: 'none' }, 'The wait had already ended with no answer.'],
    ['its time', { kind: 'time', answer: 'passed' }, 'The wait had already ended: its time had come.'],
    ['the end of the called run', { kind: 'run', answer: 'ended' }, 'The wait had already ended: the called run had ended.'],
  ])('says that the run was stopped all the same when %s closed the wait first', (_, closed, first) => {
    expect(stopNoteNotKept('Not this week.', wait(closed))).toEqual({ sentence: `${first} The run was stopped all the same. Your note was not kept.`, readAgain: true, kept: false })
  })

  // Fails without: a stop whose note was kept, or that had none, said as any other.
  it('says nothing when the stop closed the wait, when no note was sent, and of a wait not read', () => {
    expect(stopNoteNotKept('Not this week.', wait({ answer: 'stopped', note: 'Not this week.' }))).toBeNull()
    expect(stopNoteNotKept(' ', wait({ answer: 'yes' }))).toBeNull()
    expect(stopNoteNotKept('Not this week.', undefined)).toBeNull()
  })
})

describe('refusalOf', () => {
  // Fails without: a 422's sentence would be replaced by a general one.
  it('says a 422\'s sentence and does not read again', () => {
    expect(refusalOf(new ApiError(422, NO_NOTE, { message: NO_NOTE }), 'answer')).toEqual({ sentence: NO_NOTE, readAgain: false, kept: false })
  })

  // Fails without: a stale press would not show the answer that was kept.
  it('says a 409\'s message, reads again, and tells whether an answer was kept', () => {
    const said = 'The wait was already answered yes by gediminas at 11 Dec 09:12.'

    expect(refusalOf(new ApiError(409, null, { message: said, answer: 'yes', by: 'gediminas', at: '2026-12-11T09:12:00Z' }), 'answer')).toEqual({ sentence: said, readAgain: true, kept: true })
    expect(refusalOf(new ApiError(409, null, { message: 'The run was stopped by ada.', answer: 'stopped' }), 'answer').kept).toBe(false)
    expect(refusalOf(new ApiError(409, null, { message: 'Only a run that waits can be stopped.' }), 'stop')).toEqual({
      sentence: 'Only a run that waits can be stopped.',
      readAgain: true,
      kept: false,
    })
  })

  // Fails without: a reader whose ability was taken away would see a general failure.
  it('says a 403 and a 404 in the page\'s words and reads again', () => {
    expect(refusalOf(new ApiError(403), 'answer')).toEqual({ sentence: WAIT.forbidden, readAgain: true, kept: false })
    expect(refusalOf(new ApiError(404), 'answer')).toEqual({ sentence: WAIT.gone, readAgain: true, kept: false })
  })

  // Fails without: an ended session would read as a failure to send.
  it('says an ended session in the house\'s words, for an answer and for a stop', () => {
    expect(refusalOf(new ApiError(401), 'answer').sentence).toBe('Your session has ended: reload the page to answer.')
    expect(refusalOf(new ApiError(419), 'stop')).toEqual({ sentence: 'Your session has ended: reload the page to stop the run.', readAgain: false, kept: false })
  })

  // Fails without: an answer that may have been taken would be said not to have been sent.
  it('says that no answer came when none was read, and reads the run again', () => {
    const none = refusalOf(new TypeError('Failed to fetch'), 'answer')

    expect(none).toEqual({ sentence: 'No answer came: the answer may have been taken. This page reads it again.', readAgain: true, kept: false })
    expect(refusalOf(new UnreadAnswer(200), 'stop').sentence).toBe('No answer came: the run may have been stopped. This page reads it again.')
  })

  // Fails without: an answer kept before the server failed would be said not to have been sent.
  it('says of a fault of the server that the answer may have been taken, and reads the run again', () => {
    expect(refusalOf(new ApiError(500), 'answer')).toEqual({ sentence: WAIT.noAnswer('answer'), readAgain: true, kept: false })
    expect(refusalOf(new ApiError(502), 'stop')).toEqual({ sentence: WAIT.noAnswer('stop'), readAgain: true, kept: false })
    expect(refusalOf(new ApiError(503, null, { message: 'Service Unavailable' }), 'answer')).toEqual({ sentence: WAIT.noAnswer('answer'), readAgain: true, kept: false })
  })

  // Fails without: a press the server turned away would be said to have been taken, or read again for nothing.
  it('says that any other refusal was not sent, and does not read again', () => {
    expect(refusalOf(new ApiError(429), 'answer')).toEqual({ sentence: WAIT.notSent, readAgain: false, kept: false })
    expect(refusalOf(new ApiError(413, null, { message: 'Too large.' }), 'stop')).toEqual({ sentence: WAIT.stopNotSent, readAgain: false, kept: false })
    expect(refusalOf(new ApiError(422), 'answer')).toEqual({ sentence: WAIT.notSent, readAgain: false, kept: false })
    expect(refusalOf(new ApiError(422, null, { message: 'No.' }), 'answer').sentence).toBe('No.')
    // A 409 that says nothing still means that the run moved on.
    expect(refusalOf(new ApiError(409), 'stop')).toEqual({ sentence: WAIT.stopNotSent, readAgain: true, kept: false })
  })
})
