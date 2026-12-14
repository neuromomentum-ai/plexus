import { describe, expect, it } from 'vitest'
import { askWords, buttons, eventsWords, facts, firingFacts, firingFields, footWords, lead, mayNotWords, modeWords, noteParts, pill, writeOutcome } from './listener'
import { eventListenerOf, listenerOf } from './listener/fixture'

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
    expect(lead(listenerOf())).toEqual({
      before: 'A run starts when a record of ',
      code: 'orders',
      after: " is created or updated, once the change is committed. Each run is queued and meets this flow's fences.",
    })
    expect(lead(listenerOf({ events: ['created', 'updated', 'deleted'] })).after).toContain(' is created, updated or deleted, once')
  })

  // Fails without: lead() for an event, which has the raising and no events.
  it("says an event's source around the raising of it", () => {
    expect(lead(eventListenerOf())).toEqual({
      before: 'A run starts when the application raises ',
      code: 'order-paid',
      after: ", once an open transaction is committed. Each run is queued and meets this flow's fences.",
    })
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
})

describe('what was recorded', () => {
  const [updated, created, , , refreshed] = listenerOf().firings

  // Fails without: firingFacts() giving a record's row with the seconds and what changed.
  it("says a record's firing: its date to the second, the event, the record and what changed", () => {
    expect(firingFacts(listenerOf(), updated!)).toEqual(['13 Dec 2026, 10:42:31 UTC', 'updated', 'orders 4713', 'changed: total'])
    expect(firingFacts(listenerOf(), refreshed!).at(-1)).toBe('changed: status, total')
  })

  // Fails without: firingFacts() leaving out `changed` when nothing changed.
  it('leaves out "changed" where nothing changed', () => {
    expect(firingFacts(listenerOf(), created!)).toEqual(['13 Dec 2026, 10:42:19 UTC', 'created', 'orders 4713'])
  })

  // Fails without: firingFacts() giving an event's row by its date alone.
  it("says an event's firing by its date alone", () => {
    expect(firingFacts(eventListenerOf(), eventListenerOf().firings[0]!)).toEqual(['13 Dec 2026, 10:42:31 UTC'])
    // Fails without: an empty part left out for an event too; the row would have a fact with no words.
    expect(firingFacts(eventListenerOf(), { ...eventListenerOf().firings[0]!, at: null })).toEqual([])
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

describe('writeOutcome', () => {
  // Fails without: writeOutcome() taking 200 for done.
  it('is done on 200', () => {
    expect(writeOutcome(200, { saved: true })).toEqual({ done: true, stale: false, alert: null })
  })

  // Fails without: writeOutcome() taking 409 for stale, with its sentence.
  it('says a stale write changed nothing and is read again', () => {
    expect(writeOutcome(409, { message: 'x' })).toEqual({
      done: false,
      stale: true,
      alert: 'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.',
    })
  })

  // Fails without: writeOutcome() giving the message, else the problems' lines, else the fixed sentence, on 422.
  it("gives the server's message, or its problems' lines, on 422", () => {
    expect(writeOutcome(422, { message: 'The fields differ.' }).alert).toBe('The fields differ.')
    expect(writeOutcome(422, { problems: { mode: ['mode must be on, off or trial'], stamp: ['stamp must be the stamp the page read'] } }).alert).toBe(
      'mode must be on, off or trial stamp must be the stamp the page read',
    )
    expect(writeOutcome(422, {}).alert).toBe('The trigger could not be set.')
  })

  // Fails without: writeOutcome() adding the application's lines after the message.
  it("says the host's own refusal after the message", () => {
    expect(writeOutcome(422, { message: 'Refused.', problems: { application: ['Not now.'] } }).alert).toBe('Refused. Not now.')
  })

  // Fails without: writeOutcome() for 403, 401 and 419.
  it('says who may not, and that a session has ended', () => {
    expect(writeOutcome(403, {}).alert).toBe('You may not set this trigger.')
    expect(writeOutcome(401, {}).alert).toBe('Your session has ended: reload the page to save.')
    expect(writeOutcome(419, {}).alert).toBe('Your session has ended: reload the page to save.')
  })

  // Fails without: writeOutcome() answering any other status with the fixed sentence.
  it('says anything else could not be set', () => {
    expect(writeOutcome(500, {})).toEqual({ done: false, stale: false, alert: 'The trigger could not be set.' })
  })
})
