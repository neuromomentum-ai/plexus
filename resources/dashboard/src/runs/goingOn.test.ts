import { describe, expect, it } from 'vitest'
import { type LinePart, wordsOf } from '../lineParts'
import type { RunDetail, RunSummary } from '../types'
import { barOff, datesLine, goesOnWords, type GoOn, type GoOnDetail, type GoOnNext, noticeWords, pressFailure, question, reasonParts, sendable, type Sent, sentAs } from './goingOn'

const offer = (over: Partial<GoOnDetail> = {}): GoOnDetail => ({
  can: true, stopped: false, place: 'step', failed_step: true, reason: null, sentence: null, step: 'summarize', not_again: [], next: null, ...over,
})

const run = (go_on: GoOnDetail, number = 7): RunDetail => ({ version: { number }, go_on }) as RunDetail

const waitsFor = (over: Partial<GoOnNext>): RunDetail =>
  run(offer({ stopped: true, place: 'wait', step: 'approve_post', next: { kind: 'person', due_at: null, passed: false, run: null, goes_on: false, own: false, ...over } }), 10)

const codes = (parts: LinePart[]): string[] => parts.flatMap((part) => (typeof part !== 'string' && 'code' in part ? [part.code] : []))

describe('what going on will do', () => {
  // Fails without: each arm of the sentence, by where the run goes on from and what is not played again.
  it.each<[string, Partial<GoOnDetail>, string, string[]]>([
    ['from a step', {}, 'Go on plays this run on from the step summarize, with version 7.', ['summarize']],
    ['with one step not played again', { not_again: ['notify_editor'] }, 'Go on plays this run on from the step summarize, with version 7. The step notify_editor is not played again.', ['summarize', 'notify_editor']],
    ['with two', { not_again: ['notify_editor', 'archive'] }, 'Go on plays this run on from the step summarize, with version 7. The steps notify_editor and archive are not played again.', ['summarize', 'notify_editor', 'archive']],
    ['with three', { not_again: ['a', 'b', 'c'] }, 'Go on plays this run on from the step summarize, with version 7. The steps a, b and c are not played again.', ['summarize', 'a', 'b', 'c']],
    ['from its start', { place: 'start', step: null }, 'Go on plays this run from its start, with version 7.', []],
  ])('says it %s, the ids as ids', (_, over, sentence, ids) => {
    const parts = goesOnWords(run(offer(over)))

    expect(wordsOf(parts)).toBe(sentence)
    expect(codes(parts)).toEqual(ids)
  })

  // Fails without: the item after the step, and how many items stay, before the steps that are not played again.
  it.each<[number, string]>([
    [1, ''],
    [2, ' The 1 item already done stays.'],
    [7, ' The 6 items already done stay.'],
  ])('says it from a step at item %i', (number, done) => {
    const item = { loop: 'each_item', number, of: 12 }

    expect(wordsOf(goesOnWords(run(offer({ item, not_again: ['archive'] }))))).toBe(
      `Go on plays this run on from the step summarize at item ${number} of 12, with version 7.${done} The step archive is not played again.`,
    )
  })

  // Fails without: the item in the line of a stopped run, which says nothing of the items done.
  it('says the item a stopped run waited in', () => {
    const { go_on } = waitsFor({})

    expect(wordsOf(goesOnWords(run({ ...go_on!, item: { loop: 'each_item', number: 3, of: 12 } }, 10)))).toBe(
      'Go on puts this run back to wait at the step approve_post at item 3 of 12, with version 10. The approval is asked again. The steps already done are not played again.',
    )
  })

  // Fails without: each middle sentence of a stopped wait, and none for a type of the application's own.
  it.each<[string, Partial<GoOnNext>, string]>([
    ['a person', {}, ' The approval is asked again.'],
    ['a time to come', { kind: 'time', due_at: '2026-12-16T09:00:00Z' }, ' It waits until 16 Dec 09:00.'],
    ['a time passed', { kind: 'time', due_at: '2026-12-16T09:00:00Z', passed: true }, ' Its time has passed, so it goes on at once.'],
    ['a run that goes on', { kind: 'run', run: 831, goes_on: true }, ' Run 831, which it waited for, goes on too.'],
    ['a run that ended', { kind: 'run', run: 831 }, ' Run 831, which it waited for, has ended, so it goes on at once.'],
    ["the application's own", { own: true }, ''],
  ])('says of a stopped run that waited for %s', (_, next, middle) => {
    expect(wordsOf(goesOnWords(waitsFor(next)))).toBe(
      `Go on puts this run back to wait at the step approve_post, with version 10.${middle} The steps already done are not played again.`,
    )
  })

  // Fails without: the server's reason drawn with the step's id in the mono face, also where the id is a word of the sentence.
  it.each(['give_up', 'step'])('says why it cannot go on, the step %s as an id', (step) => {
    const sentence = `No step failed in this run: the step ${step} ended it. It cannot go on.`
    const parts = reasonParts(run(offer({ can: false, sentence, step })))

    expect(wordsOf(parts)).toBe(sentence)
    expect(codes(parts)).toEqual([step])
    expect(parts[0]).toBe('No step failed in this run: the step ')
  })
})

describe('when a run went on', () => {
  const halt = (failure: string, halted: number, went: number) => ({ failure, halted_at: `2026-12-13T${halted}:31:00Z`, went_on_at: `2026-12-13T${went}:05:00Z`, after_step: 3 })
  const ended = (status: string, failure: string | null) =>
    ({ status, failure, expired: false, finished_at: '2026-12-13T16:06:00Z', halts: [halt('provider', 12, 14), halt('stopped', 14, 15)] }) as RunDetail
  const both = 'Failed 13 Dec 12:31. Went on 13 Dec 14:05. Stopped 13 Dec 14:31. Went on 13 Dec 15:05.'

  // Fails without: each going on in its order with its word, and the ending once the run has one.
  it.each<[string, RunDetail, string]>([
    ['done', ended('done', null), `${both} Done 13 Dec 16:06.`],
    ['failed again', ended('failed', 'provider'), `${both} Failed 13 Dec 16:06.`],
    ['stopped again', ended('failed', 'stopped'), `${both} Stopped 13 Dec 16:06.`],
    ['still going', ended('running', null), both],
    ['never sent on', { status: 'done', halts: [] } as unknown as RunDetail, ''],
  ])('says it of a run %s', (_, read, line) => {
    expect(datesLine(read)).toBe(line)
  })

  // Fails without: an ending that had expired and was sent on reads Failed, though the run read Expired then.
  it('says Expired of an earlier ending that had expired', () => {
    const read = { ...ended('done', null), halts: [halt('expired', 12, 14)] } as RunDetail

    expect(datesLine(read)).toBe('Expired 13 Dec 12:31. Went on 13 Dec 14:05. Done 13 Dec 16:06.')
  })

  // Fails without: an expired run that went on ends with nothing, whether it was closed or still reads as queued.
  it.each<[string, Partial<RunDetail>, string]>([
    ['closed as expired', { status: 'failed', failure: 'expired' }, `${both} Expired 13 Dec 16:06.`],
    ['still stored as queued', { status: 'queued', finished_at: null, expires_at: '2026-12-13T16:21:00Z' }, `${both} Expired 13 Dec 16:21.`],
    ['with no time of either', { status: 'queued', finished_at: null, expires_at: null }, both],
  ])('says when an expired run expired, %s', (_, over, line) => {
    expect(datesLine({ ...ended('queued', null), ...over, expired: true })).toBe(line)
  })
})

describe('a press that was refused or got no answer', () => {
  const failed = 'The run could not be sent on.'
  const lost = 'No answer came: the run may have gone on. Reload the page to see it.'
  const ended = 'Your session has ended: reload the page to let the run go on.'
  const host = { message: 'The host says no.' }

  // Fails without: each arm: the package's own words by their `reason`, the session, the run that is gone, no answer, and the rest.
  it.each<[number, unknown, string, boolean]>([
    [500, { ...host, reason: 'fault' }, host.message, false],
    [503, { ...host, reason: 'queue' }, host.message, false],
    [401, null, ended, false],
    [419, host, ended, false],
    [404, host, 'This run is no longer stored.', false],
    [0, null, lost, true],
    [500, host, lost, true],
    [502, host, lost, true],
    [503, host, lost, true],
    [403, host, failed, false],
    [409, host, failed, false],
    [422, host, failed, false],
  ])('says of %i with %o', (status, body, alert, gotNone) => {
    expect(pressFailure(status, body)).toEqual({ alert, lost: gotNone })
  })
})

const row = (over: Partial<GoOn> & { sentence?: string } = {}, id = 812): RunSummary =>
  ({ id, go_on: { can: true, stopped: false, place: 'step', failed_step: true, reason: null, ...over } }) as RunSummary
const off = (reason: string, sentence?: string) => row({ can: false, reason, sentence })

describe('the question about the chosen runs', () => {
  const failedStep = 'Each run plays on from the step that failed, with the version it started with.'
  const anyEnding = 'Each run goes on from where it ended, with the version it started with.'
  const fromStart = ' A run that never began is played from its start.'
  const back = ' A stopped run goes back to wait.'
  const neverBegan = row({ place: 'start', failed_step: false })
  const stopped = row({ stopped: true, place: 'wait', failed_step: false })

  // Fails without: the heading and the button by how many can go on, of one and of several, of all and of some.
  it.each<[RunSummary[], string, string]>([
    [[row(), row(), row()], 'Go on with 3 runs?', 'Go on with 3 runs'],
    [[row()], 'Go on with 1 run?', 'Go on with 1 run'],
    [[row(), row(), row(), off('limit'), off('kept_none')], 'Go on with 3 of 5 runs?', 'Go on with 3 runs'],
    [[row(), off('limit')], 'Go on with 1 of 2 runs?', 'Go on with 1 run'],
  ])('asks with the count of %#', (chosen, heading, button) => {
    expect(question(chosen)).toMatchObject({ heading, button, keep: 'Cancel', tone: 'primary' })
  })

  // Fails without: each sentence of what the runs will do, by the kinds among those that can go on.
  it.each<[string, RunSummary[], string]>([
    ['failed in a step', [row(), row(), off('limit')], `${failedStep} 1 of the chosen runs cannot go on: 1 reached the limit of steps.`],
    ['ended otherwise', [row(), row({ failed_step: false })], anyEnding],
    ['one that never began', [row(), neverBegan], anyEnding + fromStart],
    ['a stopped one', [row(), stopped], anyEnding + back],
    ['both', [neverBegan, stopped], anyEnding + fromStart + back],
  ])('says what will happen to runs: %s', (_, chosen, text) => {
    expect(question(chosen).text).toBe(text)
  })

  // Fails without: each clause of the count, in one and in several, and the order they stand in.
  it.each<[string, string, string]>([
    ['limit', '1 reached the limit of steps', '2 reached the limit of steps'],
    ['kept_none', '1 failed before Plexus kept the state of a failed run', '2 failed before Plexus kept the state of a failed run'],
    ['kept_none_stopped', '1 was stopped before Plexus kept the state of a stopped run', '2 were stopped before Plexus kept the state of a stopped run'],
    ['broke_off', '1 broke off in the middle of a step', '2 broke off in the middle of a step'],
    ['ended', '1 was ended by a step of the flow', '2 were ended by a step of the flow'],
    ['evaluation', '1 was played by an evaluation', '2 were played by an evaluation'],
    ['taken', '1 was started by a run that already took its failure', '2 were started by a run that already took its failure'],
    ['conversation', '1 is a turn of a conversation that has later turns', '2 are turns of a conversation that has later turns'],
  ])('counts the reason %s', (reason, one, two) => {
    expect(barOff([off(reason)])).toBe(`None of the chosen runs can go on: ${one}.`)
    expect(barOff([off(reason), off(reason)])).toBe(`None of the chosen runs can go on: ${two}.`)
  })

  // Fails without: the clauses in their own order, whatever order the rows were chosen in.
  it('says several reasons in one order', () => {
    expect(barOff([off('broke_off'), off('limit')])).toBe('None of the chosen runs can go on: 1 reached the limit of steps, 1 broke off in the middle of a step.')
  })

  // Fails without: the bar on while one can go on, and the host's or the queue's reason in place of the count.
  it.each<[string, RunSummary[], string | null]>([
    ['one can', [row(), off('limit')], null],
    ['the queue stands in the way', [off('queue', 'No queue.'), off('limit')], 'No queue.'],
    ['the host does', [row(), off('host', 'The host says no.')], 'The host says no.'],
  ])('has the bar off or on where %s', (_, chosen, why) => {
    expect(barOff(chosen)).toBe(why)
  })
})

describe('the order the chosen runs are sent in', () => {
  // Fails without: a called run posted after its caller, which took it on, is answered that another press was first.
  it('sends the failed ones oldest first, then the stopped ones newest first', () => {
    const failed = (id: number) => row({}, id)
    const stopped = (id: number) => row({ stopped: true }, id)

    expect(sendable([failed(5), stopped(3), row({ can: false }, 2), stopped(9), failed(1)]).map((run) => run.id)).toEqual([1, 5, 9, 3])
  })
})

describe('what the posting of several runs came to', () => {
  const rest = { kind: 'not', why: "the provider's rest" } as const
  const on = { kind: 'on' } as const

  // Fails without: each row of the table of answers.
  it.each<[number, unknown, Sent]>([
    [200, {}, on],
    [503, { reason: 'resting', message: 'Resting.' }, rest],
    [429, { reason: 'rate' }, { kind: 'not', why: 'a limit of runs' }],
    [409, { reason: 'already', message: 'x' }, { kind: 'not', why: 'another press was first' }],
    [409, { reason: 'limit', message: 'x' }, { kind: 'not', why: 'it can no longer go on' }],
    [409, { message: 'x' }, { kind: 'not', why: 'it could not be sent on' }],
    [404, { message: 'Not found.' }, { kind: 'not', why: 'it is no longer stored' }],
    [0, null, { kind: 'lost' }],
    [502, { message: 'Bad gateway' }, { kind: 'lost' }],
    [503, { message: 'No queue.', reason: 'queue' }, { kind: 'not', why: 'it could not be sent on' }],
    [500, { message: 'x', reason: 'fault' }, { kind: 'not', why: 'it could not be sent on' }],
    [403, { message: 'x' }, { kind: 'not', why: 'it could not be sent on' }],
    [401, null, { kind: 'ended' }],
    [419, null, { kind: 'ended' }],
  ])('reads %i with %o', (status, body, sent) => {
    expect(sentAs(status, body)).toEqual(sent)
  })

  const ended = 'Your session has ended: reload the page to let the runs go on.'
  const budget = { kind: 'not', why: 'its budget was spent' } as const
  const lost = { kind: 'lost' } as const

  // Fails without: each form of the notice.
  it.each<[Sent[], string, boolean]>([
    [[on, on, on], '3 runs go on.', false],
    [[on], '1 run goes on.', false],
    [[on, on, rest], "2 runs go on. 1 did not start: the provider's rest.", false],
    [[on, on, rest, budget, rest], "2 runs go on. 3 did not start: 2 the provider's rest, 1 its budget was spent.", false],
    [[rest, rest], "No run went on. 2 did not start: the provider's rest.", false],
    [[on, lost], '1 run goes on. 1 got no answer.', false],
    [[lost, lost], '2 got no answer.', false],
    [[rest, lost], "1 did not start: the provider's rest. 1 got no answer.", false],
    [[on, { kind: 'ended' }], '1 run goes on.', true],
    [[{ kind: 'ended' }], '', true],
  ])('says %#', (sent, said, sessionEnded) => {
    expect(noticeWords(sent)).toEqual({ said, wentOn: sent.includes(on), ended: sessionEnded ? ended : null })
  })
})
