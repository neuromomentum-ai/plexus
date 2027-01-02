import { describe, expect, it } from 'vitest'
import { REGISTRY } from '../components/testing'
import { failureFieldsOf, fieldsOf, sectionsOf } from '../registry'
import type { Field, GraphEdge, Section } from '../types'
import {
  cardLines, cardRows, connectionsLine, failureLine, groupLine, modelOf, SHARED_GROUPS, type CardStep, wholeCardLines,
} from './said'
import { NOT_SET } from '../plain'

type Config = Record<string, unknown>

const section = (type: string, name: string): Section => sectionsOf(REGISTRY, type).find((one) => one.name === name)!
const fieldsIn = (type: string, name: string): Field[] =>
  fieldsOf(REGISTRY, type).filter((field) => field.section === name)

/** The line of a built type's group, as the fixture's registry gives it, or with none of what holds when empty. */
const lineOf = (type: string) => (name: string, config: Config = {}): string | null =>
  groupLine({ type, config }, section(type, name), fieldsIn(type, name))
const bare = (type: string) => (name: string, config: Config = {}): string | null =>
  groupLine({ type, config }, section(type, name), fieldsIn(type, name).map(({ when_empty: _, ...field }) => field))

describe('the lines of an agent', () => {
  const of = lineOf('agent')

  // Fails without: the lines of an agent's groups, read from its settings and from when_empty.
  it('says what an agent holds', () => {
    expect(of('asked')).toBe('No instructions yet')
    const instructions = 'Write a summary of the article\n in three sentences.'

    expect(of('asked', { instructions })).toBe('Write a summary of the article in three sentences.')
    expect(of('model')).toBe("The provider's default model")
    expect(of('model', { model: 'demo-model' })).toBe('demo-model')
    expect(of('sources')).toBe('None ticked')
    expect(of('turns')).toBe('The thread, 1 turn')
    expect(of('answer')).toBe('A text')
  })

  // Fails without: the ticked names in the order of the fields, a skill given at once named once.
  it('names what is ticked', () => {
    const skills = ['plain-words']
    const config = { tools: ['search', 'send_message'], knowledge: ['handbook'], skills, preload: skills }

    expect(of('sources', config)).toBe('handbook, search, send_message, plain-words')
    expect(of('sources', { tools: [], knowledge: {} })).toBe('None ticked')
  })

  // Fails without: the history's words and a plural of turns, from the stored values.
  it('says how much it remembers and how often it acts', () => {
    expect(of('turns', { history: 'none', max_steps: 3 })).toBe('No history, 3 turns')
    expect(of('turns', { history: 'recent', max_steps: 3 })).toBe('recent, 3 turns')
    expect(of('turns', { history: 'thread' })).toBe('The thread, 1 turn')
  })

  // Fails without: the names of a structured answer's fields and a port for each ticked case.
  it('says the form of the answer and its ports', () => {
    const titles = { type: 'array', items: { type: 'string' } }
    const output = { type: 'object', properties: { stars: { type: 'integer' }, titles } }

    expect(of('answer', { output })).toBe('Fields: stars, titles')
    expect(of('answer', { output, stops: ['refused'] })).toBe('Fields: stars, titles, a port for refused')
    expect(of('answer', { stops: ['cut'] })).toBe('A text, a port for cut')
    expect(of('answer', { stops: ['cut', 'refused'] })).toBe('A text, a port for refused and a port for cut')
  })

  // Fails without: an empty object read as nothing set, as a config leaves it out.
  it('reads an empty object as nothing set', () => {
    expect(of('asked', { instructions: {} })).toBe('No instructions yet')
    expect(of('model', { model: {} })).toBe("The provider's default model")
  })

  // Fails without: stops read as the form reads them, from a list alone.
  it('ticks no case where the stops are no list', () => {
    expect(of('answer', { stops: { first: 'refused' } })).toBe('A text')
  })

  // Fails without: white space judged as PHP's trim judges it, which keeps a no-break space.
  it('reads a no-break space as a text the run is given', () => {
    expect(of('asked', { instructions: '\u00a0' })).not.toBe('No instructions yet')
    expect(of('asked', { instructions: ' \n\t ' })).toBe('No instructions yet')
  })

  // Fails without: a line that leaves out what holds when a field is empty, where the registry does not say.
  it('guesses nothing without when_empty', () => {
    expect(bare('agent')('turns')).toBeNull()
    expect(bare('agent')('turns', { max_steps: 3 })).toBeNull()
    expect(groupLine({ type: 'agent', config: {} }, section('agent', 'turns'), [])).toBeNull()
  })
})

describe('the lines of a judge', () => {
  const of = lineOf('judge')

  // Fails without: the rubric, the model and the knowledge of a judge said as an agent's are.
  it('says what a judge checks and reads', () => {
    expect(of('checks')).toBe('No rubric yet')
    expect(of('checks', { rubric: 'The reply is short and polite.' })).toBe('The reply is short and polite.')
    expect(of('model')).toBe("The provider's default model")
    expect(of('model', { model: 'demo-model' })).toBe('demo-model')
    expect(of('knowledge')).toBe('None ticked')
    expect(of('knowledge', { knowledge: ['handbook', 'faq'], tools: ['search'] })).toBe('handbook, faq')
  })

  // Fails without: how often a failed reply goes back and which agent is told.
  it('says what happens when the reply fails', () => {
    expect(of('reply')).toBe('Goes back once, no agent is told')
    expect(of('reply', { retries: 0 })).toBe('Never goes back, no agent is told')
    expect(of('reply', { retries: 2 })).toBe('Goes back twice, no agent is told')
    expect(of('reply', { retries: 3, feedback_for: 'summarize' })).toBe('Goes back 3 times, summarize is told')
    expect(bare('judge')('reply')).toBeNull()
  })

  // Fails without: no agent named where no reply goes back, so none is told.
  it('says no agent is told where the reply never goes back', () => {
    expect(of('reply', { retries: 0, feedback_for: 'summarize' })).toBe('Never goes back, no agent is told')
  })
})

describe('the lines of a classifier', () => {
  const of = lineOf('classify')

  // Fails without: the classes' names in the order the form has them, the model and the knowledge of a classifier.
  it('says what it sorts by and reads', () => {
    expect(of('sorts')).toBe('No class yet')
    const classes = { urgency: { labels: {} }, topic: { labels: {} } }

    expect(of('sorts', { classes })).toBe('Sorts by: topic, urgency')
    expect(of('model')).toBe("The provider's default model")
    expect(of('knowledge', { knowledge: ['handbook'] })).toBe('handbook')
  })

  // Fails without: the instructions followed by the history's words, or their absence said.
  it('says what it is told and what it sees', () => {
    expect(of('instructions')).toBe('No instructions of your own, no history')
    expect(of('instructions', { instructions: 'Sort by tone', history: 'thread' })).toBe('Sort by tone, the thread')
    expect(of('instructions', { history: 'recent' })).toBe('No instructions of your own, recent')
    expect(bare('classify')('instructions')).toBe('No instructions of your own')
    expect(bare('classify')('instructions', { instructions: 'Sort by tone' })).toBe('Sort by tone')
  })

  // Fails without: the full stop of the instructions left off before the comma and the history's own words.
  it('joins the history to instructions that end with a full stop', () => {
    expect(of('instructions', { instructions: 'Sort politely.\n' })).toBe('Sort politely, no history')
    expect(of('instructions', { instructions: 'Sort politely.', history: 'recent' })).toBe('Sort politely, recent')
    expect(of('instructions', { instructions: 'Which is it?', history: 'thread' })).toBe('Which is it?, the thread')
    expect(bare('classify')('instructions', { instructions: 'Sort politely.' })).toBe('Sort politely.')
  })
})

describe('the line of a group of a host\'s type', () => {
  const says = 'What is stamped and how often.'
  const mark: Section = { name: 'mark', title: 'The mark', says, when_empty: 'No mark' }
  const fields: Field[] = [
    { key: 'mark', label: 'Mark', kind: 'text', section: 'mark' },
    { key: 'times', label: 'Times', kind: 'number', section: 'mark', when_empty: 2 },
    { key: 'ink', label: 'Ink', kind: 'choice', options: { red: 'Red ink' }, section: 'mark' },
    { key: 'on', label: 'On', kind: 'names', options: ['top', 'foot'], section: 'mark' },
  ]
  const of = (config: Config, group: Section = mark) => groupLine({ type: 'host.grouped', config }, group, fields)

  // Fails without: the words of a host's fields that are set, in the order of the form.
  it('names the values that are set', () => {
    expect(of({ times: 3, mark: 'DRAFT' })).toBe('DRAFT, 3')
    expect(of({ ink: 'red', on: ['top', 'foot'] })).toBe('Red ink, top, foot')
    expect(of({ mark: 'two\n  lines', on: [] })).toBe('two lines')
  })

  // Fails without: a toggle that is on, and a value no line has words for, said by the field's label; one off left out.
  it('says by its label a toggle that is on and a value one line has no words for', () => {
    const form: Field[] = [
      { key: 'loud', label: 'Loud', kind: 'toggle', section: 'mark' },
      { key: 'quiet', label: 'Quiet', kind: 'toggle', section: 'mark' },
      { key: 'reply', label: 'Reply, in parts', kind: 'group', section: 'mark', fields: [] },
      { key: 'steps', label: 'Steps', kind: 'rows', section: 'mark', fields: [] },
    ]
    const said = (config: Config) => groupLine({ type: 'host.grouped', config }, mark, form)

    expect(said({ loud: true, quiet: false, reply: { text: 'Hi.' }, steps: [{ to: 'a' }] })).toBe('Loud, Reply, Steps')
    expect(said({ quiet: false, steps: [] })).toBe('No mark')
  })

  // Fails without: the group's own words where no field is set, and no line where it has none.
  it('says the group\'s own words with nothing set', () => {
    expect(of({})).toBe('No mark')
    expect(of({ mark: '' })).toBe('No mark')
    expect(of({}, { name: 'mark', title: 'The mark', says: 'What is stamped.' })).toBeNull()
  })

  // Fails without: a built type looked up by its own names alone.
  it('takes no type for a built one by an inherited name', () => {
    expect(groupLine({ type: 'constructor', config: { mark: 'x' } }, mark, fields)).toBe('x')
  })
})

describe('the two shared groups', () => {
  const FAILURE = failureFieldsOf(REGISTRY, 'agent')

  // Fails without: the line of what a failed step does, for every type.
  it('says what a failed step does', () => {
    expect(failureLine({}, FAILURE)).toBe('Not tried again, ends the run as failed')
    expect(failureLine({ on_failure: 'error' }, FAILURE)).toBe('Not tried again, then leaves by error')
    expect(failureLine({ try_again: 1 }, FAILURE)).toBe('Tried once more, ends the run as failed')
    expect(failureLine({ try_again: 2, on_failure: 'error' }, FAILURE)).toBe('Tried twice more, then leaves by error')
    expect(failureLine({ try_again: 3 }, FAILURE)).toBe('Tried 3 times more, ends the run as failed')
  })

  // Fails without: a number of tries the run does not take read as none.
  it('counts no try the run does not make', () => {
    expect(failureLine({ try_again: 4 }, FAILURE)).toBe('Not tried again, ends the run as failed')
    expect(failureLine({ try_again: '2' }, FAILURE)).toBe('Not tried again, ends the run as failed')
  })

  // Fails without: the whole line for a type that can be tried again and cannot leave by the port error.
  it('says a run ends as failed where a step is tried again and has no Then', () => {
    const again = FAILURE.filter((field) => field.key === 'try_again')

    expect(failureLine({ try_again: 1, on_failure: 'error' }, again)).toBe('Tried once more, ends the run as failed')
  })

  // Fails without: the short line of a type that cannot be tried again, and none for a type with neither setting.
  it('says only where a failed step leaves a run that is not tried again', () => {
    const then = failureFieldsOf(REGISTRY, 'guard')

    expect(failureLine({}, then)).toBe('Ends the run as failed')
    expect(failureLine({ on_failure: 'error' }, then)).toBe('Leaves by error')
    expect(failureLine({}, [])).toBeNull()
  })

  // Fails without: each port and where it leads, for every type.
  it('says where each port leads', () => {
    const edges: GraphEdge[] = [
      { from: 'summarize', port: 'out', to: 'publish' },
      { from: 'summarize', port: 'error', to: 'notify' },
    ]

    expect(connectionsLine({ id: 'summarize', ports: ['out', 'error'] }, edges)).toBe('out to publish, error to notify')
    expect(connectionsLine({ id: 'publish', ports: ['out'] }, edges)).toBe('out leads nowhere')
    expect(connectionsLine({ id: 'answer', ports: [] }, edges)).toBeNull()
  })

  // Fails without: the titles and sentences of the two shared groups.
  it('names the two groups and says what each holds', () => {
    expect(SHARED_GROUPS).toEqual({
      failure: { title: 'When this step fails', says: 'What the run does when this step cannot finish.' },
      connections: {
        title: 'Name and connections',
        says: "The step's name in the flow, where each port leads, and which values of the run it reads.",
      },
    })
  })
})

const step = (type: string, config: Record<string, unknown> = {}, more: Partial<CardStep> = {}): CardStep => ({ type, known: true, calls_model: false, config, call: undefined, ...more })
const words = (card: CardStep) => cardLines(card, REGISTRY).map((line) => line.words)

const called = { node: 'a', flow: { slug: 'b', name: 'B' }, version: { number: 2, hash: 'abc' }, active: { number: 3, hash: 'def' }, behind: true }
const SET: Record<string, Record<string, unknown>> = {
  agent: { instructions: 'Write a summary.', model: 'demo-model', tools: ['search'], skills: ['house-style'] },
  judge: { rubric: 'Is it short?', model: 'demo-model' },
  classify: { classes: { topic: 'Of a topic', urgency: 'Of urgency' }, model: 'demo-model' },
  tool: { tool: 'send_message', arguments: { text: '{{ nodes.summarize.text }}', to: 'ops', extra: 'kept' } },
  condition: { cases: [{ port: 'declined', path: 'nodes.decide.structured.kind', equals: 'decline' }, { port: 'long', path: 'last.text', matches: '.{80}' }, { port: 'topic', path: 'input.topic', exists: false }, { port: 'four', path: 'input.a', equals: 1 }] },
  guard: { use: 'redact', text: '{{ nodes.writer.text }}' },
  approval: { question: 'Publish this?', limit: '2 hours' },
  delay: { for: '5 minutes' },
  subflow: { flow: 'b', input: { order: { path: 'input.order' }, note: { value: 'x' } } },
  transform: { values: ['translations', 'count', 'headline'].map((name) => ({ name, from: '' })) },
  foreach: { list: 'nodes.pick_news.structured.stories', at_most: 20, item_fails: 'skip' },
  output: { text: 'Done: {{ last.text }}', data: { stars: '{{ nodes.rate.structured.stars }}' } },
  fail: { message: 'No news today' },
  'trigger.manual': { input: [{ name: 'topic', type: 'string' }, { name: 'language', type: 'string' }] },
  'trigger.chat': { input: [{ name: 'language', type: 'string' }] },
  'trigger.schedule': { input: [{ name: 'day', type: 'string' }] },
  'trigger.webhook': { input: [{ name: 'order', type: 'number' }] },
  'trigger.record': { record: 'order', on: ['created'] },
  'trigger.event': { event: 'order-paid' },
  'trigger.flow': { flow: 'news', on: ['done'] },
  'trigger.mail': { mailbox: 'support' },
}
const EVERY_BUILT_STEP: CardStep[] = REGISTRY.nodes.flatMap(({ type }) => [step(type), step(type, SET[type] ?? {}, type === 'subflow' ? { call: called } : {})])

describe('cardLines', () => {
  // Fails without: the lines of an agent's card, read from its settings.
  it('says an agent in two lines, and in three where it may use something', () => {
    expect(words(step('agent', {}, { calls_model: true }))).toEqual(['No instructions yet', "The provider's default model"])
    expect(words(step('agent', SET.agent, { calls_model: true }))).toEqual(['Write a summary.', 'demo-model', 'Can use: search, house-style'])
  })

  // Fails without: the built first line of a type that is not registered, of a sub-flow and of a listening trigger kept.
  it('keeps the lines a card had', () => {
    expect(words(step('host.gone', {}, { known: false }))).toEqual(['not registered here'])
    expect(words(step('trigger.record', { record: 'order', on: ['created'] }))).toEqual(['order: created'])
    expect(words(step('host.plain', { model: 'demo-model' }, { calls_model: true }))).toEqual(['demo-model'])
    expect(words(step('host.plain', { model: 'demo-model' }))).toEqual([])
  })

  // Fails without: a count of lines that never asks the registry, and never passes three.
  it('counts the same lines with the registry and without', () => {
    for (const card of EVERY_BUILT_STEP) {
      expect(cardLines(card, null), card.type).toHaveLength(cardLines(card, REGISTRY).length)
      expect(cardRows(card)).toBe(cardLines(card, REGISTRY).length)
      expect(cardRows(card)).toBeLessThanOrEqual(3)
    }
  })

  // Fails without: words that hold whatever the limit is, where the registry is not there to tell it.
  it('says what holds without when_empty, and keeps the line', () => {
    expect(cardLines(step('approval', { question: 'Publish this?' }), null).map((line) => line.words)).toEqual(['Publish this?', 'Waits for an answer'])
    expect(words(step('approval', { question: 'Publish this?' }))).toEqual(['Publish this?', 'Waits up to 3 days for an answer'])
    expect(cardLines(step('foreach', { item_fails: 'skip' }), null)[1]!.words).toBe('One item at a time, a failed item is skipped')
  })

  // Fails without: the texts that are sent as written shown as written, braces and all.
  it('shows a text that is no template as it is stored', () => {
    const stored = 'Publish {{ input.title }}?'

    expect(words(step('approval', { question: stored }))[0]).toBe(stored)
    expect(words(step('agent', { instructions: stored }))[0]).toBe(stored)
    expect(words(step('judge', { rubric: stored }))[0]).toBe(stored)
    expect(words(step('output', { text: stored }))[0]).toBe('Publish input › title?')
  })

  // Fails without: the text a chat's run always takes, before the fields its trigger names.
  it('says the text of a chat beside the fields it names', () => {
    const input = [{ name: 'language', type: 'string' }]

    expect(words(step('trigger.chat', { input }))).toEqual(['Takes: text, language'])
    expect(words(step('trigger.manual', { input }))).toEqual(['Takes: language'])
  })

  // Fails without: the judge's and the classifier's lines.
  it('says a judge and a classifier', () => {
    expect(words(step('judge'))).toEqual(['No rubric yet', "The provider's default model"])
    expect(words(step('judge', SET.judge))).toEqual(['Is it short?', 'demo-model'])
    expect(words(step('classify'))).toEqual(['No class yet', "The provider's default model"])
    expect(words(step('classify', SET.classify))).toEqual(['Sorts by: topic, urgency', 'demo-model'])
  })

  // Fails without: a tool's name and its first two arguments, a value read from the run as the form says it.
  it('says a tool and its first two arguments', () => {
    expect(words(step('tool'))).toEqual(['No tool chosen'])
    expect(words(step('tool', SET.tool))).toEqual(['send_message', 'text: summarize › text', 'to: ops'])
  })

  // Fails without: a list and a group filled by hand said in words on a tool's card.
  it('says a list and a group a tool is given', () => {
    expect(words(step('tool', { tool: 'find_orders', arguments: { tags: { value: ['late', 'paid'] }, placed: { fields: { from: '{{ input.from }}', days: '7' } } } }))).toEqual([
      'find_orders',
      'tags: late, paid',
      'placed: from input › from, days 7',
    ])
  })

  // Fails without: a condition's first three cases, each by how it compares.
  it('says a condition by its first three cases', () => {
    expect(words(step('condition'))).toEqual([])
    expect(words(step('condition', SET.condition))).toEqual(['declined: decide › structured › kind is decline', 'long: the step before › text matches the pattern .{80}', 'topic: input › topic is not there'])
    expect(words(step('condition', { cases: [{ port: 'a', path: 'input.ok', in: [true, 'no'] }, { port: 'b', path: '', equals: '' }] }))).toEqual(['a: input › ok is one of Yes, no', 'b: Not set is ""'])
  })

  // Fails without: the guard's name and the text it guards.
  it('says a guard', () => {
    expect(words(step('guard'))).toEqual(['No guard chosen'])
    expect(words(step('guard', SET.guard))).toEqual(['redact', 'writer › text'])
  })

  // Fails without: an approval's question and how long it waits, and a delay's time.
  it('says an approval and a delay', () => {
    expect(words(step('approval'))).toEqual(['No question yet', 'Waits up to 3 days for an answer'])
    expect(words(step('approval', SET.approval))).toEqual(['Publish this?', 'Waits up to 2 hours for an answer'])
    expect(words(step('delay'))).toEqual([])
    expect(words(step('delay', SET.delay))).toEqual(['Waits 5 minutes'])
  })

  // Fails without: the call line of a sub-flow with its warning, and what it is given.
  it('says a sub-flow under its call line', () => {
    expect(cardLines(step('subflow', SET.subflow, { call: called }), REGISTRY)).toEqual([{ words: 'b, version 2 (3 is active)', warns: true }, { words: 'Given: order, note' }])
    expect(words(step('subflow'))).toEqual(['Not set'])
  })

  // Fails without: the names a Transform gives and the list and bound of a loop.
  it('says a transform and a loop', () => {
    expect(words(step('transform'))).toEqual([])
    expect(words(step('transform', SET.transform))).toEqual(['Gives: translations, count, headline'])
    expect(words(step('foreach'))).toEqual(['For each of a list not chosen yet', 'At most 20'])
    expect(words(step('foreach', SET.foreach))).toEqual(['For each of pick_news › structured › stories', 'At most 20, a failed item is skipped'])
  })

  // Fails without: the text of an output with its other values, and the message of a failed end.
  it('says an output and an end as failed', () => {
    expect(words(step('output'))).toEqual([])
    expect(words(step('output', SET.output))).toEqual(['Done: the step before › text', 'Also gives: stars'])
    expect(words(step('fail'))).toEqual(['No message yet'])
    expect(words(step('fail', SET.fail))).toEqual(['No news today'])
  })

  // Fails without: the fields a run started by hand, chat, schedule or webhook takes.
  it('says what a trigger takes', () => {
    expect(words(step('trigger.manual', SET['trigger.manual']))).toEqual(['Takes: topic, language'])
    for (const type of ['trigger.manual', 'trigger.chat', 'trigger.schedule', 'trigger.webhook']) {
      expect(words(step(type))).toEqual(['Takes a text'])
    }
    expect(words(step('trigger.mail', { mailbox: '' }))).toEqual(['Not set'])
    expect(words(step('trigger.flow', { flow: 'order-follow-up', on: ['failed', 'done'] }))).toEqual(['order-follow-up: done, failed'])
    expect(words(step('trigger.record', { record: 'orders', on: [] }))).toEqual(['orders'])
    expect(words(step('trigger.event', { event: 4 }))).toEqual(['Not set'])
  })

  // Fails without: a line of several lines of text put on one row, cut by the card and not by its breaks.
  it('puts a text on one row', () => {
    expect(words(step('fail', { message: '  No\n\nnews\ttoday  ' }))).toEqual(['No news today'])
  })

  // Fails without: the model of a step that calls one, and none for one that does not or names no text.
  it('reads the model of a node that calls one', () => {
    expect(modelOf({ calls_model: true, config: { model: 'm' } })).toBe('m')
    expect([modelOf({ calls_model: true, config: { model: ['x'] } }), modelOf({ calls_model: false, config: { model: 'm' } })]).toEqual([null, null])
  })
})

describe("what a card's line holds of a long text", () => {
  const step = (type: string, config: Record<string, unknown>): CardStep => ({ type, known: true, calls_model: false, config })
  const words = (one: CardStep): string[] => cardLines(one, null).map((line) => line.words)
  const long = 'word '.repeat(100)

  // Fails without: a line's words cut at 120 characters and ended with "…", and the whole of them kept for the title.
  it('is cut at 120 characters, and whole for the title', () => {
    const agent = step('agent', { instructions: long })

    expect(words(agent)[0]).toBe(`${long.slice(0, 120)}…`)
    expect(wholeCardLines(agent, null)[0]!.words).toBe(long.trim())
  })

  // Fails without: the cut made before white space is worked on.
  it('is cut before white space is put on one row', () => {
    expect(words(step('fail', { message: `a${' '.repeat(200)}b` }))).toEqual(['a …'])
  })

  // Fails without: the cut made before a stored path is said in words.
  it('says no path that begins past the cut', () => {
    const text = `${'x'.repeat(119)} {{ nodes.answer.text }}`

    expect(words(step('output', { text }))[0]).toBe(`${'x'.repeat(119)} …`)
  })

  // Fails without: the white space before a long text dropped ahead of the cut.
  it('keeps the words behind a long run of spaces, and no line for spaces alone', () => {
    expect(words(step('fail', { message: `${' '.repeat(130)}No news` }))).toEqual(['No news'])
    expect(words(step('output', { text: ' '.repeat(130) }))).toEqual([])
    expect(cardRows(step('output', { text: ' '.repeat(130) }))).toBe(0)
  })

  // Fails without: a line made of several names cut as a whole.
  it('cuts a line of many names', () => {
    const names = Array.from({ length: 60 }, (_, i) => `name_${i}`)
    const steps = [step('transform', { values: names.map((name) => ({ name })) }), step('agent', { tools: names })]
    const last = steps.map((one) => words(one).at(-1)!)

    expect(last.map((line) => [line.length, line.endsWith('…')])).toEqual([[121, true], [121, true]])
  })
})

describe('a condition with a case the form cannot read', () => {
  const words = (cases: unknown): string[] => cardLines({ type: 'condition', known: true, calls_model: false, config: { cases } }, null).map((line) => line.words)
  const one = (port: string) => ({ port, path: 'input.text', equals: port })
  const odd = { port: 'odd', path: 'input.text', in: [null] }
  const said = (port: string) => `${port}: input › text is ${port}`

  // Fails without: the first three cases read one by one, and the odd one alone left out.
  it('says the others', () => {
    expect(words([one('a'), one('b'), one('c'), odd])).toEqual(['a', 'b', 'c'].map(said))
    expect(words([{ port: 'n', path: 'input.text', equals: null }, one('b'), one('c'), one('d')])).toEqual(['b', 'c'].map(said))
    expect(words({ 1: one('a'), 2: one('b') })).toEqual(['a', 'b'].map(said))
  })
})

describe('a source or a model of white space alone', () => {
  // Fails without: the source and the model read as set words, so no row is drawn empty.
  it('is said as not set', () => {
    const heard = cardLines({ type: 'trigger.record', known: true, calls_model: false, config: { record: ' ' } }, null)

    expect(heard.map((line) => line.words)).toEqual([NOT_SET])
    expect(modelOf({ calls_model: true, config: { model: ' ' } })).toBeNull()
    expect(cardLines({ type: 'host.thing', known: true, calls_model: true, config: { model: ' ' } }, null)).toEqual([])
  })
})
