import { describe, expect, it } from 'vitest'
import { recentLine, changeRows } from './fences/words'
import { callsWords, gaveWords, sinceWords, takenRows, takesWords, toolName, toolOutcome } from './offers'
import { offered } from './offers/fixture'
import type { InputTakes } from './types'
import { NO_ANSWERS } from './testing'

const takes = (over: Partial<InputTakes>): InputTakes => ({ version: 2, trigger: 'trigger.manual', source: null, on: [], named: [], fields: null, ...over })
const topic = { name: 'topic', type: 'string', required: true }

describe('what a tool takes', () => {
  // Fails without: the rows of each kind of start, those of a version and of an event that name no field among them.
  it.each<[string, InputTakes, string]>([
    ['its fields', takes({ fields: [topic, { name: 'language', type: 'string', one_of: ['en', 'lt'] }] }), 'Takes topic and language. Gives a text.'],
    ['a text where it names none', takes({}), 'Takes text. Gives a text.'],
    ['a record', takes({ trigger: 'trigger.record', source: 'orders', on: ['created'], named: [] }), 'Takes event, key, fields and changed. Gives a text.'],
    ['an event that names no field', takes({ trigger: 'trigger.event', source: 'paid' }), 'Takes fields. Gives a text.'],
  ])('says %s', (_, taken, said) => {
    expect(takesWords(taken)).toBe(said)
  })

  // Fails without: a text that a chat alone requires.
  it('requires the one text of a chat alone', () => {
    expect(['trigger.manual', 'trigger.chat'].map((trigger) => takenRows(takes({ trigger }))![0]!.required)).toEqual([false, true])
  })

  // Fails without: named fields that no row can draw told from a version that names none.
  it('names nothing for fields it cannot draw', () => {
    const undrawn = takes({ fields: [{ name: 'topic', type: 'colour' }] })

    expect([takenRows(undrawn), takesWords(undrawn)]).toEqual([null, 'Gives a text.'])
  })

  // Fails without: a flow with no version, of which nothing is known.
  it('names nothing for a flow with no version', () => {
    expect([takenRows(null), takesWords(null)]).toEqual([[], 'Gives a text.'])
  })
})

describe('the sentences of an offer', () => {
  // Fails without: the slug made small, with an underscore for each character a tool's name cannot hold.
  it('starts the name with the slug', () => {
    expect(toolName('Morning-Stories.v2')).toBe('morning_stories_v2')
  })

  // Fails without: the sentence with nobody named.
  it('says since when, and by whom where one is named', () => {
    expect(sinceWords(offered.offer!)).toBe('Offered since 30 Dec 2026, by Ona.')
    expect(sinceWords({ ...offered.offer!, by: null })).toBe('Offered since 30 Dec 2026.')
  })

  // Fails without: the sentence for none, and one call in the singular.
  it.each([
    [0, 'No outside agent called it in the last 24 hours.'],
    [1, 'Outside agents called it 1 time in the last 24 hours.'],
    [1400, 'Outside agents called it 1,400 times in the last 24 hours.'],
  ])('counts %i calls', (calls, said) => {
    expect(callsWords(calls)).toBe(said)
  })

  // Fails without: the server's own wait in the sentence, and the other sentence where it does not wait.
  it('says what a run that has not ended gives', () => {
    expect(gaveWords(20)).toBe('A run that has not ended within 20 s gives its number and its status, and the agent can ask for it again.')
    expect(gaveWords(0)).toBe('A run gives its number and its status at once, and the agent asks for what it gave.')
  })
})

describe('what the answer of a saved tool means', () => {
  // Fails without: the sentences of a 422 under their fields.
  it('puts the problems of a field under it, with no alert', () => {
    expect(toolOutcome(422, { problems: { name: ['Another flow is offered as a.'], text: [] } })).toEqual({
      done: false, stale: false, readAgain: false, alert: null, problems: { name: ['Another flow is offered as a.'], text: [] },
    })
  })

  // Fails without: a refusal that names no field said as the alert, the application's sentences with it.
  it.each([
    [{ message: 'The application refused it.', problems: { application: ['Not today.'] } }, 'The application refused it. Not today.'],
    [{ problems: { stamp: ['stamp must be text'] } }, 'stamp must be text'],
    [null, 'The tool could not be saved.'],
  ])('says a refusal of no field: %j', (body, alert) => {
    expect(toolOutcome(422, body)).toMatchObject({ done: false, alert, problems: { name: [], text: [] } })
  })

  // Fails without: each refusal's own words, and only no answer read again.
  it.each<readonly [number, string, boolean]>([
    [403, 'You may not offer a flow or change its tool.', false],
    [409, 'The tool of this flow has been changed since the page read it: read it again.', false],
    [419, 'Your session has ended: reload the page to save.', false],
    [404, 'The flow is no longer here.', false],
    [400, 'The tool could not be saved.', false],
    ...NO_ANSWERS.map(([status]) => [status, 'No answer came: the tool may have been saved. Reload the page to see it.', true] as const),
  ])('says a %i', (status, alert, readAgain) => {
    expect(toolOutcome(status, null)).toMatchObject({ done: false, stale: status === 409, readAgain, alert })
  })
})

describe('the changes of an offer', () => {
  const was = offered.offer!
  const change = (from: unknown, to: unknown) => ({ id: 1, at: null, actor: null, via: 'dashboard', changes: [{ key: 'tool', was: from, became: to }] })
  const NAME = 'Tool for outside agents'
  const TEXT = 'What the tool does'

  // Fails without: the rows and the phrase of an offer made, taken away, renamed and worded anew.
  it.each([
    ['made', null, was, [[NAME, 'None', was.name], [TEXT, 'None', was.text]], 'the tool, offered as morning_stories.'],
    ['ended', was, null, [[NAME, was.name, 'None'], [TEXT, was.text, 'None']], 'the tool, no longer offered.'],
    ['renamed', was, { ...was, name: 'stories_digest' }, [[NAME, was.name, 'stories_digest']], 'the tool, renamed to stories_digest.'],
    ['worded anew', was, { ...was, text: 'New.' }, [[TEXT, was.text, 'New.']], 'the tool, its text changed.'],
  ])('says one %s', (_, from, to, rows, line) => {
    const one = change(from, to) as Parameters<typeof recentLine>[0]

    expect(changeRows(one).map((row) => [row.setting, row.was, row.became])).toEqual(rows)
    expect(recentLine(one)).toBe(line)
  })

  // Fails without: a stored value of another shape shown as its JSON.
  it('shows what is no offer as it is stored', () => {
    expect(changeRows(change('x', was) as Parameters<typeof changeRows>[0])).toEqual([{ setting: 'tool', was: '"x"', became: JSON.stringify(was) }])
  })
})
