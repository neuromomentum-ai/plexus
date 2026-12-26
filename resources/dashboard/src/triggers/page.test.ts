import { describe, expect, it } from 'vitest'
import { askWords } from '../listener'
import { schedulerOf, triggerEventListenerOf, triggerFlowListenerOf, triggerListenerOf, triggerMailListenerOf, triggersFlowOf } from './fixture'
import { actionsOf, askOf, countsWords, dayWords, emptyWords, listensWords, menuName, NOT_MIGRATED, NOTE, NOTHING, openLabel, QUEUE_NEXT, readerWords, saidOf, TRIGGERS, underWords } from './page'
import { paid } from './testing'
import { wordsOf } from '../lineParts'

const gathering = { coalesce: { seconds: 30, subject: true } }

describe('the fixed words', () => {
  // Fails without: the caption, the columns' names, the empty last run and the empty day.
  it('are the table', () => {
    expect(TRIGGERS).toEqual({ caption: "Triggers of every flow, by the flow's name", flow: 'Flow', listens: 'Listens to', mode: 'Mode', last: 'Last run', day: 'In the last 24 hours', actions: 'Actions', noRun: 'No run yet', none: 'None', open: 'Open the flow' })
    expect(QUEUE_NEXT).toBe('A trigger that watches still records. Set a queue connection that a worker plays.')
    expect(NOTHING.strong).toBe("No flow starts at a record, an event, the end of a flow's run or a mail yet.")
    expect(NOTHING.how).toBe('Give a flow a version that starts at a record trigger, an event trigger, a flow trigger or a mail trigger on its canvas, and activate it. It appears here and only watches until someone turns it on.')
    expect(NOT_MIGRATED).toEqual({ strong: 'Triggers need tables that are not in this database yet.', before: 'Run ', code: 'php artisan migrate', after: ". Until then no record, no event, no flow's end and no mail starts a flow." })
  })
})

describe('listensWords', () => {
  // Fails without: the events joined after the source of a record.
  it('gives a record its source and its events', () => {
    const words = listensWords(triggerListenerOf({ events: ['created', 'updated', 'deleted'] }))

    expect(words).toMatchObject({ kind: 'Record', source: 'orders', events: ': created, updated, deleted', line: null })
  })

  // Fails without: nothing after the source of a record whose events are not known.
  it('leaves the colon out for a record with no events', () => {
    expect(listensWords(triggerListenerOf({ events: [] })).events).toBe('')
  })

  // Fails without: an event has no events of its own.
  it('gives an event its source alone', () => {
    expect(listensWords(triggerEventListenerOf())).toMatchObject({ kind: 'Event', source: 'order-paid', events: '', line: null })
  })

  // Fails without: a flow trigger's kind, and its endings after the flow's slug.
  it('gives a flow its slug, its endings and its conditions', () => {
    expect(listensWords(triggerFlowListenerOf({ when: [paid] }))).toEqual({ kind: 'Flow', source: 'order-follow-up', events: ': done, failed', line: '1 condition' })
  })

  // Fails without: the conditions' count, with its singular.
  it('counts the conditions', () => {
    expect(listensWords(triggerListenerOf({ when: [paid, paid] })).line).toBe('2 conditions')
    expect(listensWords(triggerListenerOf({ when: [paid] })).line).toBe('1 condition')
  })

  // Fails without: the window's words after "one run for", with the capital of the line.
  it('says the window alone with a capital', () => {
    expect(listensWords(triggerListenerOf(gathering)).line).toBe('One run for the events of one record within 30 seconds')
  })

  // Fails without: the middle dot between the conditions and the window.
  it('joins the conditions and the window', () => {
    expect(listensWords(triggerListenerOf({ ...gathering, when: [paid] })).line).toBe('1 condition · one run for the events of one record within 30 seconds')
  })

  // Fails without: `one subject` for an event and the singular of a second.
  it('says one subject and 1 second for an event', () => {
    expect(listensWords(triggerEventListenerOf({ coalesce: { seconds: 1, subject: true } })).line).toBe('One run for the events of one subject within 1 second')
  })

  // Fails without: no window's words for an event that gives no subject.
  it('leaves the window out for an event that gives no subject', () => {
    expect(listensWords(triggerEventListenerOf({ coalesce: { seconds: 30, subject: false }, when: [paid] })).line).toBe('1 condition')
    expect(listensWords(triggerEventListenerOf({ coalesce: { seconds: 30, subject: false } })).line).toBeNull()
  })
})

describe('underWords', () => {
  // Fails without: the thousands separator and the plural of the count.
  it('counts what a watching trigger would have started', () => {
    expect(underWords(triggerListenerOf({ watched: 4012 }))).toEqual({ before: '', strong: '4,012 runs', words: ' would have started', since: 'since 9 Dec 2026, 14:20 UTC' })
    expect(underWords(triggerListenerOf({ watched: 1 }))?.strong).toBe('1 run')
  })

  // Fails without: the upper bound for a trigger that gathers.
  it('says at most where the trigger gathers', () => {
    expect(underWords(triggerListenerOf({ ...gathering, watched: 12 }))).toEqual({ before: 'At most ', strong: '12 runs', words: ' would have started', since: 'since 9 Dec 2026, 14:20 UTC' })
  })

  // Fails without: the same for an event that gives a subject.
  it('says at most where an event gathers', () => {
    expect(underWords(triggerEventListenerOf({ ...gathering, watched: 3 }))).toMatchObject({ before: 'At most ', strong: '3 runs' })
  })

  // Fails without: an event that gives no subject gathers nothing, so its count is exact.
  it('says no at most for an event that gives no subject', () => {
    expect(underWords(triggerEventListenerOf({ coalesce: { seconds: 30, subject: false }, watched: 3 }))?.before).toBe('')
  })

  // Fails without: the words of a count of 0, kept for a null count too.
  it('says nothing yet for a count of 0', () => {
    const words = { before: '', strong: null, words: 'Nothing yet that it would have started', since: 'since 9 Dec 2026, 14:20 UTC' }

    expect(underWords(triggerListenerOf({ watched: 0 }))).toEqual(words)
    expect(underWords(triggerListenerOf({ watched: null }))).toEqual(words)
    expect(underWords(triggerListenerOf({ ...gathering, watched: 0 }))).toEqual(words)
  })

  // Fails without: no second line where no start of watching is known.
  it('has no second line without a start of watching', () => {
    expect(underWords(triggerListenerOf({ watched_since: null }))?.since).toBeNull()
  })

  // Fails without: nothing under a fixed trigger.
  it('says nothing of a fixed trigger', () => {
    expect(underWords(triggerListenerOf({ fixed: true, watched: null, watched_since: null }))).toBeNull()
    expect(underWords(triggerListenerOf({ fixed: true, mode: 'on', pending: 2 }))).toBeNull()
  })

  // Fails without: the runs that wait, with the singular, while on.
  it('says how many runs wait while the trigger is on', () => {
    expect(underWords(triggerListenerOf({ mode: 'on', pending: 2 }))).toEqual({ before: '', strong: null, words: '2 runs wait for their time.', since: null })
    expect(underWords(triggerListenerOf({ mode: 'on', pending: 1 }))?.words).toBe('1 run waits for its time.')
  })

  // Fails without: nothing for a trigger that is on with none waiting, or that is off.
  it('says nothing of one on with none waiting, nor of one off', () => {
    expect(underWords(triggerListenerOf({ mode: 'on', pending: 0 }))).toBeNull()
    expect(underWords(triggerListenerOf({ mode: 'off', pending: 3, watched: 9 }))).toBeNull()
  })
})

describe('dayWords', () => {
  // Fails without: the four readings of the day.
  it('reads the day four ways', () => {
    expect(dayWords({ started: 38, refused: 0 })).toBe('38 started')
    expect(dayWords({ started: 38, refused: 2 })).toBe('38 started, 2 refused')
    expect(dayWords({ started: 0, refused: 2 })).toBe('None started, 2 refused')
    expect(dayWords({ started: 0, refused: 0 })).toBeNull()
  })

  // Fails without: the thousands separator.
  it('separates thousands', () => {
    expect(dayWords({ started: 1234, refused: 1000 })).toBe('1,234 started, 1,000 refused')
  })
})

describe('actionsOf', () => {
  const flow = triggersFlowOf()
  const of = (mode: 'on' | 'off' | 'trial', over = {}) => triggersFlowOf({ listener: triggerListenerOf({ mode, ...over }) })

  // Fails without: the order, words, labels and filled button of a trigger that watches.
  it('gives a watching trigger Turn on, filled, and Turn off', () => {
    expect(actionsOf(of('trial'), true, null)).toEqual([
      { mode: 'on', word: 'Turn on', label: 'Turn on the trigger of Order follow-up', filled: true, asks: true },
      { mode: 'off', word: 'Turn off', label: 'Turn off the trigger of Order follow-up', filled: false, asks: false },
    ])
  })

  // Fails without: the buttons of a trigger that is on, none of which asks.
  it('gives a trigger that is on Watch only and Turn off', () => {
    expect(actionsOf(of('on'), true, null)).toEqual([
      { mode: 'trial', word: 'Watch only', label: 'Have the trigger of Order follow-up watch only', filled: false, asks: false },
      { mode: 'off', word: 'Turn off', label: 'Turn off the trigger of Order follow-up', filled: false, asks: false },
    ])
  })

  // Fails without: Turn on of a trigger that is off asks and is not filled.
  it('gives a trigger that is off Watch only and Turn on', () => {
    const actions = actionsOf(of('off'), true, null)

    expect(actions[0]?.word).toBe('Watch only')
    expect(actions[1]).toMatchObject({ mode: 'on', word: 'Turn on', filled: false, asks: true })
  })

  // Fails without: the queue's say over the filled Turn on.
  it('leaves Turn on unfilled while the queue cannot play', () => {
    expect(actionsOf(of('trial'), true, 'The queue is sync.')[0]).toMatchObject({ word: 'Turn on', filled: false })
  })

  // Fails without: none for one who may not set a trigger.
  it('gives none to one who may not', () => {
    expect(actionsOf(flow, false, null)).toEqual([])
  })

  // Fails without: the flow page's one button left out of a fixed row, which has "Open the flow" in its place.
  it('gives a fixed trigger none, whatever its mode', () => {
    expect(actionsOf(of('trial', { fixed: true }), true, null)).toEqual([])
    expect(actionsOf(of('off', { fixed: true }), true, null)).toEqual([])
  })
})

describe('the question and what is said', () => {
  // Fails without: this page's heading with the flow's name over askWords()'s body.
  it("is askWords() with this page's heading", () => {
    const flow = triggersFlowOf({ listener: triggerListenerOf({ watched: 7 }) })
    const now = new Date('2026-12-13T14:20:00+00:00')
    const own = askWords(flow.listener, null, now)

    expect(askOf(flow, null, now)).toEqual({ ...own, heading: 'Turn the trigger of Order follow-up on?' })
  })

  // Fails without: the queue's sentence handed on to the question.
  it("ends with the queue's sentence", () => {
    const flow = triggersFlowOf()
    const words = askOf(flow, 'The queue is sync.').text

    expect(JSON.stringify(words)).toContain('The queue is sync.')
  })

  // Fails without: the upper bound of one that gathers, and the scheduler's sentence where no queue's stands.
  it('says at most of one that gathers, and that nothing asks for its runs where the scheduler never ran', () => {
    const said = (over = {}) => JSON.stringify(askOf(triggersFlowOf({ listener: triggerListenerOf({ ...gathering, watched: 7, ...over }) }), null).text)

    expect(said()).toContain('it would have started at most 7 runs in')
    expect(said()).not.toContain('Nothing asks for these runs')
    expect(said({ scheduler: schedulerOf({ ran_at: null }) })).toContain('Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet.')
  })

  // Fails without: what watching would have started, left out of the question of a trigger that is off.
  it('says nothing of watching where the trigger is off', () => {
    expect(JSON.stringify(askOf(triggersFlowOf({ listener: triggerListenerOf({ mode: 'off' }) }), null).text)).not.toContain('While it watched')
  })

  // Fails without: the names of the menu and of the way to the flow.
  it('names the menu and the way to the flow', () => {
    expect(menuName('Order follow-up')).toBe('Actions for the trigger of Order follow-up')
    expect(openLabel('Order follow-up')).toBe('Open the flow Order follow-up')
  })

  // Fails without: the three sentences of what is said.
  it('says what a press did', () => {
    expect(saidOf('Paid thanks', 'on')).toBe('The trigger of Paid thanks is on.')
    expect(saidOf('Paid thanks', 'off')).toBe('The trigger of Paid thanks is off.')
    expect(saidOf('Paid thanks', 'trial')).toBe('The trigger of Paid thanks watches only.')
  })
})

describe('under the list', () => {
  const of = (...modes: ('on' | 'off' | 'trial')[]) => modes.map((mode) => triggersFlowOf({ listener: triggerListenerOf({ mode }) }))

  // Fails without: the counts by mode, in the order on, watching only, off.
  it('counts the triggers by mode', () => {
    expect(countsWords(of('on', 'on', 'trial', 'trial', 'off'))).toBe('5 triggers: 2 on, 2 watching only, 1 off.')
  })

  // Fails without: a part of 0 left out, and the singular.
  it('leaves a part of 0 out and says 1 trigger', () => {
    expect(countsWords(of('on'))).toBe('1 trigger: 1 on.')
    expect(countsWords(of('off', 'trial'))).toBe('2 triggers: 1 watching only, 1 off.')
  })

  // Fails without: the thousands separator in a part, as in the total.
  it('separates thousands in the parts too', () => {
    expect(countsWords(Array.from({ length: 1000 }, () => of('on')[0]!))).toBe('1,000 triggers: 1,000 on.')
  })

  // Fails without: no counts for no triggers.
  it('says no counts for none', () => {
    expect(countsWords([])).toBe('')
  })

  // Fails without: the note's words.
  it('has the note and the reader sentence', () => {
    expect(NOTE).toBe(
      "What a trigger listens to is part of a flow's version and is set on the flow's canvas. A new trigger only watches until someone turns it on. The last run and the counts are of the runs the trigger itself asked for; a run started by hand is not among them. A refusal is kept once for a reason and a minute.",
    )
    expect(readerWords()).toEqual({ before: "A trigger is turned on by someone who may set a flow's times, or with ", code: 'php artisan plexus:settings {flow} --trigger=on', after: '.' })
  })
})

describe('emptyWords', () => {
  // Fails without: a record's name alone.
  it('names one record', () => {
    expect(emptyWords({ records: ['orders'], events: [], mailboxes: [] })).toEqual({ parts: ['Your application registers the record ', { code: 'orders' }, '.'] })
  })

  // Fails without: the joining of several records and events.
  it('names records and events', () => {
    expect(emptyWords({ records: ['orders', 'products', 'invoices'], events: ['order-paid'], mailboxes: [] })).toEqual({
      parts: ['Your application registers the records ', { code: 'orders' }, ', ', { code: 'products' }, ' and ', { code: 'invoices' }, ' and the event ', { code: 'order-paid' }, '.'],
    })
  })

  // Fails without: a kind with none is left out, and two events are joined with "and".
  it('names events alone', () => {
    expect(emptyWords({ records: [], events: ['a', 'b'], mailboxes: [] })).toEqual({ parts: ['Your application registers the events ', { code: 'a' }, ' and ', { code: 'b' }, '.'] })
  })

  // Fails without: null where nothing is registered, and the two calls to name instead.
  it('is null where nothing is registered, and NOTHING says the calls', () => {
    expect(emptyWords({ records: [], events: [], mailboxes: [] })).toBeNull()
    expect(NOTHING.none).toEqual({ parts: ['Your application registers no record, no event and no mailbox. It names them in its code with ', { code: 'Plexus::record()' }, ', ', { code: 'Plexus::event()' }, ' and ', { code: 'Plexus::mailbox()' }, '; then a flow can start at one. A flow trigger needs none of them.'] })
  })
})

describe('a mail trigger on the page', () => {
  const mail = () => triggersFlowOf({ listener: triggerMailListenerOf() })

  // Fails without: the mail's word in KINDS.
  it('names the kind Mail', () => {
    expect(listensWords(triggerMailListenerOf())).toEqual({ kind: 'Mail', source: 'support', events: '', line: '1 condition' })
  })

  // Fails without: the mailboxes in emptyWords(), counted also where nothing else is registered.
  it('names the registered mailboxes last', () => {
    expect(emptyWords({ records: [], events: [], mailboxes: ['support'] })).toEqual({ parts: ['Your application registers the mailbox ', { code: 'support' }, '.'] })
    expect(emptyWords({ records: ['orders'], events: [], mailboxes: ['support', 'sales'] })).toEqual({
      parts: ['Your application registers the record ', { code: 'orders' }, ' and the mailboxes ', { code: 'support' }, ' and ', { code: 'sales' }, '.'],
    })
  })

  // Fails without: the commas in emptyWords().
  it('joins three kinds with commas and one and', () => {
    expect(emptyWords({ records: ['orders'], events: ['order-paid'], mailboxes: ['support'] })).toEqual({
      parts: ['Your application registers the record ', { code: 'orders' }, ', the event ', { code: 'order-paid' }, ' and the mailbox ', { code: 'support' }, '.'],
    })
  })

  // Fails without: the note of the list left out of a mail trigger's question.
  it("asks a mail trigger's turning on with no queue note", () => {
    const note = 'The queue is sync.'
    const said = (flow: ReturnType<typeof mail>) => wordsOf(askOf(flow, note).text as string[])

    expect(said(triggersFlowOf())).toContain(note)
    expect(said(mail())).not.toContain(note)
  })
})
