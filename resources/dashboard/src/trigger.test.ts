import { describe, expect, it } from 'vitest'
import { ADDRESS_WORDS, canvasLine, WATCHING_WORDS, entryWords, missedWords, NEVER_WORDS, leadWords, NO_TIME, NO_TOKEN, REVOKE_WORDS, earliestNext, rereadDelay, startedHeading, tokenWords } from './trigger'
import { listensTo } from './graph/listens'
import { startOf } from './startFields'
import { eventListenerOf, listenerOf } from './listener/fixture'
import type { ListedToken } from './tokens'
import type { FlowTrigger, ScheduleEntry } from './types'
import { TIMES_QUEUE, TRIGGER_QUEUE } from './testing'

const P = 'How this flow is started'
const HOOK_QUEUE = 'The address cannot start a run on this host: its queue would play the run inside the request.'

describe('startedHeading', () => {
  it('says each kind in a sentence', () => {
    expect(startedHeading('trigger.schedule', 4)).toEqual({ text: `${P}: by a schedule`, code: null })
    expect(startedHeading('trigger.webhook', 2)).toEqual({ text: `${P}: by a webhook`, code: null })
    expect(startedHeading('trigger.chat', 1)).toEqual({ text: `${P}: by a chat`, code: null })
    expect(startedHeading('trigger.manual', 1)).toEqual({ text: `${P}: by hand, from the application's code or the console`, code: null })
  })

  it("names a host's own type in the mono face after the text", () => {
    expect(startedHeading('trigger.custom', 3)).toEqual({ text: `${P}: at its trigger`, code: 'trigger.custom' })
  })

  it("says a record's event, an event and the end of a flow's run", () => {
    // Fails without: the three kinds in startedHeading()'s map.
    expect(startedHeading('trigger.record', 4)).toEqual({ text: `${P}: by a record's event`, code: null })
    expect(startedHeading('trigger.event', 4)).toEqual({ text: `${P}: by an event`, code: null })
    expect(startedHeading('trigger.flow', 4)).toEqual({ text: `${P}: by the end of a flow's run`, code: null })
    expect(leadWords('trigger.record', 4)).toBeNull()
    expect(leadWords('trigger.event', 4)).toBeNull()
  })

  it('says when no version is active, whatever the kind', () => {
    expect(startedHeading(null, null)).toEqual({ text: `${P}: not yet, as no version is active`, code: null })
    expect(startedHeading('trigger.chat', null)).toEqual({ text: `${P}: not yet, as no version is active`, code: null })
  })

  it('says when the active version cannot be read here', () => {
    expect(startedHeading(null, 3)).toEqual({ text: `${P}: not known, as its active version cannot be read here`, code: null })
  })
})

describe('leadWords where the host cannot run the times or the address', () => {
  it('leaves out the clause that says they run, and keeps the rest', () => {
    expect(leadWords('trigger.schedule', 4, TIMES_QUEUE)).toBe(
      "Version 4 starts at a schedule trigger. A time is changed at once, with no new version, by php artisan plexus:settings. The application's own code and the console can start it too.",
    )
    expect(leadWords('trigger.webhook', 2, HOOK_QUEUE)).toBe('Version 2 starts at a webhook trigger.')
    expect(leadWords('trigger.schedule', 4, null)).toBe(leadWords('trigger.schedule', 4))
  })

  it('leaves out what a webhook does with the address when the host says no address answers', () => {
    expect(leadWords('trigger.webhook', 2, null, 'No address answers on this host: its configuration names no path for hooks.')).toBe('Version 2 starts at a webhook trigger.')
    expect(leadWords('trigger.webhook', 2, null, null)).toBe(leadWords('trigger.webhook', 2))
    expect(leadWords('trigger.schedule', 4, null, 'No address answers on this host.')).toBe(leadWords('trigger.schedule', 4))
  })
})

describe('leadWords', () => {
  it('is said of a schedule and of a webhook, with the version', () => {
    expect(leadWords('trigger.schedule', 4)).toBe(
      "Version 4 starts at a schedule trigger, so the times below run it, on the queue. A time is changed at once, with no new version, by php artisan plexus:settings. The application's own code and the console can start it too.",
    )
    expect(leadWords('trigger.webhook', 2)).toBe(
      "Version 2 starts at a webhook trigger, so a service that holds one of the tokens below starts a run by sending JSON to this address. It is answered at once with the run's number; the run is played on the queue.",
    )
  })

  it('is null of every other state', () => {
    for (const kind of ['trigger.chat', 'trigger.manual', 'trigger.custom', null]) {
      expect(leadWords(kind, 3)).toBeNull()
    }
    expect(leadWords('trigger.schedule', null)).toBeNull()
  })
})

const entry = (change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name: 'monday-morning', cron: '0 8 * * 1', words: 'Every Monday at 08:00', timezone: 'Europe/Vilnius', on: true,
  last: { id: 1038, status: 'done', failure: null, expired: false, at: '2026-12-07T08:00:00+02:00', cost_usd: '0.03', called_model: true },
  next: '2026-12-14T08:00:00+02:00', fault: null, input: { text: 'Summarise last week.' }, ...change,
})

describe('entryWords', () => {
  it("reads both times by the wall clock of the entry's own zone, not UTC and not the browser's", () => {
    expect(entryWords(entry())).toEqual({ last: { at: '7 Dec 2026, 08:00', id: 1038 }, none: null, next: 'Next: 14 Dec 2026, 08:00.' })
  })

  it('says no run yet of an entry that never ran', () => {
    expect(entryWords(entry({ last: null }))).toEqual({ last: null, none: 'No run yet.', next: 'Next: 14 Dec 2026, 08:00.' })
  })

  it('says an entry that is off has no next time', () => {
    expect(entryWords(entry({ on: false, next: null })).next).toBe('While it is off it has no next time.')
  })

  it('says an entry that is on, awake and has no fault and no next time never comes, so it never runs', () => {
    expect(entryWords(entry({ next: null })).next).toBe('This time never comes, so it never runs.')
    expect(NEVER_WORDS).toBe('This time never comes, so it never runs.')
  })

  it('says nothing of the next time of an entry that is on and has none while the host cannot run the times, which the box says above', () => {
    expect(entryWords(entry({ next: null }), false).next).toBeNull()
    expect(entryWords(entry({ on: false, next: null }), false).next).toBe('While it is off it has no next time.')
    expect(entryWords(entry(), false).next).toBe('Next: 14 Dec 2026, 08:00.')
  })

  it('says nothing of the next time of an entry with a fault, which the box says in its place', () => {
    expect(entryWords(entry({ next: null, fault: 'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.' })).next).toBeNull()
    expect(entryWords(entry({ on: false, next: null, fault: 'x' })).next).toBeNull()
  })
})

describe('missedWords', () => {
  it("says a time that came and started no run, by the wall clock of the entry's own zone, as Next: and Last: are", () => {
    expect(missedWords(entry({ missed: '2026-12-07T07:00:00+02:00' }))).toBe(
      "Its time of 7 Dec 2026, 07:00 came and started no run: the host's scheduler may not be running php artisan plexus:schedule.",
    )
    expect(missedWords(entry({ missed: '2027-03-28T07:00:00+03:00' }))).toBe(
      "Its time of 28 Mar 2027, 07:00 came and started no run: the host's scheduler may not be running php artisan plexus:schedule.",
    )
  })

  it('is null when the server says none, when it says nothing of it, and of a time that is no date', () => {
    expect(missedWords(entry({ missed: null }))).toBeNull()
    expect(missedWords(entry())).toBeNull()
    expect(missedWords(entry({ missed: 'soon' }))).toBeNull()
  })
})

const token = (change: Partial<ListedToken> = {}): ListedToken => ({
  id: 1, name: 'crm', last_four: 'k2Qd', author: 'ada@example.com', created_at: '2026-12-04T10:00:00Z', last_used_at: '2026-12-07T08:40:00Z', ...change,
})

describe('tokenWords', () => {
  it('says who made it, when, and when it was last used', () => {
    expect(tokenWords(token())).toBe('Made on 4 Dec 2026 by ada@example.com. Last used 7 Dec 2026, 08:40 UTC.')
  })

  it('leaves out an author it does not have, and says a token never used', () => {
    expect(tokenWords(token({ author: null, last_used_at: null }))).toBe('Made on 4 Dec 2026. Never used.')
  })
})

describe('the fixed sentences', () => {
  it('are as proposed', () => {
    expect(NO_TIME).toBe('No time is set, so nothing starts this flow by itself.')
    expect(NO_TOKEN).toBe('No token is made yet.')
    expect(REVOKE_WORDS('decide')).toBe('A token is shown once, when it is made. php artisan plexus:hook-token decide <name> makes one, and with --revoke deletes it.')
    expect(ADDRESS_WORDS).toBe(
      'With the header Authorization: Bearer and a token, and a JSON object as the body, which the run is given. A service that may send the same notice twice names it in an Idempotency-Key header, and the second starts nothing.',
    )
  })
})

const flow = (change: Partial<FlowTrigger> = {}): FlowTrigger => ({
  kind: 'trigger.schedule', schedules: [entry()], hooks: { address: 'https://example.test/hooks/decide', off: null, tokens: [] }, asleep: [], queue: null, stamp: 'a'.repeat(64), ...change,
})
const monthEnd = entry({ name: 'month-end', cron: '0 7 1 * *', words: 'On day 1 of every month at 07:00', on: false, next: null })

// `rest` holds the line's parts apart by a newline: the drawing sets the first on the line of the words and the others
// on the line of the link; everywhere else a newline is a space.
describe('canvasLine of a schedule trigger', () => {
  it('says the first time in words, its zone and whether it is on', () => {
    expect(canvasLine(flow(), 'trigger.schedule', 4)).toEqual({ strong: 'Every Monday at 08:00', code: null, rest: ', Europe/Vilnius, on', notes: [], word: null, warn: false })
  })

  it('counts one more time, and whether it is on', () => {
    expect(canvasLine(flow({ schedules: [entry(), monthEnd] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 1 more time, off.')
    expect(canvasLine(flow({ schedules: [entry(), entry({ name: 'b' })] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 1 more time, on.')
  })

  it('counts more times, and how many of them are off', () => {
    const three = [entry(), monthEnd, entry({ name: 'c', on: false })]
    const same = (on: boolean) => [entry({ on }), entry({ name: 'b', on }), entry({ name: 'c', on }), entry({ name: 'd', on })]

    expect(canvasLine(flow({ schedules: [...three, entry({ name: 'd' })] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 3 more times, 2 of them off.')
    expect(canvasLine(flow({ schedules: same(true) }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 3 more times, all on.')
    expect(canvasLine(flow({ schedules: same(false) }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, off\nand 3 more times, all off.')
  })

  it('takes the first entry that is on, and the others counted are the rest', () => {
    const line = canvasLine(flow({ schedules: [monthEnd, entry()] }), 'trigger.schedule', 4)

    expect(line).toEqual({ strong: 'Every Monday at 08:00', code: null, rest: ', Europe/Vilnius, on\nand 1 more time, off.', notes: [], word: null, warn: false })
  })

  it('takes the first entry when none is on', () => {
    expect(canvasLine(flow({ schedules: [monthEnd] }), 'trigger.schedule', 4)).toEqual({ strong: 'On day 1 of every month at 07:00', code: null, rest: ', Europe/Vilnius, off', notes: [], word: null, warn: false })
  })

  it('gives the expression itself, as code, of a time the server has no words for', () => {
    expect(canvasLine(flow({ schedules: [entry({ words: null, cron: '0 9-17 * * *' })] }), 'trigger.schedule', 4)).toEqual({ strong: null, code: '0 9-17 * * *', rest: ', Europe/Vilnius, on', notes: [], word: null, warn: false })
  })

  it('warns when no time is set', () => {
    expect(canvasLine(flow({ schedules: [] }), 'trigger.schedule', 4)).toEqual({ strong: null, code: null, rest: NO_TIME, notes: [], word: null, warn: true })
  })
})

describe('canvasLine of a webhook trigger', () => {
  const hooked = (tokens: ListedToken[], address: string | null = 'https://example.test/hooks/decide') =>
    flow({ kind: 'trigger.webhook', schedules: [], hooks: { address, off: null, tokens } })

  it('counts the tokens and says when the latest was used, in UTC', () => {
    const two = [token(), token({ id: 2, last_used_at: '2026-12-01T09:00:00Z' })]

    expect(canvasLine(hooked(two), 'trigger.webhook', 4)).toEqual({ strong: '2 tokens', code: null, rest: ', last used 7 Dec 2026, 08:40 UTC', notes: [], word: null, warn: false })
    expect(canvasLine(hooked([two[1]!, two[0]!]), 'trigger.webhook', 4)?.rest).toBe(', last used 7 Dec 2026, 08:40 UTC')
  })

  it('says one token that was never used', () => {
    expect(canvasLine(hooked([token({ last_used_at: null })]), 'trigger.webhook', 4)).toEqual({ strong: '1 token', code: null, rest: ', never used yet', notes: [], word: null, warn: false })
  })

  it('warns when no token is made', () => {
    expect(canvasLine(hooked([]), 'trigger.webhook', 4)).toEqual({ strong: null, code: null, rest: 'No token is made, so nothing starts this flow by itself.', notes: [], word: null, warn: true })
  })

  it('says when no address answers on this host, after what it says of the tokens', () => {
    expect(canvasLine(hooked([token()], null), 'trigger.webhook', 4)).toEqual({
      strong: '1 token', code: null, rest: ', last used 7 Dec 2026, 08:40 UTC', notes: ['No address answers on this host.'], word: 'No address.', warn: true,
    })
    expect(canvasLine(hooked([], null), 'trigger.webhook', 4)).toEqual({
      strong: null, code: null, rest: 'No token is made, so nothing starts this flow by itself.', notes: ['No address answers on this host.'], word: 'No address.', warn: true,
    })
  })
})

describe("canvasLine when the flow is not started by the node's kind", () => {
  it('says what sleeps, and warns, whichever kind the flow has', () => {
    const asleep = 'Asleep: the active version does not start at a schedule trigger.'

    expect(canvasLine(flow({ kind: 'trigger.chat' }), 'trigger.schedule', 4)).toEqual({
      strong: 'Every Monday at 08:00', code: null, rest: ', Europe/Vilnius, on', notes: [asleep], word: 'Asleep.', warn: true,
    })
    expect(canvasLine(flow({ kind: 'trigger.webhook' }), 'trigger.schedule', 4)?.notes).toEqual([asleep])
    expect(canvasLine(flow({ kind: 'trigger.chat', hooks: { address: 'a', off: null, tokens: [token()] } }), 'trigger.webhook', 4)).toEqual({
      strong: '1 token', code: null, rest: ', last used 7 Dec 2026, 08:40 UTC', notes: ['Asleep: the active version does not start at a webhook trigger.'], word: 'Asleep.', warn: true,
    })
  })
})

describe('canvasLine of a flow with no active version, or one that cannot be read', () => {
  it('says there is no active version, not that the active version starts elsewhere', () => {
    const line = canvasLine(flow({ kind: null }), 'trigger.schedule', null)

    expect(line?.notes).toEqual(['Asleep: the flow has no active version.'])
    expect(line?.warn).toBe(true)
    expect(canvasLine(flow({ kind: null, schedules: [], hooks: { address: 'a', off: null, tokens: [token()] } }), 'trigger.webhook', null)?.notes).toEqual(['Asleep: the flow has no active version.'])
  })

  it('says the active version cannot be read here when there is one and its kind is not known', () => {
    expect(canvasLine(flow({ kind: null }), 'trigger.schedule', 3)?.notes).toEqual(['Asleep: its active version cannot be read here.'])
  })

  it('says as it did when the active version is read and starts elsewhere', () => {
    expect(canvasLine(flow({ kind: 'trigger.chat' }), 'trigger.schedule', 3)?.notes).toEqual(['Asleep: the active version does not start at a schedule trigger.'])
  })
})

describe('canvasLine: the short word of a warning, which the drawing always shows whole', () => {
  it('is Asleep. for what does not run, and No address. for a host with no address, and none without a warning', () => {
    expect(canvasLine(flow(), 'trigger.schedule', 4)?.word).toBeNull()
    expect(canvasLine(flow({ kind: 'trigger.chat' }), 'trigger.schedule', 4)?.word).toBe('Asleep.')
    expect(canvasLine(flow({ kind: null }), 'trigger.schedule', null)?.word).toBe('Asleep.')
    expect(canvasLine(flow({ kind: 'trigger.webhook', hooks: { address: null, off: 'x', tokens: [token()] } }), 'trigger.webhook', 4)?.word).toBe('No address.')
  })

  it('is Asleep. before No address. when a line has both', () => {
    const both = canvasLine(flow({ kind: 'trigger.chat', hooks: { address: null, off: 'x', tokens: [token()] } }), 'trigger.webhook', 4)

    expect(both?.word).toBe('Asleep.')
    expect(both?.notes).toEqual(['Asleep: the active version does not start at a webhook trigger.', 'No address answers on this host.'])
  })

  it('is none for the sentences that stand alone: no time and no token', () => {
    expect(canvasLine(flow({ schedules: [] }), 'trigger.schedule', 4)?.word).toBeNull()
  })
})

describe('canvasLine of a host whose queue would play a run where nobody waits', () => {
  it('warns Not run here. with the queue\'s sentence, for a schedule and for a webhook', () => {
    expect(canvasLine(flow({ queue: TIMES_QUEUE }), 'trigger.schedule', 4)).toEqual({
      strong: 'Every Monday at 08:00', code: null, rest: ', Europe/Vilnius, on', notes: [TIMES_QUEUE], word: 'Not run here.', warn: true,
    })

    const hooked = flow({ kind: 'trigger.webhook', schedules: [], queue: HOOK_QUEUE, hooks: { address: 'https://example.test/hooks/decide', off: null, tokens: [token()] } })

    expect(canvasLine(hooked, 'trigger.webhook', 4)).toEqual({
      strong: '1 token', code: null, rest: ', last used 7 Dec 2026, 08:40 UTC', notes: [HOOK_QUEUE], word: 'Not run here.', warn: true,
    })
  })

  it('says nothing of the queue where the flow is not started by the node, where Asleep. is the word', () => {
    const line = canvasLine(flow({ kind: 'trigger.chat', queue: null }), 'trigger.schedule', 4)

    expect(line?.word).toBe('Asleep.')
    expect(line?.notes).toHaveLength(1)
  })

  it('puts Not run here. before No address. when a line has both', () => {
    const line = canvasLine(flow({ kind: 'trigger.webhook', schedules: [], queue: HOOK_QUEUE, hooks: { address: null, off: 'x', tokens: [token()] } }), 'trigger.webhook', 4)

    expect(line?.word).toBe('Not run here.')
    expect(line?.notes).toEqual([HOOK_QUEUE, 'No address answers on this host.'])
  })
})

describe('canvasLine of entries with a fault, which do not run', () => {
  const faulty = (name: string) => entry({ name, next: null, fault: 'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.' })

  it('takes the first entry that runs, and counts the one with a fault as not running', () => {
    expect(canvasLine(flow({ schedules: [faulty('far'), entry({ name: 'fine' })] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 1 more time, off.')
    expect(canvasLine(flow({ schedules: [entry({ name: 'fine' }), faulty('far')] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 1 more time, off.')
    expect(canvasLine(flow({ schedules: [entry({ name: 'fine' }), faulty('a'), faulty('b')] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, on\nand 2 more times, all off.')
  })

  it('says the first entry cannot be read when none runs and it is the one with a fault', () => {
    expect(canvasLine(flow({ schedules: [faulty('far')] }), 'trigger.schedule', 4)?.rest).toBe(', Europe/Vilnius, cannot be read')
  })
})

describe('canvasLine of any other node', () => {
  it('is null', () => {
    for (const type of ['trigger.chat', 'trigger.manual', 'agent', 'output', 'trigger.custom', '']) {
      expect(canvasLine(flow(), type, 4)).toBeNull()
    }
  })

  it("reads the flow and the node's type and nothing of a version, so it is the same beside a draft as beside the active one", () => {
    expect(canvasLine.length).toBe(3)
  })
})

describe('leadWords and REVOKE_WORDS for one who may set', () => {
  const MAY = { run: true, trigger: true }

  it('says the times are changed here, and who else can start it', () => {
    expect(leadWords('trigger.schedule', 4, null, null, MAY)).toBe(
      'Version 4 starts at a schedule trigger, so the times below run it, on the queue. A time is changed here at once, with no new version. "Run now" and the application\'s own code can start it too.',
    )
    expect(leadWords('trigger.schedule', 4, null, null, { run: false, trigger: true })).toBe(
      "Version 4 starts at a schedule trigger, so the times below run it, on the queue. A time is changed here at once, with no new version. The application's own code and the console can start it too.",
    )
    expect(leadWords('trigger.schedule', 4, TIMES_QUEUE, null, MAY)).toBe(
      'Version 4 starts at a schedule trigger. A time is changed here at once, with no new version. "Run now" and the application\'s own code can start it too.',
    )
  })

  it("keeps slice 4's sentence for one who may not set, and a webhook's whatever he may", () => {
    expect(leadWords('trigger.schedule', 4, null, null, { run: true, trigger: false })).toBe(leadWords('trigger.schedule', 4))
    expect(leadWords('trigger.schedule', 4, null, null, { run: false, trigger: false })).toBe(leadWords('trigger.schedule', 4))
    expect(leadWords('trigger.webhook', 2, null, null, MAY)).toBe(leadWords('trigger.webhook', 2))
  })

  it('says a token is deleted here for one who may set', () => {
    expect(REVOKE_WORDS('decide', true)).toBe('A token is shown once, when it is made. Deleting one shuts out whoever holds it, at once.')
    expect(REVOKE_WORDS('decide', false)).toBe(REVOKE_WORDS('decide'))
  })
})

describe('earliestNext', () => {
  const entry = (next: string | null, on = true, fault: string | null = null) => ({ on, next, fault })

  it('is the earliest next time, in milliseconds, of the entries that run, and null with none', () => {
    const early = '2026-12-08T10:05:00Z'

    expect(earliestNext([entry('2026-12-08T11:00:00Z'), entry(early), entry('2026-12-08T09:00:00Z', false), entry('2026-12-08T09:00:00Z', true, 'no'), entry('no date')])).toBe(new Date(early).getTime())
    expect(earliestNext([entry(null), entry(early, false)])).toBeNull()
    expect(earliestNext([])).toBeNull()
  })
})

describe('rereadDelay', () => {
  const now = new Date('2026-12-08T10:00:00Z')
  const at = (seconds: number): string => new Date(now.getTime() + seconds * 1000).toISOString()
  const entry = (next: string | null, on = true, fault: string | null = null) => ({ on, next, fault })

  it('is 90 seconds after the earliest next time of the entries that run', () => {
    expect(rereadDelay([entry(at(900)), entry(at(300)), entry(at(600))], now)).toBe(390_000)
  })

  it('leaves out an entry that is off or cannot be read', () => {
    expect(rereadDelay([entry(at(100), false), entry(at(200), true, 'bad'), entry(at(300))], now)).toBe(390_000)
  })

  it('is 60 seconds at least, for a time in the past or near', () => {
    expect(rereadDelay([entry(at(-3600))], now)).toBe(60_000)
    expect(rereadDelay([entry(at(-90))], now)).toBe(60_000)
    expect(rereadDelay([entry(at(10))], now)).toBe(100_000)
  })

  it('is 2^31 - 1 milliseconds at most, for a time far ahead', () => {
    expect(rereadDelay([entry(at(30 * 86400))], now)).toBe(2 ** 31 - 1)
  })

  it('is null when no entry runs or none has a next time, and ignores a next time that is no date', () => {
    expect(rereadDelay([], now)).toBeNull()
    expect(rereadDelay([entry(at(100), false)], now)).toBeNull()
    expect(rereadDelay([entry(null)], now)).toBeNull()
    expect(rereadDelay([entry('soon')], now)).toBeNull()
  })
})

describe('canvasLine of a record trigger and an event trigger', () => {
  const RECORD = { record: 'orders', on: ['created', 'updated'] }
  const EVENT = { event: 'order-paid' }
  const WATCHES_FIRST = 'Not what the flow listens to now: once a version with this trigger is active, it watches until it is turned on, unless it was turned on before.'
  const listening = (over: Partial<FlowTrigger> = {}) => flow({ kind: 'trigger.record', schedules: [], listener: listenerOf(), ...over })
  const hearing = (over: Partial<FlowTrigger> = {}) => flow({ kind: 'trigger.event', schedules: [], listener: eventListenerOf(), ...over })

  it('warns that a record trigger only watches, with the sentence of it first among the notes', () => {
    // Fails without: canvasLine() answering for the two types.
    expect(canvasLine(listening(), 'trigger.record', 4, RECORD)).toEqual({
      strong: 'orders', code: null, rest: ': created, updated', notes: [WATCHING_WORDS], word: 'Watching only.', warn: true, said: ': created, updated.',
    })
    expect(WATCHING_WORDS).toBe('Watching only: it starts nothing until it is turned on.')
  })

  // Fails without: the mode after the events in `rest`, and its sentence in `said`, for on and for off.
  it('says on and off beside a record, as in the card and as in the panel', () => {
    expect(canvasLine(listening({ listener: listenerOf({ mode: 'on' }) }), 'trigger.record', 4, RECORD)).toEqual({
      strong: 'orders', code: null, rest: ': created, updated, on', notes: [], word: null, warn: false, said: ': created, updated. On.',
    })
    expect(canvasLine(listening({ listener: listenerOf({ mode: 'off' }) }), 'trigger.record', 4, RECORD)).toMatchObject({ rest: ': created, updated, off', said: ': created, updated. Off.' })
  })

  // Fails without: an event's line leaving out the events, with its mode after the source.
  it('says an event with no events of its own', () => {
    expect(canvasLine(hearing({ listener: eventListenerOf({ mode: 'on' }) }), 'trigger.event', 4, EVENT)).toEqual({
      strong: 'order-paid', code: null, rest: ', on', notes: [], word: null, warn: false, said: '. On.',
    })
    expect(canvasLine(hearing(), 'trigger.event', 4, EVENT)).toMatchObject({ rest: '', notes: [WATCHING_WORDS], said: '.' })
  })

  // Fails without: the note's words in the place of the watching sentence while the fields differ, beside the active version alone, of which they speak.
  it('says why the active version cannot be turned on while the fields differ, and that another with the same trigger watches first', () => {
    const note = { words: 'The application now gives other fields of orders than this version was made with: email was added.', names: ['orders', 'email'] }
    const differs = listening({ listener: listenerOf({ fixed: true, note, watched: null, watched_since: null }) })

    expect(canvasLine(differs, 'trigger.record', 4, RECORD, true)).toMatchObject({ word: 'Watching only.', notes: [note.words], warn: true })
    expect(canvasLine(differs, 'trigger.record', 4, RECORD, false)).toMatchObject({ word: 'Watches first.', notes: [WATCHES_FIRST], warn: false })
    expect(canvasLine(listening(), 'trigger.record', 4, RECORD, false)?.word).toBe('Watching only.')
  })

  // Fails without: the line of an off trigger whose fields differ saying anything of watching; it reads off, as any off trigger does.
  it('says off, with nothing of watching, where the trigger is off while the fields differ', () => {
    const off = listening({ listener: listenerOf({ mode: 'off', given: 'off', fixed: true, note: { words: 'The trigger is off.', names: [] }, watched: null, watched_since: null, firings: [], kept: 0 }) })

    expect(canvasLine(off, 'trigger.record', 4, RECORD, true)).toMatchObject({ rest: ': created, updated, off', said: ': created, updated. Off.', notes: [], word: null, warn: false })
  })

  // Fails without: the word of a trigger that watches kept on a host whose queue cannot play its runs; it records there all the same.
  it("says it watches where the host cannot start a run too, and the queue's sentence after that", () => {
    const line = canvasLine(listening({ queue: TRIGGER_QUEUE }), 'trigger.record', 4, RECORD)

    expect(line).toMatchObject({ word: 'Watching only.', notes: [WATCHING_WORDS, TRIGGER_QUEUE] })
  })

  // Fails without: the queue's sentence first among the notes, with its word.
  it('puts the queue first among the notes, with its word, as a schedule does', () => {
    const line = canvasLine(listening({ listener: listenerOf({ mode: 'on' }), queue: TRIGGER_QUEUE }), 'trigger.record', 4, RECORD)

    expect(line).toMatchObject({ notes: [TRIGGER_QUEUE], word: 'Not run here.', warn: true, said: ': created, updated. On.' })
  })

  it("says a node that names another record or other events than the flow listens to by its own words, as one that watches first", () => {
    // Fails without: the comparison of the node's source and events with the listener's.
    const other = canvasLine(listening({ queue: TRIGGER_QUEUE }), 'trigger.record', 4, { record: 'invoices', on: ['deleted'] })

    expect(other).toEqual({ strong: 'invoices', code: null, rest: ': deleted', notes: [WATCHES_FIRST], word: 'Watches first.', warn: false, said: ': deleted.' })
    expect(canvasLine(listening(), 'trigger.record', 4, { record: 'orders', on: ['created'] })?.word).toBe('Watches first.')
    expect(canvasLine(hearing(), 'trigger.event', 4, { event: 'order-shipped' })?.word).toBe('Watches first.')
  })

  // Fails without: what the activation would do said before anything the line knows of the flow as it is now: another trigger, none active, the same events in another order.
  it('says outright that the trigger would be on at once, whatever the flow starts at now', () => {
    const sentence = 'It starts runs as soon as the version is active.'
    const at = (trigger: FlowTrigger, active: number | null) => canvasLine(trigger, 'trigger.record', active, RECORD, false, sentence)
    const line = { strong: 'orders', code: null, rest: ': created, updated', notes: [sentence], word: 'On at once.', warn: true, said: ': created, updated.' }

    for (const now of [listening({ listener: listenerOf({ events: ['deleted'] }) }), listening({ listener: listenerOf({ mode: 'off' }) }), flow({ kind: 'trigger.chat' })]) {
      expect(at(now, 4)).toEqual(line)
    }
    expect(at(flow({ kind: null }), null)).toEqual(line)
  })

  // Fails without: the sentence of a trigger turned off before in the place of the one that watches first, and in no other place.
  it('says that the trigger would be off at once where it would else watch first, and nowhere else', () => {
    const off = 'It is off as soon as the version is active.'
    const other = listening({ listener: listenerOf({ events: ['deleted'] }) })
    const at = (trigger: FlowTrigger, active: number | null, on: string | null = null, drawnIsActive = false) => canvasLine(trigger, 'trigger.record', active, RECORD, drawnIsActive, on, off)

    expect(at(other, 4)).toEqual({ strong: 'orders', code: null, rest: ': created, updated', notes: [off], word: 'Off at once.', warn: false, said: ': created, updated.' })
    expect(canvasLine(other, 'trigger.record', 4, RECORD, false, null)).toMatchObject({ word: 'Watches first.', notes: [WATCHES_FIRST] })
    expect(at(other, 4, 'On.')).toMatchObject({ word: 'On at once.', notes: ['On.'], warn: true })
    expect(at(flow({ kind: 'trigger.chat' }), 4)?.word).toBe('Asleep.')
    expect(at(listening({ listener: listenerOf({ mode: 'off' }) }), 4, null, true)).toMatchObject({ rest: ': created, updated, off', notes: [], word: null })
  })

  // Fails without: the events compared as a set, not as a list.
  it('takes the same events in another order for the same', () => {
    expect(canvasLine(listening(), 'trigger.record', 4, { record: 'orders', on: ['updated', 'created'] })?.word).toBe('Watching only.')
  })

  describe('where the read gives the settings of the active trigger', () => {
    const PAID = { ...RECORD, when: [{ field: 'status', equals: 'paid' }], coalesce_seconds: 30 }
    const on = (config?: Record<string, unknown>) => listening({ listener: listenerOf({ mode: 'on', config }) })

    // Fails without: the node's whole settings compared with the active trigger's, where the read gives them.
    it.each([
      ['adds a condition', RECORD, { ...RECORD, when: PAID.when }],
      ['takes the conditions away', PAID, { ...RECORD, coalesce_seconds: 30 }],
      ['names another value', PAID, { ...PAID, when: [{ field: 'status', equals: 'sent' }] }],
      ['changes the window', PAID, { ...PAID, coalesce_seconds: 60 }],
      ['lists the events in another order', RECORD, { ...RECORD, on: ['updated', 'created'] }],
    ])('says that a node that %s watches first, and no mode', (_, active, drawn) => {
      for (const drawnIsActive of [true, false]) {
        expect(canvasLine(on(active), 'trigger.record', 4, drawn, drawnIsActive)).toMatchObject({ rest: `: ${drawn.on.join(', ')}`, said: `: ${drawn.on.join(', ')}.`, word: 'Watches first.', notes: [WATCHES_FIRST], warn: false })
      }
    })

    // Fails without: the order of the keys left out of the comparison; PHP and a form may write them otherwise.
    it('says the mode beside a node with the same settings, whatever the order of their keys', () => {
      const same = { coalesce_seconds: 30, when: [{ equals: 'paid', field: 'status' }], on: ['created', 'updated'], record: 'orders' }

      expect(canvasLine(on(PAID), 'trigger.record', 4, same)).toMatchObject({ rest: ': created, updated, on', said: ': created, updated. On.', word: null })
    })

    // Fails without: an event's settings compared as a record's are.
    it("compares an event's settings too", () => {
      const raised = hearing({ listener: eventListenerOf({ mode: 'on', config: EVENT }) })

      expect(canvasLine(raised, 'trigger.event', 4, { ...EVENT, coalesce_seconds: 5 })?.word).toBe('Watches first.')
      expect(canvasLine(raised, 'trigger.event', 4, EVENT)?.rest).toBe(', on')
    })

    // Fails without: the sentences of an activation kept in their places beside a node whose conditions differ, and "Asleep." too.
    it('keeps the places of the other words', () => {
      const at = (trigger: FlowTrigger, onAtOnce: string | null, offAtOnce: string | null) => canvasLine(trigger, 'trigger.record', 4, PAID, false, onAtOnce, offAtOnce)?.word

      expect([at(on(RECORD), 'On.', null), at(on(RECORD), null, 'Off.'), at(flow({ kind: 'trigger.chat' }), null, 'Off.')]).toEqual(['On at once.', 'Off at once.', 'Asleep.'])
      expect(canvasLine(on(PAID), 'trigger.record', 4, PAID, false, null, 'Off.')?.rest).toBe(': created, updated, on')
    })

    // Fails without: an answer without the settings compared by the source and the events alone.
    it('compares the source and the events alone where the read gives no settings', () => {
      expect(canvasLine(on(), 'trigger.record', 4, PAID)).toMatchObject({ rest: ': created, updated, on', word: null })
    })
  })

  // Fails without: the line of a node that names nothing: `Not set`, and watching first.
  it('says Not set for a node that names nothing, and that the flow listens to something else first', () => {
    expect(canvasLine(listening(), 'trigger.record', 4, {})).toMatchObject({ strong: 'Not set', rest: '', word: 'Watches first.', said: '.' })
    expect(canvasLine(hearing(), 'trigger.event', 4)).toMatchObject({ strong: 'Not set', word: 'Watches first.' })
    // Fails without: the one reader of a trigger node, shared with its card, for which events of no record are none.
    expect(canvasLine(listening(), 'trigger.record', 4, { on: ['created'] })).toMatchObject({ strong: 'Not set', rest: '' })
  })

  it('says only its own source and events where the flow gives no listener', () => {
    // Fails without: the case in which the flow's kind is the node's but no mode is known.
    for (const none of [null, undefined]) {
      expect(canvasLine(listening({ listener: none }), 'trigger.record', 4, RECORD)).toEqual({
        strong: 'orders', code: null, rest: ': created, updated', notes: [], word: null, warn: false, said: ': created, updated.',
      })
    }
  })

  // Fails without: asleepWords() naming a record's event and an event for their own types.
  it('says asleep where the flow is started otherwise, by the words of the kind', () => {
    expect(canvasLine(flow({ kind: 'trigger.chat' }), 'trigger.record', 4, RECORD)).toEqual({
      strong: 'orders', code: null, rest: ': created, updated', notes: ["Asleep: the active version does not start at a record's event."], word: 'Asleep.', warn: true, said: ': created, updated.',
    })
    expect(canvasLine(flow({ kind: 'trigger.record' }), 'trigger.event', 4, EVENT)?.notes).toEqual(['Asleep: the active version does not start at an event.'])
    expect(canvasLine(flow({ kind: null }), 'trigger.event', null, EVENT)?.notes).toEqual(['Asleep: the flow has no active version.'])
  })

  // Fails without: canvasLine() answering for a flow trigger as for a record's: its flow and endings, the mode, and its own words asleep.
  it("says a flow trigger's flow and endings, the mode, and that the flow is started otherwise", () => {
    const ENDED = { flow: 'order-follow-up', on: ['failed', 'done'] }
    const waiting = flow({ kind: 'trigger.flow', schedules: [], listener: listenerOf({ source: 'order-follow-up', events: ['done', 'failed'], config: ENDED, mode: 'on' }) })

    expect(canvasLine(waiting, 'trigger.flow', 4, ENDED)).toMatchObject({ strong: 'order-follow-up', rest: ': done, failed, on', word: null, said: ': done, failed. On.' })
    expect(canvasLine(flow({ kind: 'trigger.chat' }), 'trigger.flow', 4, ENDED)?.notes).toEqual(["Asleep: the active version does not start at the end of a flow's run."])
  })
})

describe('of a mail trigger', () => {
  const takes = { version: 4, trigger: 'trigger.mail', source: 'support', on: [], named: [], fields: null }

  // Fails without: a mail trigger is read as one that listens to nothing.
  it("reads a mail trigger's kind and source", () => {
    expect(startOf(takes)).toMatchObject({ kind: 'mail', name: 'support' })
    expect(listensTo('trigger.mail', { mailbox: 'support', on: ['done'] })).toEqual({ source: 'support', events: [] })
  })

  // Fails without: the box and the canvas know no words for a mail trigger.
  it('says a flow is started by a mail', () => {
    expect(startedHeading('trigger.mail', 4)).toEqual({ text: `${P}: by a mail`, code: null })
    expect(canvasLine(flow({ kind: 'trigger.record', schedules: [] }), 'trigger.mail', 4, { mailbox: 'support' })?.notes).toEqual(['Asleep: the active version does not start at a mail.'])
  })
})
