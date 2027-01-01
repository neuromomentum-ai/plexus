import { EditorView } from '@codemirror/view'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, reactive } from 'vue'
import classifyFile from '../../../../tests/fixtures/classify.json?raw'
import decideFile from '../../../../tests/fixtures/decide.json?raw'
import stopsFile from '../../../../tests/fixtures/stops.json?raw'
import type { Graph } from '../graph/edit'
import { fieldsOf, sectionsOf } from '../registry'
import type { Field } from '../types'
import { stubLayout } from '../values/fixture'
import NodeForm from './NodeForm.vue'
import { mountsApps, settleTimers, NoLinkStub } from '../testing'
import { REGISTRY, graphNode } from './testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

type Config = Record<string, unknown>

/**
 * The trip a row makes there and back: a select set to another option and back, a box's text replaced and put back, or
 * one character typed at the start of a text with values and taken out, one drawn with its default too.
 */
interface Trip {
  label: string
  at?: number
  /** A select's other option, or the text typed in the place of the control's own. */
  away: string
  /** A text with values: one character typed at its start, then taken out. */
  editor?: boolean
  /** Used where the first control is not drawn (the value is shown as stored). */
  or?: Trip
}

interface Row {
  name: string
  /** The node's id: its own in a file, else `node`. */
  id?: string
  type: string
  config: Config
  /** The other nodes of the graph and its edges; a chat trigger alone where none are given. */
  others?: { id: string; type: string; config?: Config }[]
  edges?: Graph['edges']
  knowledge?: string[]
  trip?: Trip
}

interface FlowFile {
  version: { graph: { nodes: { id: string; type: string; config?: unknown }[]; edges: Graph['edges'] }; knowledge?: Record<string, unknown> }
}

/** A nested empty object as the API gives it: an empty list (GraphResource); the config itself stays an object. */
function asGiven(value: unknown, top = true): unknown {
  if (Array.isArray(value)) {
    return value.map((item) => asGiven(item, false))
  }

  if (typeof value === 'object' && value !== null) {
    const entries = Object.entries(value)

    return entries.length === 0 && !top ? [] : Object.fromEntries(entries.map(([key, item]) => [key, asGiven(item, false)]))
  }

  return value
}

const configOf = (config: unknown): Config => (typeof config === 'object' && config !== null && !Array.isArray(config) ? (asGiven(config) as Config) : {})

/** The name in the first row a field of rows holds: an input's field, a condition's port, a value of the data. */
function firstName(kind: Field['kind'], value: unknown): string | null {
  if ((kind === 'fields' || kind === 'cases') && Array.isArray(value) && typeof value[0] === 'object' && value[0] !== null) {
    const name = (value[0] as Config)[kind === 'fields' ? 'name' : 'port']

    return typeof name === 'string' ? name : null
  }

  return kind === 'values' && typeof value === 'object' && value !== null && !Array.isArray(value) ? (Object.keys(value)[0] ?? null) : null
}

/** The label of the name in a field of rows. */
const NAMED_BY: Partial<Record<Field['kind'], string>> = { fields: 'Name', cases: 'Leaves by', values: 'Name' }

/**
 * The trip of a node read from a file: the name in the first row of its first field of rows, else its first plain text
 * holding a text, else its first text with values holding one or drawn with its default. A text with values that holds
 * no text and has no default is skipped.
 */
function tripOf(type: string, config: Config): Trip | undefined {
  const form = fieldsOf(REGISTRY, type)
  const holds = (field: Field): boolean => typeof config[field.key] === 'string' && config[field.key] !== ''
  const rows = form.find((field) => NAMED_BY[field.kind] !== undefined && firstName(field.kind, config[field.key]) !== null)
  const plain = form.find((field) => (field.kind === 'text' || (field.kind === 'long_text' && field.template !== true)) && holds(field))
  const valued = form.find((field) => field.kind === 'long_text' && field.template === true && (holds(field) || (config[field.key] === undefined && field.default !== undefined)))

  if (rows !== undefined) {
    return { label: NAMED_BY[rows.kind]!, away: `${firstName(rows.kind, config[rows.key])!}_again` }
  }

  return plain !== undefined ? { label: plain.label, away: `${config[plain.key] as string} Changed.` } : valued !== undefined ? { label: valued.label, away: 'x', editor: true } : undefined
}

/** Every node of a flow file, a row each, named by the file, the node and its type. */
function rowsOfFile(file: string, text: string): Row[] {
  const flow = JSON.parse(text) as FlowFile
  const nodes = flow.version.graph.nodes

  return nodes.map((node) => ({
    name: `${file}: ${node.id} (${node.type})`,
    id: node.id,
    type: node.type,
    config: configOf(node.config),
    others: nodes.filter((other) => other.id !== node.id).map((other) => ({ ...other, config: configOf(other.config) })),
    edges: flow.version.graph.edges,
    knowledge: Object.keys(flow.version.knowledge ?? {}),
    trip: tripOf(node.type, configOf(node.config)),
  }))
}

/** The example files and the fixtures, each by its name and its text. */
const EXAMPLE_FILES: [string, string][] = Object.entries(import.meta.glob<string>('../../../../examples/*.json', { query: '?raw', import: 'default', eager: true })).map(([path, text]) => [
  `examples/${path.split('/').at(-1)!}`,
  text,
])
const FIXTURE_FILES: [string, string][] = [
  ['tests/fixtures/classify.json', classifyFile],
  ['tests/fixtures/decide.json', decideFile],
  ['tests/fixtures/stops.json', stopsFile],
]
const EXAMPLES = EXAMPLE_FILES.flatMap(([file, text]) => rowsOfFile(file, text))
const FIXTURES = FIXTURE_FILES.flatMap(([file, text]) => rowsOfFile(file, text))

const COMPARED: Trip = { label: 'Field', away: 'summary' }

/** The shapes the demo's seeder stores (workbench/database/seeders/DemoSeeder.php), each distinct one once. */
const SEEDED: Row[] = (
  [
    ['an agent of a model Settings lacks', 'agent', { model: 'demo-model', instructions: 'Draft a short reply.' }],
    ['a judge of a model Settings lacks', 'judge', { model: 'demo-model', rubric: 'The reply is short and polite.' }],
    ['a tool nobody registered', 'tool', { tool: 'send_message', arguments: { text: 'Draft.' } }],
    // Its trip types into language, which is drawn only as an argument the registry names for look_up, beside the stored extra.
    ['a tool of two arguments holding a third', 'tool', { tool: 'look_up', arguments: { topic: '{{ input.text }}', extra: 'Kept.' } }, { label: 'language', away: 'x', editor: true }],
    ['an approval with no limit', 'approval', { question: 'Publish this?', show: 'The news of the week.' }],
    ['a delay of days', 'delay', { for: '2 days' }],
    ['a manual trigger whose input names a number, a choice and a list', 'trigger.manual', { input: [{ name: 'order', type: 'integer', required: true }, { name: 'tone', type: 'string', one_of: ['warm', 'plain'] }, { name: 'tags', type: 'string', list: true }] }],
    ['a manual trigger whose input holds a group', 'trigger.manual', { input: [{ name: 'notice', type: 'group', required: true, fields: [{ name: 'title', type: 'string', required: true }, { name: 'value', type: 'number' }, { name: 'above_threshold', type: 'boolean' }] }, { name: 'documents', type: 'string', list: true }] }],
    ['an event trigger of an event nobody registered', 'trigger.event', { event: 'order-paid' }],
    ['a record trigger of a record nobody registered', 'trigger.record', { record: 'orders', on: ['created', 'updated'] }],
    ['a record trigger with conditions and a gathering', 'trigger.record', { record: 'orders', on: ['created', 'updated'], when: [{ field: 'status', changed: true }, { field: 'status', equals: 'paid' }], coalesce_seconds: 30 }],
    ['a flow trigger that ticks nothing', 'trigger.flow', { flow: 'supplier-mail', on: ['done'] }],
    ['a flow trigger with ticks and a condition', 'trigger.flow', { flow: 'paid-order-thanks', on: ['done', 'failed'], fields: ['order_id', 'summary', 'category'], when: [{ field: 'category', equals: 'complaint' }] }, COMPARED],
    ['a flow trigger of a flow that is not there', 'trigger.flow', { flow: 'refund-desk', on: ['done'], fields: ['order_id', 'reason'] }],
    ['an agent of steps and a skill', 'agent', { model: 'demo-model', instructions: 'Answer the reader in one short paragraph.', max_steps: 3, skills: ['price-list'] }],
    ['an agent of knowledge the version lacks', 'agent', { instructions: 'Answer in one short paragraph, from the documents.', knowledge: ['notes', 'prices', 'house-rules', 'closed-days'] }],
    ['an agent with a structured answer', 'agent', { model: 'demo-model', instructions: 'Read the review.', output: { type: 'object', properties: { kind: { type: 'string', enum: ['answer', 'decline'] }, text: { type: 'string' } }, required: ['kind', 'text'] } }],
    ['a condition keyed by name, comparing a number with "5" and 1', 'condition', { cases: { first: { port: 'five', path: 'nodes.rate.structured.stars', equals: '5' }, later: { port: 'one', path: 'nodes.rate.structured.stars', equals: 1 } } }],
    ['a condition whose port holds a space', 'condition', { cases: [{ port: 'not hidden', path: 'input.text', equals: 'HELLO' }] }],
    ['an output with data', 'output', { text: '{{ nodes.sort.text }}', data: { stars: '{{ nodes.rate.structured.stars }}' } }],
    ["an application's type this world does not register", 'host.reply', { tone: 'warm', voice: '', script: 'Hello.' }],
  ] as [string, string, Config, Trip?][]
).map(([name, type, config, trip]) => ({ name: `seeded: ${name}`, type, config, trip: trip ?? tripOf(type, config) }))

const APPROVAL = { question: 'Publish this?', show: '{{ nodes.draft.text }}' }
const QUESTION: Trip = { label: 'Question', away: 'Publish it?' }
const LIMIT: Trip = { label: 'Limit', away: '3' }
const INSTRUCTIONS: Trip = { label: 'Instructions', away: 'Answer again.' }
const MAX_TOKENS: Trip = { label: 'Max tokens', away: '500' }
const TOP_P: Trip = { label: 'Top P', away: '0.5' }
const FALLBACK: Trip = { label: 'Fallback', away: 'Said in its place.' }
/** One character typed into a text with values drawn with its default, then taken out. */
const typedIn = (label: string): Trip => ({ label, away: 'x', editor: true })
const TONE: Trip = { label: 'Value', away: 'plain' }
const TOPIC = { refund: 'Asks for money back.', billing: 'Asks about a bill.' }

const FLOW_ON = { flow: 'order-follow-up', on: ['done', 'failed'] }

/** The shapes written for the table, each named by what it stores. */
const WRITTEN: Row[] = [
  // Fails without: the ticked paths left as they are stored by an edit of another setting, their order too.
  { name: 'a flow trigger whose fields stand in another order, one of them no longer returned', type: 'trigger.flow', config: { ...FLOW_ON, fields: ['summary', 'gone', 'order_id'], when: [{ field: 'order_id', equals: '7' }] }, trip: COMPARED },
  // Fails without: an empty list of ticked fields left as it is stored, with nothing sent as it is drawn.
  { name: 'a flow trigger with an empty list of fields', type: 'trigger.flow', config: { ...FLOW_ON, fields: [] } },
  // Fails without: drawsStored() refusing fields that are no list of texts, so they are shown as stored.
  { name: 'a flow trigger whose fields are no list of texts', type: 'trigger.flow', config: { ...FLOW_ON, fields: { order_id: true } } },
  // Fails without: listed() refusing a class with a key beside its labels, so it is shown as stored.
  { name: 'a class with a key beside labels', type: 'classify', config: { instructions: 'Sort.', classes: { topic: { labels: TOPIC, note: 'Kept.' }, mood: { labels: { calm: 'Calm.', angry: 'Angry.' } } } }, trip: { label: 'It means', away: 'Very angry.', or: INSTRUCTIONS } },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a classify node whose route names a label no class has', type: 'classify', config: { instructions: 'Sort.', route: 'refund', classes: { topic: { labels: TOPIC } } }, trip: INSTRUCTIONS },
  // Fails without: the duration's stored text written back while the number and the unit say what it says.
  { name: 'a limit of 1 hours', type: 'approval', config: { ...APPROVAL, limit: '1 hours' }, trip: LIMIT },
  // Fails without: the duration's stored text written back while the number and the unit say what it says.
  { name: 'a limit of two spaces between its number and its unit', type: 'approval', config: { ...APPROVAL, limit: '2  days' }, trip: LIMIT },
  // Fails without: an emptied field given back the empty value stored (NodeForm's emptiedTo()).
  { name: 'a limit of ""', type: 'approval', config: { ...APPROVAL, limit: '' }, trip: LIMIT },
  // Fails without: an emptied field given back the empty value stored (NodeForm's emptiedTo()).
  { name: 'a limit of null', type: 'approval', config: { ...APPROVAL, limit: null }, trip: LIMIT },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a feedback_for that is no node', type: 'approval', config: { ...APPROVAL, feedback_for: 'gone' }, trip: QUESTION },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a judge whose feedback_for is no node', type: 'judge', config: { rubric: 'The reply is polite.', feedback_for: 'gone' }, trip: { label: 'Rubric', away: 'The reply is short.' } },
  // Fails without: a guard's emptied option given back the empty value stored (GuardOptions' set()).
  { name: 'a fallback of ""', type: 'guard', config: { use: 'not_empty', fallback: '' }, trip: FALLBACK },
  // Fails without: a guard's emptied option given back the empty value stored (GuardOptions' set()).
  { name: 'a text option of null', type: 'guard', config: { use: 'not_empty', fallback: null }, trip: FALLBACK },
  // Fails without: a long text keeping the line endings it was stored with.
  { name: 'a text with a line break', type: 'agent', config: { instructions: 'First line.\r\nSecond line.' }, trip: INSTRUCTIONS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a guard with fields and a stray key', type: 'guard', config: { use: 'not_empty', fallback: 'Nothing to say.', extra: 'Kept.' }, trip: FALLBACK },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a guard with a required option missing', type: 'guard', config: { use: 'withhold', fallback: 'Held back.' }, trip: FALLBACK },
  // Fails without: written() keeping each option no field describes where it is stored, with the value of its row.
  { name: 'a guard option that is an object', type: 'guard', config: { use: 'house_rule', words: ['no'], tone: 'warm', shape: { a: 1 } }, trip: TONE },
  // Fails without: written() keeping each option no field describes where it is stored, with the value of its row.
  { name: 'a guard option that is a list of numbers', type: 'guard', config: { use: 'house_rule', words: ['no'], tone: 'warm', limits: [1, 2] }, trip: TONE },
  // Fails without: an emptied parent of a model's setting given back as stored.
  { name: 'options: {}', type: 'agent', config: { instructions: 'Answer.', model: 'gpt-5.2', options: {} }, trip: TOP_P },
  // Fails without: an emptied parent of a model's setting given back as stored.
  { name: "options: [] (PHP's empty object)", type: 'agent', config: { instructions: 'Answer.', model: 'gpt-5.2', options: [] }, trip: TOP_P },
  // Fails without: a model's setting written at its path beside the keys of options it does not name.
  { name: 'options with a key nobody named', type: 'agent', config: { instructions: 'Answer.', model: 'gpt-5.2', options: { seed: 7 } }, trip: TOP_P },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'options that is no object', type: 'agent', config: { instructions: 'Answer.', model: 'gpt-5.2', options: 'fast' }, trip: INSTRUCTIONS },
  // Fails without: an emptied effort taking out the parents it leaves empty and no other key of options.
  { name: 'options with thinking on beside a stored temperature', type: 'agent', config: { instructions: 'Answer.', model: 'claude-haiku-4-5', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } }, trip: { label: 'Effort', away: 'low' } },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a temperature with no model chosen, a number', type: 'agent', config: { instructions: 'Answer.', temperature: 0.7 }, trip: MAX_TOKENS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a temperature with no model chosen, a text', type: 'agent', config: { instructions: 'Answer.', temperature: 'warm' }, trip: MAX_TOKENS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a temperature of "0.7"', type: 'agent', config: { instructions: 'Answer.', model: 'claude-haiku-4-5', temperature: '0.7' }, trip: MAX_TOKENS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a temperature on a model that takes none', type: 'agent', config: { instructions: 'Answer.', model: 'claude-opus-5-5', temperature: 0.7 }, trip: MAX_TOKENS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a temperature above the highest the model takes', type: 'classify', config: { model: 'claude-haiku-4-5', temperature: 1.5, classes: { topic: { labels: TOPIC } } }, trip: MAX_TOKENS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a temperature on a model Settings does not hold', type: 'judge', config: { rubric: 'The reply is polite.', model: 'mistral-large', temperature: 0.7 }, trip: { label: 'Rubric', away: 'The reply is short.' } },
  // Fails without: a provider that is not the stored model's own left as it is when the model is chosen.
  { name: 'a provider beside a model whose own provider differs', type: 'agent', config: { instructions: 'Answer.', model: 'gpt-5.2', provider: 'anthropic' }, trip: { label: 'Model', away: 'gpt-5-mini' } },
  // Fails without: a provider that is not the stored model's own left as it is when the model is chosen.
  { name: 'a provider config/ai.php lacks', type: 'agent', config: { instructions: 'Answer.', model: 'claude-haiku-4-5', provider: 'mistral' }, trip: { label: 'Model', away: 'claude-opus-5-5' } },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a model switched off in Settings', type: 'agent', config: { instructions: 'Answer.', model: 'old-model', provider: 'openai' }, trip: INSTRUCTIONS },
  // Fails without: withSetting() keeping every other key of the config.
  { name: 'a data row named by spaces alone', type: 'output', config: { text: 'Done.', data: { '   ': 'Blank.', kept: 'Kept.' } }, trip: { label: 'Text', away: 'x', editor: true } },
  // Fails without: a text that had nothing stored writing no key once it holds its default again.
  { name: 'an agent with no prompt stored', type: 'agent', config: { instructions: 'Answer.' }, trip: typedIn('Prompt') },
  // Fails without: a text that had nothing stored writing no key once it holds its default again.
  { name: 'a classify node with no input stored', type: 'classify', config: { instructions: 'Sort.', classes: { topic: { labels: TOPIC } } }, trip: typedIn('Input') },
  // Fails without: a text that had nothing stored writing no key once it holds its default again.
  { name: 'a guard with no text stored', type: 'guard', config: { use: 'not_empty', fallback: 'Nothing to say.' }, trip: typedIn('Text') },
  // Fails without: a text that had nothing stored writing no key once it holds its default again.
  { name: 'a judge with no subject stored', type: 'judge', config: { rubric: 'The reply is polite.' }, trip: typedIn('Subject') },
  // Fails without: a text that had nothing stored writing no key once it holds its default again.
  { name: 'an output with no text stored', type: 'output', config: {}, trip: typedIn('Text') },
  // Fails without: a group that emits only at a person's choice, and gives back the number it was stored as.
  { name: 'an agent with both settings of a failure stored', type: 'agent', config: { instructions: 'Answer.', try_again: 2, on_failure: 'error' }, trip: { label: 'Try again', away: 'once' } },
]

beforeAll(() => {
  stubLayout()
})

beforeEach(() => {
  get.mockReset().mockResolvedValue({ fields: [] })
})

const { mount } = mountsApps()

/** Mounts the form of the row's node as the canvas does: each change replaces the node's config, and the form reads it again. */
async function mounted(row: Row): Promise<{ root: HTMLElement; config: () => Config; changes: Config[]; others: string[] }> {
  const edges = row.edges ?? []
  const start = graphNode(row.id ?? 'node', row.type, structuredClone(row.config), edges)
  const others = (row.others ?? [{ id: 'start', type: 'trigger.chat', config: {} }]).map((other) => graphNode(other.id, other.type, structuredClone(other.config ?? {}), edges))
  const stored: Graph = { nodes: [start, ...others], edges }
  const held = reactive({ node: start })
  const changes: Config[] = []
  const emitted: string[] = []
  // NamesField resolves RouterLink when it is drawn.
  const { root } = mount({
    render: () =>
      h(NodeForm, {
        node: held.node,
        slug: 'untouched',
        form: fieldsOf(REGISTRY, row.type),
        sections: sectionsOf(REGISTRY, row.type),
        stored,
        was: start.id,
        versionNumber: 1,
        registry: REGISTRY,
        knowledge: row.knowledge ?? [],
        skills: [],
        heldSkills: [],
        heldKnowledge: [],
        graph: { nodes: [held.node, ...others], edges },
        problems: [],
        onChange: (config: Config) => {
          changes.push(JSON.parse(JSON.stringify(config)) as Config)
          held.node = { ...held.node, config }
        },
        onHistory: () => emitted.push('history'),
        onInvalid: (key: string, invalid: boolean) => emitted.push(`invalid ${key} ${String(invalid)}`),
        onSeal: () => emitted.push('seal'),
        onModelAdded: () => emitted.push('modelAdded'),
      }),
  }, { before: (app) => app.component('RouterLink', NoLinkStub) })
  await settleTimers()

  return { root, config: () => held.node.config, changes, others: emitted }
}
/** The control a label names, the `at`-th of the labels that say it; null where none is drawn. */
function controlOf(root: HTMLElement, label: string, at = 0): HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement | null {
  const named = [...root.querySelectorAll('label')].filter((one) => one.textContent?.trim() === label)[at]

  return named === undefined ? null : (root.querySelector(`[id="${named.htmlFor}"]`) as HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement | null)
}

/** The editor of a text with values whose label says `label`; null where none is drawn. */
function editorOf(root: HTMLElement, label: string): EditorView | null {
  const content = [...root.querySelectorAll<HTMLElement>('.cm-content[aria-labelledby]')].find((one) => root.querySelector(`[id="${one.getAttribute('aria-labelledby')}"]`)?.textContent?.trim() === label)

  return content === undefined ? null : EditorView.findFromDOM(content.closest<HTMLElement>('.cm-editor')!)
}

/** Makes the trip's change and takes it back, as a person would; false where its control is not drawn. */
async function travel(root: HTMLElement, trip: Trip): Promise<boolean> {
  if (trip.editor === true) {
    const view = editorOf(root, trip.label)

    if (view === null) {
      return trip.or === undefined ? false : travel(root, trip.or)
    }

    view.dispatch({ changes: { from: 0, insert: trip.away } })
    await settleTimers()
    view.dispatch({ changes: { from: 0, to: trip.away.length } })
    await settleTimers()

    return true
  }

  const control = controlOf(root, trip.label, trip.at)

  if (control === null) {
    return trip.or === undefined ? false : travel(root, trip.or)
  }

  const event = control instanceof HTMLSelectElement ? 'change' : 'input'
  const own = control.value

  control.value = trip.away
  control.dispatchEvent(new Event(event))
  await settleTimers()
  control.value = own
  control.dispatchEvent(new Event(event))
  await settleTimers()

  return true
}

/** The table's assertions for one row: nothing sent on mount, nothing changed in place, and the row's trip there and back sends what is stored. */
async function holds(row: Row): Promise<void> {
  const stored = JSON.parse(JSON.stringify(row.config)) as Config
  const form = await mounted(row)

  expect(form.changes).toEqual([])
  expect(form.others).toEqual([])
  expect(form.config()).toStrictEqual(stored)

  if (row.trip !== undefined) {
    expect(await travel(form.root, row.trip)).toBe(true)
    expect(form.changes.length).toBeGreaterThan(0)
    expect(form.changes.at(-1)).toStrictEqual(stored)
  }
}

describe('a node form opened and left untouched, then a select, a box or a text with values, one drawn with its default too, changed and taken back', () => {
  // Fails without: no field of the package's forms sending a value as it is drawn.
  it.each(EXAMPLES.map((row) => [row.name, row] as const))('writes back %s as stored', async (_, row) => {
    await holds(row)
  })

  // Fails without: no field of the package's forms sending a value as it is drawn.
  it.each(FIXTURES.map((row) => [row.name, row] as const))('writes back %s as stored', async (_, row) => {
    await holds(row)
  })

  // Fails without: no field of the package's forms sending a value as it is drawn.
  it.each(SEEDED.map((row) => [row.name, row] as const))('writes back %s as stored', async (_, row) => {
    await holds(row)
  })

  // Fails without: the line or the rule named above each of its rows.
  it.each(WRITTEN.map((row) => [row.name, row] as const))('writes back %s as stored', async (_, row) => {
    await holds(row)
  })

  // Fails without: each example and each fixture read whole, so no node of theirs is left out of the table.
  it('reads every node of every example and every fixture', () => {
    expect(EXAMPLE_FILES.length).toBe(Object.keys(import.meta.glob('../../../../examples/*.json')).length)
    for (const [file, text] of [...EXAMPLE_FILES, ...FIXTURE_FILES]) {
      const nodes = (JSON.parse(text) as FlowFile).version.graph.nodes.length
      expect(nodes, file).toBeGreaterThan(0)
      expect([...EXAMPLES, ...FIXTURES].filter((row) => row.name.startsWith(`${file}: `)).length, file).toBe(nodes)
    }
  })
})
