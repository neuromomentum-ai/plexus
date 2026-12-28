import { describe, expect, it } from 'vitest'
import { askWords, buttons, conditionParts, eventsWords, facts, firingFacts, firingFields, footWords, lead, mayNotWords, modeOutcome, modeWords, noteParts, pendingWords, pill, schedulerWords, windowWords } from './listener'
import { eventListenerOf, flowListenerOf, goneFlowListenerOf, listenerOf, mailListenerOf } from './listener/fixture'
import { wordsOf } from './lineParts'
import type { FlowListener, ListenerCondition } from './types'
import { NO_ANSWERS, SCHEDULE_NEVER_RAN, TRIGGER_UNANSWERED } from './testing'

const NOTE = { words: 'Version 4 listens to more than version 3 did: deleted was added. The trigger watches again until you turn it on.', names: ['deleted'] }

describe('the fixed words', () => {
  // Fails without: the tone and word of each mode in pill().
  it('give each mode its pill', () => {
    expect(pill('trial')).toEqual({ word: 'Watching only', tone: 'warn' })
    expect(pill('on')).toEqual({ word: 'On', tone: 'good' })
    expect(pill('off')).toEqual({ word: 'Off', tone: 'muted' })
  })

  // Fails without: the slug and `--trigger=on` in mayNotWords().
  it("names the command with the flow's slug for one who may not set it", () => {
    expect(mayNotWords('order-follow-up')).toEqual({
      before: "It is turned on by someone who may set this flow's times, or with ",
      code: 'php artisan plexus:settings order-follow-up --trigger=on',
      after: '.',
    })
    expect(mayNotWords('order-follow-up', 'off').code).toBe('php artisan plexus:settings order-follow-up --trigger=on')
  })

  // Fails without: mayNotWords() taking the mode: a trigger that is on is turned off, not on.
  it('says it is turned off, not on, by one who may set it while the trigger is on', () => {
    expect(mayNotWords('order-follow-up', 'on')).toEqual({
      before: "It is turned off by someone who may set this flow's times, or with ",
      code: 'php artisan plexus:settings order-follow-up --trigger=off',
      after: '.',
    })
  })
})

describe('eventsWords', () => {
  // Fails without: the `or` before the last event in eventsWords().
  it('joins one, two and three events as a sentence', () => {
    expect(eventsWords(['created'])).toBe('created')
    expect(eventsWords(['created', 'updated'])).toBe('created or updated')
    expect(eventsWords(['created', 'updated', 'deleted'])).toBe('created, updated or deleted')
  })
})

describe('lead', () => {
  // Fails without: lead() putting the events and the source of a record in its sentence.
  it("says a record's events around its source, which is code", () => {
    expect(lead(listenerOf())).toEqual(['A run starts when a record of ', { code: 'orders' }, " is created or updated, once the change is committed. Each run is queued and meets this flow's fences."])
    expect(lead(listenerOf({ events: ['created', 'updated', 'deleted'] }))[2]).toContain(' is created, updated or deleted, once')
  })

  // Fails without: lead() for an event, which has the raising and no events.
  it("says an event's source around the raising of it", () => {
    expect(lead(eventListenerOf())).toEqual(['A run starts when the application raises ', { code: 'order-paid' }, ", once an open transaction is committed. Each run is queued and meets this flow's fences."])
  })

  // Fails without: lead() for a flow, its name a link to its page, and the endings in its sentence.
  it('says the end of a run of a flow, whose name leads to its page, however that run was started', () => {
    const page = { name: 'versions', params: { slug: 'order-follow-up' } }

    expect(lead(flowListenerOf())).toEqual([
      'A run starts when a run of ',
      { text: 'Order follow-up', strong: true, to: page },
      " ends done or failed, however that run was started. Each run is queued and meets this flow's fences.",
    ])
    expect(lead(flowListenerOf({ events: ['done', 'failed', 'refused'] }))[2]).toContain(' ends done, failed or refused, however')
  })

  // Fails without: the slug of a flow that is gone in place of its name, with no link to a page that is not there.
  it('names a flow that is gone by its slug, with no link', () => {
    expect(lead(goneFlowListenerOf())[1]).toEqual({ text: 'order-follow-up', strong: true, to: undefined })
  })
})

describe('facts', () => {
  // Fails without: facts() giving a record's three facts.
  it("gives a record's source, events and fields", () => {
    expect(facts(listenerOf())).toEqual([
      { label: 'Record', code: ['orders'], words: null },
      { label: 'Events', code: [], words: 'created, updated' },
      { label: 'Fields that may go', code: ['id', 'status', 'total'], words: null },
    ])
  })

  // Fails without: facts() giving an event's two facts, the fields as words.
  it("gives an event's source, and says where its fields come from", () => {
    expect(facts(eventListenerOf())).toEqual([
      { label: 'Event', code: ['order-paid'], words: null },
      { label: 'Fields that may go', code: [], words: "what the application's code answers for this event" },
    ])
  })

  // Fails without: facts() giving a flow trigger's three facts, the flow a link, and `None` where no field is ticked.
  it("gives the flow, how its run ends and the fields by their paths, or none", () => {
    expect(facts(flowListenerOf())).toEqual([
      { label: 'Flow', code: [], words: null, lines: [[{ code: 'order-follow-up', to: { name: 'versions', params: { slug: 'order-follow-up' } } }]] },
      { label: 'When its run ends', code: [], words: 'done, failed' },
      { label: 'Fields that may go', code: ['summary', 'order.id'], words: null },
    ])
    expect(facts(flowListenerOf({ fields: [] })).at(-1)).toEqual({ label: 'Fields that may go', code: [], words: 'None' })
    expect(facts(goneFlowListenerOf())[0]!.lines).toEqual([[{ code: 'order-follow-up', to: undefined }]])
  })
})

describe('modeWords', () => {
  // Fails without: modeWords() giving the count apart, one run in the singular, and the date it began.
  it('says what a watching trigger recorded, with the count in semibold and since when', () => {
    expect(modeWords(listenerOf())).toEqual({ before: 'It starts nothing. It records what it would have started: ', strong: '4,012 runs', after: ' since 9 Dec 2026, 14:20 UTC.' })
    expect(modeWords(listenerOf({ watched: 1 }))?.strong).toBe('1 run')
  })

  // Fails without: modeWords() for a watch that recorded nothing.
  it('says nothing has happened yet, with the date it began', () => {
    expect(modeWords(listenerOf({ watched: 0, watched_since: '2026-12-13T09:00:00+00:00' }))).toEqual({
      before: 'It starts nothing. Nothing has happened yet that it would have started, since 13 Dec 2026, 09:00 UTC.',
      strong: null,
      after: '',
    })
  })

  it('leaves out "It starts nothing." where a note says why it watches again, as the sentence of the note says it', () => {
    // Fails without: the note's case, where the box shows the note beside the count.
    const watching = listenerOf({ note: NOTE, watched: 12, watched_since: '2026-12-13T09:00:00+00:00' })

    expect(modeWords(watching)).toEqual({ before: 'It records what it would have started: ', strong: '12 runs', after: ' since 13 Dec 2026, 09:00 UTC.' })
    expect(modeWords({ ...watching, watched: 0 })?.before).toBe('Nothing has happened yet that it would have started, since 13 Dec 2026, 09:00 UTC.')
  })

  // Fails without: modeWords() for on and for off.
  it('says what on and off do', () => {
    expect(modeWords(listenerOf({ mode: 'on' }))).toEqual({ before: 'It starts a run for each event it listens to. Its runs are in the list of runs.', strong: null, after: '' })
    expect(modeWords(listenerOf({ mode: 'off' }))?.before).toBe('Events start nothing and are not recorded.')
  })

  it('says no sentence of the mode while the fields differ, and while the host cannot run it', () => {
    // Fails without: the two cases in which the box shows its warning alone.
    expect(modeWords(listenerOf({ fixed: true, watched: null, watched_since: null }))).toBeNull()
    expect(modeWords(listenerOf({ mode: 'on' }), 'The trigger cannot start a run on this host: its queue would play the run inside the request that raised the event.')).toBeNull()
    expect(modeWords(listenerOf({ mode: 'trial' }), 'The trigger cannot start a run on this host.')).not.toBeNull()
  })
})

describe('noteParts', () => {
  const strong = (words: string, names: string[]) => noteParts({ words, names }).map((part) => (part.strong ? `[${part.text}]` : part.text)).join('')

  // Fails without: the names found in the note's words, each time they stand there.
  it('sets every name apart where it stands, and leaves the rest of the words as they are', () => {
    expect(noteParts(NOTE)).toEqual([
      { text: 'Version 4 listens to more than version 3 did: ', strong: false },
      { text: 'deleted', strong: true },
      { text: ' was added. The trigger watches again until you turn it on.', strong: false },
    ])
    expect(strong('it listens to orders, not invoices: orders was added.', ['orders', 'invoices'])).toBe('it listens to [orders], not [invoices]: [orders] was added.')
    expect(strong('Nothing is named here.', [])).toBe('Nothing is named here.')
  })

  // Fails without: a name taken as a whole word alone, the longest first, its letters and signs as they are written.
  it('finds a name as a whole word only', () => {
    expect(strong('version 3 did: id was added and user_id, kiekis and order-id were taken away.', ['id', 'kieki'])).toBe('version 3 did: [id] was added and user_id, kiekis and order-id were taken away.')
    expect(strong('order-paid names order.', ['order', 'order-paid'])).toBe('[order-paid] names [order].')
    expect(strong('the code for App\\Events\\Paid, not AppxEvents: a+b (total).', ['App\\Events\\Paid', 'App.Events', 'a+b', ''])).toBe('the code for [App\\Events\\Paid], not AppxEvents: [a+b] (total).')
  })
})

describe('buttons', () => {
  const words = (listener = listenerOf()) => buttons(listener, true).map((button) => [button.word, button.mode, button.filled])

  // Fails without: buttons() choosing the two buttons of each mode, and filling "Turn on" only while watching.
  it('are the two other modes, with "Turn on" filled while the trigger watches', () => {
    expect(words()).toEqual([
      ['Turn on', 'on', true],
      ['Turn off', 'off', false],
    ])
    expect(words(listenerOf({ mode: 'on' }))).toEqual([
      ['Watch only', 'trial', false],
      ['Turn off', 'off', false],
    ])
    expect(words(listenerOf({ mode: 'off' }))).toEqual([
      ['Watch only', 'trial', false],
      ['Turn on', 'on', false],
    ])
  })

  // Fails without: the labels of buttons(), each naming the trigger and holding the words one sees.
  it('says what each does without the box around it', () => {
    expect(buttons(listenerOf(), true).map((button) => button.label)).toEqual(['Turn on the trigger', 'Turn off the trigger'])
    expect(buttons(listenerOf({ mode: 'on' }), true)[0]!.label).toBe('Have the trigger watch only')
  })

  // Fails without: `may`, in buttons().
  it('gives none to one who may not set it', () => {
    expect(buttons(listenerOf(), false)).toEqual([])
  })

  // Fails without: buttons() giving "Turn on" while the fields differ, or none; the server refuses `on` there, and `off` and `watch only` are saved.
  it('are one, outlined, while the fields differ: never "Turn on"', () => {
    const fixed = (mode: 'off' | 'trial') => listenerOf({ fixed: true, mode, watched: null, watched_since: null })

    expect(words(fixed('off'))).toEqual([['Watch only', 'trial', false]])
    expect(words(fixed('trial'))).toEqual([['Turn off', 'off', false]])
    expect(buttons(fixed('off'), false)).toEqual([])
  })

  // Fails without: no button for a trigger whose flow is gone; no mode of it starts anything.
  it('are none where the flow it names is gone', () => {
    expect(buttons(goneFlowListenerOf(), true)).toEqual([])
    expect(buttons(flowListenerOf(), true)).toHaveLength(2)
  })
})

describe('askWords', () => {
  const now = new Date('2026-12-13T14:20:00+00:00')

  // Fails without: askWords() naming the source, the events and what watching would have started.
  it('names what will start runs, and what watching would have started in whole days', () => {
    expect(askWords(listenerOf(), null, now)).toEqual({
      heading: 'Turn the trigger on?',
      text: ['From now on each event of ', { code: 'orders' }, ' that is created or updated starts a run of this flow, and a run may spend. While it watched, it would have started 4,012 runs in 4 days.'],
      button: 'Turn on',
      keep: 'Cancel',
      tone: 'primary',
    })
  })

  // Fails without: askWords() counting whole days, rounded from 24 hours, `less than a day` below, and `1 run`.
  it('counts one day, and less than a day, and one run', () => {
    const tail = (over: Parameters<typeof listenerOf>[0], at: string) => {
      const text = askWords(listenerOf(over), null, new Date(at)).text as unknown[]

      return text[2]
    }

    expect(tail({ watched: 1 }, '2026-12-10T20:00:00+00:00')).toContain('it would have started 1 run in 1 day.')
    expect(tail({}, '2026-12-10T14:19:59+00:00')).toContain('in less than a day.')
    expect(tail({}, '2026-12-10T14:20:00+00:00')).toContain('in 1 day.')
    expect(tail({}, '2026-12-11T13:20:00+00:00')).toContain('in 2 days.')
    expect(tail({ watched_since: '2026-12-13T09:00:00+00:00' }, '2026-12-13T14:20:00+00:00')).toContain('in less than a day.')
  })

  // Fails without: askWords() looking whether `watched_since` is a date; it would say "NaN days".
  it.each([['no date', 'soon'], ['none', null]])('counts no days where it is not known since when it watched: %s', (_, since) => {
    expect((askWords(listenerOf({ watched_since: since }), null, now).text as unknown[])[2]).toMatch(/ it would have started 4,012 runs\.$/)
  })

  // Fails without: askWords() ending with the sentence of a host whose queue cannot play the run.
  it.each([['a record', listenerOf()], ['an event', eventListenerOf()]])('ends with why the host cannot start a run, for %s', (_, listener) => {
    expect((askWords(listener, 'The trigger cannot start a run on this host.', now).text as unknown[])[2]).toMatch(/ in 4 days\. The trigger cannot start a run on this host\.$/)
  })

  // Fails without: askWords() for a watch that recorded nothing.
  it('says nothing happened where it watched and saw nothing', () => {
    expect((askWords(listenerOf({ watched: 0 }), null, now).text as unknown[])[2]).toBe(' that is created or updated starts a run of this flow, and a run may spend. While it watched, nothing happened that it would have started.')
  })

  // Fails without: askWords() leaving out what watching would have started when the trigger was off.
  it('says nothing of watching where it was off', () => {
    expect((askWords(listenerOf({ mode: 'off' }), null, now).text as unknown[])[2]).toBe(' that is created or updated starts a run of this flow, and a run may spend.')
  })

  // Fails without: askWords() for an event, which has no events.
  it("says an event's raising", () => {
    expect(askWords(eventListenerOf({ mode: 'off' }), null, now).text).toEqual([
      'From now on each time the application raises ',
      { code: 'order-paid' },
      ', a run of this flow starts, and a run may spend.',
    ])
  })

  // Fails without: askWords() for the end of a flow's run, with the flow's name and the conditions.
  it("says the end of a flow's run, by the flow's name", () => {
    expect(askWords(flowListenerOf({ mode: 'off' }), null, now).text).toEqual(['From now on each run of Order follow-up that ends done or failed starts a run of this flow, and a run may spend.'])
    expect(askWords(flowListenerOf({ mode: 'off', when: [{ field: 'summary', is: 'equals', value: 'Paid.' }] }), null, now).text).toEqual([
      'From now on each run of Order follow-up that ends done or failed and meets the conditions starts a run of this flow, and a run may spend.',
    ])
  })
})

describe('a trigger with conditions and a window', () => {
  const STATUS_PAID: ListenerCondition = { field: 'status', is: 'equals', value: 'paid' }
  const CHANGED: ListenerCondition = { field: 'status', is: 'changed', value: null }
  const met = { when: [CHANGED, STATUS_PAID] }
  const gathers = { coalesce: { seconds: 30, subject: true } }
  const noSubject = { coalesce: { seconds: 30, subject: false } }

  // Fails without: the words of each kind of condition in conditionParts(), and its values written as JSON writes them.
  it.each<[ListenerCondition, ReturnType<typeof conditionParts>]>([
    [CHANGED, { field: 'status', words: 'changed', values: [] }],
    [STATUS_PAID, { field: 'status', words: 'is', values: ['"paid"'] }],
    [{ field: 'total', is: 'equals', value: 129 }, { field: 'total', words: 'is', values: ['129'] }],
    [{ field: 'gift', is: 'equals', value: true }, { field: 'gift', words: 'is', values: ['true'] }],
    [{ field: 'paid_at', is: 'not_equals', value: null }, { field: 'paid_at', words: 'is not', values: ['null'] }],
    [{ field: 'size', is: 'in', value: ['5" wide', 'sent', 2] }, { field: 'size', words: 'is one of', values: ['"5\\" wide"', '"sent"', '2'] }],
    [{ field: 'subject', is: 'contains', value: 'invoice' }, { field: 'subject', words: 'contains', values: ['"invoice"'] }],
    [{ field: 'subject', is: 'not_contains', value: 'out of office' }, { field: 'subject', words: 'does not contain', values: ['"out of office"'] }],
  ])('says the condition %o in parts', (condition, parts) => {
    expect(conditionParts(condition)).toEqual(parts)
  })

  // Fails without: lead() saying that the conditions are met, for each kind, and nothing of a window.
  it('says in the lead that the conditions are met', () => {
    expect(lead(listenerOf({ ...met, ...gathers }))[2]).toBe(" is created or updated and meets the conditions, once the change is committed. Each run is queued and meets this flow's fences.")
    expect(lead(eventListenerOf(met))[2]).toBe(" and it meets the conditions, once an open transaction is committed. Each run is queued and meets this flow's fences.")
    expect(lead(flowListenerOf(met))[2]).toBe(" ends done or failed and meets the conditions, however that run was started. Each run is queued and meets this flow's fences.")
    expect(lead(listenerOf(gathers))).toEqual(lead(listenerOf()))
  })

  // Fails without: the two facts of facts(), after the others, a condition a line with its field and its values in code.
  it('gives the conditions and the window as facts after the others', () => {
    const size: ListenerCondition = { field: 'size', is: 'in', value: ['S', 'M'] }

    expect(facts(listenerOf({ when: [CHANGED, STATUS_PAID, size], ...gathers })).slice(3)).toEqual([
      {
        label: 'Only when',
        code: [],
        words: null,
        lines: [
          [{ code: 'status' }, ' changed'],
          [{ code: 'status' }, ' is ', { code: '"paid"' }],
          [{ code: 'size' }, ' is one of ', { code: '"S"' }, ', ', { code: '"M"' }],
        ],
      },
      { label: 'One run for', code: [], words: 'the events of one record within 30 seconds' },
    ])
    expect(facts(eventListenerOf({ when: [], ...gathers })).slice(2)).toEqual([{ label: 'One run for', code: [], words: 'the events of one subject within 30 seconds' }])
  })

  // Fails without: facts() saying of an event that gives no subject that each event makes a run.
  it('says why an event that gives no subject gathers nothing', () => {
    expect(facts(eventListenerOf(noSubject)).at(-1)).toEqual({
      label: 'One run for',
      code: [],
      words: null,
      lines: [['Each event makes a run: the application gives ', { code: 'order-paid' }, ' no subject to gather by.']],
    })
    expect(windowWords(eventListenerOf(noSubject))).toBeNull()
  })

  // Fails without: windowFacts() asking `fixed` of an event that gives no subject.
  it('leaves the window out while the fields differ or the event is gone, where the event gives no subject', () => {
    expect(facts(eventListenerOf({ ...met, ...noSubject, fixed: true })).map((fact) => fact.label)).toEqual(['Event', 'Fields that may go', 'Only when'])
    expect(facts(eventListenerOf({ ...gathers, fixed: true })).at(-1)?.words).toBe('the events of one subject within 30 seconds')
  })

  // Fails without: the seconds of windowOf() as they are set, one in the singular, and no window where none is set.
  it('says the window in its seconds, one in the singular', () => {
    expect(windowWords(listenerOf({ coalesce: { seconds: 1, subject: true } }))).toBe('the events of one record within 1 second')
    expect(windowWords(listenerOf({ coalesce: { seconds: 3600, subject: true } }))).toBe('the events of one record within 3600 seconds')
    expect(windowWords(listenerOf({ coalesce: null }))).toBeNull()
  })

  // Fails without: modeWords() for a trigger that is on and has conditions, a window that gathers, or both.
  it.each<[string, FlowListener, string]>([
    ['conditions', listenerOf(met), 'It starts a run for each event that meets its conditions.'],
    ['a window', listenerOf(gathers), 'It starts one run for the events of one record within 30 seconds, within a minute after them.'],
    ['both', listenerOf({ ...met, ...gathers }), 'It starts one run for the events of one record that meet its conditions within 30 seconds, within a minute after them.'],
    ['a window, of an event', eventListenerOf(gathers), 'It starts one run for the events of one subject within 30 seconds, within a minute after them.'],
    ['a window, of an event that gives no subject', eventListenerOf(noSubject), 'It starts a run for each event it listens to.'],
    ['both, of an event that gives no subject', eventListenerOf({ ...met, ...noSubject }), 'It starts a run for each event that meets its conditions.'],
  ])('says what on does with %s', (_, listener, said) => {
    expect(modeWords({ ...listener, mode: 'on' })).toEqual({ before: `${said} Its runs are in the list of runs.`, strong: null, after: '' })
  })

  // Fails without: "at most" before the count of a trigger that gathers, in modeWords() and askWords(), and only of one that does.
  it('counts what it would have started as the most, while a trigger that gathers watches', () => {
    const now = new Date('2026-12-12T14:20:00+00:00')
    const asked = (listener: FlowListener) => (askWords(listener, null, now).text as unknown[])[2]
    const watching = { watched: 12, ...gathers }

    expect(modeWords(listenerOf(watching))).toEqual({ before: 'It starts nothing. It records what it would have started: at most ', strong: '12 runs', after: ' since 9 Dec 2026, 14:20 UTC.' })
    expect(asked(listenerOf(watching))).toMatch(/ While it watched, it would have started at most 12 runs in 3 days\.$/)
    expect(modeWords(eventListenerOf({ watched: 12, ...noSubject }))?.before).toBe('It starts nothing. It records what it would have started: ')
    expect(asked(eventListenerOf({ watched: 12, ...noSubject }))).toMatch(/ it would have started 12 runs in 3 days\.$/)
    expect(modeWords(listenerOf({ ...watching, watched: 0 }))).toEqual(modeWords(listenerOf({ watched: 0 })))
  })

  // Fails without: pendingWords() counting what waits, one run in the singular, and only while the trigger is on.
  it('says how many runs wait for their time while the trigger is on', () => {
    const waiting = (mode: FlowListener['mode'], pending?: number) => pendingWords(listenerOf({ mode, pending, ...gathers }))

    expect(waiting('on', 1)).toBe('1 run waits for its time.')
    expect(waiting('on', 2)).toBe('2 runs wait for their time.')
    expect([waiting('on', 0), waiting('on'), waiting('trial', 2), waiting('off', 2)]).toEqual([null, null, null, null])
  })

  // Fails without: the conditions and the sentence of the window in askWords(), before what watching would have started.
  it('says the conditions and the window in the question', () => {
    const text = (listener: FlowListener) => askWords({ ...listener, mode: 'off' }, 'The trigger cannot start a run on this host.').text

    expect(text(listenerOf({ ...met, ...gathers }))).toEqual([
      'From now on each event of ',
      { code: 'orders' },
      ' that is created or updated and meets the conditions starts a run of this flow, and a run may spend. Events of one record within 30 seconds make one run. The trigger cannot start a run on this host.',
    ])
    expect(text(eventListenerOf({ ...met, ...gathers }))).toEqual([
      'From now on each time the application raises ',
      { code: 'order-paid' },
      ' and it meets the conditions, a run of this flow starts, and a run may spend. Events of one subject within 30 seconds make one run. The trigger cannot start a run on this host.',
    ])
    expect(text(eventListenerOf(noSubject))).toEqual(text(eventListenerOf()))
    expect((askWords(listenerOf(gathers)).text as unknown[])[2]).toMatch(/ make one run\. While it watched, /)
  })

  const NOW = '2026-12-13T08:00:00+00:00'
  const ranAt = (at: string | null, known = true) => ({ scheduler: { known, ran_at: at, now: NOW } })
  const LATE = 'Nothing asks for these runs now: php artisan plexus:schedule last ran on 13 Dec 2026, 07:56 UTC.'

  // Fails without: schedulerWords() for a scheduler that never ran and for one past LATE_MS, by the server's two clocks alone.
  it('says that nothing asks for the runs where the scheduler never ran, or is late as the Schedules page says it', () => {
    const said = (over: Partial<FlowListener>) => schedulerWords(listenerOf({ ...gathers, ...over }))

    expect(said(ranAt(null))).toBe(SCHEDULE_NEVER_RAN)
    expect(said(ranAt('2026-12-13T07:56:59+00:00'))).toBe(LATE)
    expect(said(ranAt('2026-12-13T07:57:00+00:00'))).toBeNull()
    expect(said(ranAt('2026-12-13T08:00:09+00:00'))).toBeNull()
  })

  // Fails without: nothing said of a scheduler the server does not know, or of a trigger that gathers nothing.
  it('says nothing of a scheduler that is unknown, left out by an older server, or asked for no run', () => {
    const late = ranAt('2026-12-13T07:00:00+00:00')

    expect(schedulerWords(listenerOf({ ...gathers, ...ranAt(null, false) }))).toBeNull()
    expect(schedulerWords(listenerOf(gathers))).toBeNull()
    expect(schedulerWords(listenerOf({ ...gathers, scheduler: null }))).toBeNull()
    expect(schedulerWords(eventListenerOf({ ...noSubject, ...late }))).toBeNull()
    expect(schedulerWords(eventListenerOf({ ...gathers, ...late }))).toMatch(/^Nothing asks for these runs now: /)
  })

  // Fails without: the scheduler's sentence last in the question, and the queue's alone where it stands.
  it('ends the question with the scheduler that does not run, or with the queue alone', () => {
    const asked = (queue: string | null) => (askWords(listenerOf({ ...gathers, ...ranAt(null) }), queue, new Date('2026-12-13T14:20:00+00:00')).text as unknown[])[2]

    expect(asked(null)).toMatch(new RegExp(` make one run\\. While it watched, it would have started at most 4,012 runs in 4 days\\. ${SCHEDULE_NEVER_RAN.replaceAll('.', '\\.')}$`))
    expect(asked('The trigger cannot start a run on this host.')).toMatch(/ in 4 days\. The trigger cannot start a run on this host\.$/)
  })

  // Fails without: every reader taking no conditions and no window for a trigger that has neither, whether the server says so or sends no key.
  it.each([['record', listenerOf], ['event', eventListenerOf]])('says of %s with neither what an answer without the keys says', (_, of) => {
    for (const mode of ['trial', 'on', 'off'] as const) {
      const without = of({ mode })
      const neither = of({ mode, when: [], coalesce: null, pending: 0 })
      const said = (listener: FlowListener) => [lead(listener), facts(listener), modeWords(listener), pendingWords(listener), askWords(listener).text]

      expect(said(neither)).toEqual(said(without))
      expect(JSON.stringify(said(neither))).not.toMatch(/conditions|one run|at most/)
    }
  })
})

describe('what was recorded', () => {
  const [updated, created, , , refreshed] = listenerOf().firings

  // Fails without: firingFacts() giving a record's row with the seconds and what changed.
  it("says a record's firing: its date to the second, the event, the record and what changed", () => {
    expect(firingFacts(listenerOf(), updated!)).toEqual([['13 Dec 2026, 10:42:31 UTC'], ['updated'], ['orders 4713'], ['changed: total']])
    expect(firingFacts(listenerOf(), refreshed!).at(-1)).toEqual(['changed: status, total'])
  })

  // Fails without: firingFacts() leaving out `changed` when nothing changed.
  it('leaves out "changed" where nothing changed', () => {
    expect(firingFacts(listenerOf(), created!)).toEqual([['13 Dec 2026, 10:42:19 UTC'], ['created'], ['orders 4713']])
  })

  // Fails without: firingFacts() giving an event's row by its date alone.
  it("says an event's firing by its date alone", () => {
    expect(firingFacts(eventListenerOf(), eventListenerOf().firings[0]!)).toEqual([['13 Dec 2026, 10:42:31 UTC']])
    // Fails without: an empty part left out for an event too; the row would have a fact with no words.
    expect(firingFacts(eventListenerOf(), { ...eventListenerOf().firings[0]!, at: null })).toEqual([])
  })

  // Fails without: firingFacts() beginning a flow trigger's row with the run that ended, a link to its page.
  it('says the run that ended and how, the run a link, then its date', () => {
    expect(firingFacts(flowListenerOf(), flowListenerOf().firings[0]!)).toEqual([[{ text: 'Run 4180', to: '/runs/4180' }, ' ended done'], ['13 Dec 2026, 10:42:31 UTC']])
  })

  // Fails without: firingFields() writing the line as the board draws it, `{}` for none, which PHP may send as an empty list.
  it('writes the fields as one line of JSON, spaced as the board draws it, in the order given', () => {
    expect(firingFields(updated!)).toBe('{ "id": 4713, "status": "new", "total": 58 }')
    expect(firingFields({ ...updated!, fields: {} })).toBe('{}')
    expect(firingFields({ ...updated!, fields: [] as unknown as Record<string, unknown> })).toBe('{}')
  })

  // Fails without: firingFields() writing arrays and objects inside a field the same way.
  it('writes nested values the same way', () => {
    expect(firingFields({ ...updated!, fields: { tags: ['a', 'b'], meta: { paid: true, note: null }, none: [] } })).toBe(
      '{ "tags": ["a", "b"], "meta": { "paid": true, "note": null }, "none": [] }',
    )
  })

  // Fails without: footWords() comparing what is kept with what is shown.
  it('says how many are shown of those kept, and nothing where all are shown', () => {
    expect(footWords(listenerOf(), 5)).toBe('The 5 newest of 100 kept.')
    expect(footWords(listenerOf({ kept: 12 }), 5)).toBe('The 5 newest of 12 kept.')
    expect(footWords(listenerOf({ kept: 5, more: false }), 5)).toBeNull()
    expect(footWords(listenerOf({ kept: 100 }), 25)).toBe('The 25 newest of 100 kept.')
  })
})

describe('modeOutcome', () => {
  // Fails without: modeOutcome() taking 200 for done.
  it('is done on 200', () => {
    expect(modeOutcome(200, { saved: true })).toEqual({ done: true, stale: false, alert: null })
  })

  // Fails without: modeOutcome() taking 409 for stale, with its sentence.
  it('says a stale write changed nothing and is read again', () => {
    expect(modeOutcome(409, { message: 'x' })).toEqual({
      done: false,
      stale: true,
      alert: 'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.',
    })
  })

  // Fails without: modeOutcome() giving the message, else the problems' lines, else the fixed sentence, on 422.
  it("gives the server's message, or its problems' lines, on 422", () => {
    expect(modeOutcome(422, { message: 'The fields differ.' }).alert).toBe('The fields differ.')
    expect(modeOutcome(422, { problems: { mode: ['mode must be on, off or trial'], stamp: ['stamp must be the stamp the page read'] } }).alert).toBe(
      'mode must be on, off or trial stamp must be the stamp the page read',
    )
    expect(modeOutcome(422, {}).alert).toBe('The trigger could not be set.')
  })

  // Fails without: modeOutcome() adding the application's lines after the message.
  it("says the host's own refusal after the message", () => {
    expect(modeOutcome(422, { message: 'Refused.', problems: { application: ['Not now.'] } }).alert).toBe('Refused. Not now.')
  })

  // Fails without: modeOutcome() for 403, 401 and 419.
  it('says who may not, and that a session has ended', () => {
    expect(modeOutcome(403, {}).alert).toBe('You may not set this trigger.')
    expect(modeOutcome(401, {}).alert).toBe('Your session has ended: reload the page to save.')
    expect(modeOutcome(419, {}).alert).toBe('Your session has ended: reload the page to save.')
  })

  // Fails without: modeOutcome() answering any other status with the fixed sentence.
  it('says anything else could not be set', () => {
    for (const status of [404, 413, 429]) {
      expect(modeOutcome(status, { message: 'Not for the reader.' }), String(status)).toEqual({ done: false, stale: false, alert: 'The trigger could not be set.' })
    }
  })

  // Fails without: a write that got no answer said as one that may have been made.
  it('says of a write with no answer that it may have been made', () => {
    for (const [status, body] of NO_ANSWERS) {
      expect(modeOutcome(status, body), `${status}`).toEqual({ done: false, stale: false, alert: TRIGGER_UNANSWERED })
    }
  })
})

describe('a mail trigger', () => {
  const tail = 'Its runs are in the list of runs.'

  // Fails without: the mail's fact of sourceFacts().
  it('describes a mail listener by its mailbox and its conditions', () => {
    expect(facts(mailListenerOf())).toEqual([
      { label: 'Mailbox', code: ['support'], words: null },
      { label: 'Only when', code: [], words: null, lines: [[{ code: 'subject' }, ' contains ', { code: '"invoice"' }]] },
    ])
  })

  // Fails without: a mail's arm of sourceFacts() naming no events and no fields.
  it('gives a mail listener no window and no events', () => {
    const listener = mailListenerOf({ when: [] })

    expect(windowWords(listener)).toBeNull()
    expect(facts(listener).map((fact) => fact.label)).toEqual(['Mailbox'])
  })

  // Fails without: the mail's lead, with the conditions only where there are some.
  it('says what a mail starts, with conditions and without', () => {
    const fences = " Each run is queued and meets this flow's fences."

    expect(lead(mailListenerOf())).toEqual(['A run starts when the application hands over a mail for ', { code: 'support' }, ` and it meets the conditions.${fences}`])
    expect(lead(mailListenerOf({ when: [] }))).toEqual(['A run starts when the application hands over a mail for ', { code: 'support' }, `.${fences}`])
  })

  // Fails without: the mail's question, and what watching would have started after it.
  it('asks before a mail trigger is turned on, with conditions and without', () => {
    const now = new Date('2026-12-13T14:20:00+00:00')
    const asked = (when?: ListenerCondition[]) => wordsOf(askWords(mailListenerOf(when === undefined ? {} : { when }), null, now).text as string[])
    const watched = ' While it watched, it would have started 1 run in 1 day.'

    expect(asked()).toBe(`From now on each time the application hands over a mail for support and it meets the conditions, a run of this flow starts, and a run may spend.${watched}`)
    expect(asked([])).toBe(`From now on each time the application hands over a mail for support, a run of this flow starts, and a run may spend.${watched}`)
  })

  // Fails without: firingFacts() taking a mail for a record, which would name the mailbox.
  it('heads a kept mail with its date and time alone', () => {
    const listener = mailListenerOf()

    expect(firingFacts(listener, listener.firings[0]!)).toEqual([['13 Dec 2026, 09:12:44 UTC']])
  })

  // Fails without: the mail's sentences in onWords() and modeWords().
  it('says what a mail trigger that is on or off does', () => {
    const said = (over: Partial<FlowListener>) => modeWords(mailListenerOf(over))?.before

    expect(said({ mode: 'on' })).toBe(`It starts a run for each mail that meets its conditions. ${tail}`)
    expect(said({ mode: 'on', when: [] })).toBe(`It starts a run for each mail for its mailbox. ${tail}`)
    expect(said({ mode: 'off' })).toBe('Mails start nothing and are not recorded.')
    expect(modeWords(eventListenerOf({ mode: 'on', when: [{ field: 'total', is: 'changed', value: null }] }))?.before).toBe(`It starts a run for each event that meets its conditions. ${tail}`)
  })
})
