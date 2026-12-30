import { describe, expect, it, vi } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import { fieldsOf } from '../registry'
import type { Field, GraphNode, InputTakes, NodeCall, Registry } from '../types'
import NodePanel from './NodePanel.vue'
import { stepNode, triggerNode } from '../graph/testing'
import { AnchorStub, linesOf, mountsApps, NoLinkStub, settleTimers, words } from '../testing'
import { REGISTRY } from './testing'
import { fieldsToStore, type InputField } from './fields/inputFields'
import { inputField, MODEL } from './fields/testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const PROMPT: Field = { key: 'prompt', label: 'Prompt', kind: 'long_text', template: true, default: '{{ input.text }}' }
const INSTRUCTIONS: Field = { key: 'instructions', label: 'Instructions', kind: 'long_text' }

const agent: GraphNode = {
  id: 'answer',
  type: 'agent',
  known: true,
  trigger: false,
  calls_model: false,
  ports: ['out'],
  config: { instructions: 'Say {{ input.text }} back.', prompt: 'Sort {{ input.text }}' },
}

const { mount, unmount } = mountsApps()

async function drawn(form: Field[] | undefined): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [agent], edges: [] }, node: agent, scrolls: false, form, registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
  await nextTick()

  return root
}

describe("NodePanel's stored settings", () => {
  // Fails without: a stored setting whose field takes values drawn by ValueTextRead, and any other as its text.
  it('draws a stored text with values with its pieces, and another long text as it is', async () => {
    const root = await drawn([INSTRUCTIONS, PROMPT])

    expect([...root.querySelectorAll('[data-path]')].map((piece) => piece.firstElementChild!.textContent)).toEqual(['input › text'])
    expect(root.textContent).toContain('Say {{ input.text }} back.')
  })

  // A pin: with no form, before the registry is read, every setting is shown as stored.
  it('shows every setting as stored before the form is read', async () => {
    const root = await drawn(undefined)

    expect(root.querySelector('[data-path]')).toBeNull()
    expect(root.textContent).toContain('Sort {{ input.text }}')
  })
})

describe("NodePanel: a stored model's block", () => {
  const thinking: GraphNode = {
    ...agent,
    config: { instructions: 'Answer.', output: { type: 'object', required: ['text'] }, model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } },
  }

  async function panel(): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [thinking], edges: [] }, node: thinking, scrolls: false, form: [INSTRUCTIONS, MODEL], registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    return root
  }

  const namedIn = (root: HTMLElement, words: string): HTMLElement => [...root.querySelectorAll('dt')].find((dt) => dt.textContent?.trim() === words)!

  // Fails without: the model's keys drawn as the lines of one card under "Model", each object as JSON on one line, the other settings in their own rows.
  it("draws the model's keys as lines of one card, and JSON on one line", async () => {
    const root = await panel()
    const named = (words: string): HTMLElement => namedIn(root, words)
    const card = named('Model').nextElementSibling!
    const lines = [...card.querySelectorAll('dt')].map((dt) => `${dt.textContent?.trim()} ${(dt.nextElementSibling as HTMLElement).textContent?.trim()}`)

    expect(lines).toEqual(['model claude-haiku-4-5', 'provider anthropic', 'temperature 0.7', 'options › thinking {"type":"enabled","budget_tokens":2000}'])
    expect(named('instructions')).toBeDefined()
  })

  // Fails without: an object stored under a key outside the model's card drawn as the indented block it was.
  it("draws an object outside the model's card as an indented block", async () => {
    const root = await panel()

    expect(namedIn(root, 'output').nextElementSibling!.querySelector('pre')?.textContent).toBe(JSON.stringify({ type: 'object', required: ['text'] }, null, 2))
  })
})

describe("NodePanel: a stored condition's cases", () => {
  const CASES: Field = { key: 'cases', label: 'Cases', kind: 'cases' }
  const route = (cases: unknown): GraphNode => ({ id: 'route', type: 'condition', known: true, trigger: false, calls_model: false, ports: ['urgent', 'else'], config: { cases } })

  async function panel(node: GraphNode, form: Field[] | undefined): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    return root
  }

  // Fails without: the stored cases drawn as rows in words where the form names them, in the place of their JSON.
  it('draws the stored cases as words, with nothing to press, where the form names them', async () => {
    const root = await panel(route([{ port: 'urgent', path: 'input.urgent', equals: true }]), [CASES])

    expect(root.querySelector('ol[aria-label="Cases"]')!.textContent).toContain('Leaves by urgent')
    expect(root.querySelector('ol[aria-label="Cases"]')!.textContent).toContain('is Yes')
    expect(root.querySelector('ol[aria-label="Cases"] input, ol[aria-label="Cases"] select, ol[aria-label="Cases"] button')).toBeNull()
  })

  // Fails without: the read-only cases read again from the stored value, so another version's node of the same id is drawn as it is.
  it('draws the cases of the node it is given now', async () => {
    const held = reactive({ node: route([{ port: 'urgent', path: 'input.urgent', equals: true }]) })
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [held.node], edges: [] }, node: held.node, scrolls: false, form: [CASES], registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    held.node = route([{ port: 'later', path: 'input.urgent', exists: true }])
    await nextTick()

    expect(root.querySelector('ol[aria-label="Cases"]')!.textContent).toContain('Leaves by later')
  })

  // Fails without: a port with no name left out of the Ports lines.
  it('draws no line for a port with no name', async () => {
    const root = await panel({ ...route([]), ports: ['urgent', '', 'else'] }, [CASES])
    const ports = [...root.querySelectorAll('h3')].find((one) => one.textContent === 'Ports')!.nextElementSibling!

    expect([...ports.querySelectorAll('li')].map((line) => line.textContent!.replace(/\s+/g, ' ').trim())).toEqual(['urgent leads nowhere', 'else leads nowhere'])
  })

  // A pin: cases rows cannot draw, or a panel with no form, show the JSON as stored.
  it('shows cases rows cannot draw, or with no form, as stored', async () => {
    expect((await panel(route('urgent'), [CASES])).querySelector('ol[aria-label="Cases"]')).toBeNull()
    unmount()
    document.body.innerHTML = ''
    expect((await panel(route([{ port: 'urgent', path: 'input.urgent', equals: true }]), undefined)).querySelector('ol[aria-label="Cases"]')).toBeNull()
  })
})

describe("NodePanel: a stored trigger's conditions", () => {
  const WHEN: Field = { key: 'when', label: 'Conditions', kind: 'conditions' }
  const start = (when: unknown): GraphNode => ({ id: 'start', type: 'trigger.event', known: true, trigger: true, calls_model: false, ports: ['out'], config: { event: 'order-paid', when } })

  async function panel(node: GraphNode, form: Field[] | undefined): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    return root
  }

  // Fails without: the stored conditions drawn as words where the form names them, in the place of their JSON.
  it('draws the stored conditions as words, with nothing to press, where the form names them', async () => {
    const root = await panel(start([{ field: 'status', not_equals: 'paid' }]), [WHEN])
    const list = root.querySelector('ol[aria-label="Conditions"]')!

    expect(list.textContent!.replace(/\s+/g, ' ').trim()).toBe('status is not paid (Text)')
    expect(list.querySelector('input, select, button')).toBeNull()
  })

  // A pin: conditions rows cannot draw, or a panel with no form, show the JSON as stored.
  it('shows conditions rows cannot draw, or with no form, as stored', async () => {
    expect((await panel(start({ status: 'paid' }), [WHEN])).querySelector('ol[aria-label="Conditions"]')).toBeNull()
    unmount()
    document.body.innerHTML = ''
    expect((await panel(start([{ field: 'status', equals: 'paid' }]), undefined)).querySelector('ol[aria-label="Conditions"]')).toBeNull()
  })
})

describe("NodePanel: a step's stored named values", () => {
  const ARGUMENTS: Field = { key: 'arguments', label: 'Arguments', kind: 'arguments' }
  const DATA: Field = { key: 'data', label: 'Data', kind: 'values' }
  const VALUES: Field = { key: 'values', label: 'Values', kind: 'shaped' }

  async function panel(node: GraphNode, form: Field[] | undefined): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    return root
  }

  // Fails without: the stored arguments and data drawn as names with their pieces where the form names them, in the place of their JSON.
  it('draws stored arguments and data as names with their pieces where the form names them', async () => {
    const tool = await panel(stepNode('tool', { tool: 'read_feed', arguments: { feeds: '{{ input.text }}' } }), [ARGUMENTS])

    expect(tool.querySelector('dl[aria-label="Arguments"] dt')!.textContent).toBe('feeds')
    expect(tool.querySelector('dl[aria-label="Arguments"] [data-path]')!.getAttribute('data-path')).toBe('input.text')
    unmount()
    document.body.innerHTML = ''

    const output = await panel(stepNode('output', { data: { order: 'a' } }), [DATA])

    expect(output.querySelector('dl[aria-label="Data"] dt')!.textContent).toBe('order')
  })

  // Fails without: a Transform's stored values drawn as names with what each holds, and as stored where rows cannot draw them.
  it("draws a Transform's stored values, or their JSON where rows cannot draw them", async () => {
    const values = [{ name: 'language', from: { value: 'lt' } }]
    const read = await panel(stepNode('transform', { values }), [VALUES])

    expect(read.querySelector('dl[aria-label="Values"]')!.textContent).toBe('languagelt')
    unmount()
    document.body.innerHTML = ''

    expect((await panel(stepNode('transform', { values: [{ name: 'language' }] }), [VALUES])).querySelector('dl[aria-label="Values"]')).toBeNull()
  })

  // A pin: data rows cannot draw, or a panel with no form, show the JSON as stored.
  it('shows data rows cannot draw, or with no form, as stored', async () => {
    expect((await panel(stepNode('output', { data: ['order'] }), [DATA])).querySelector('dl[aria-label="Data"]')).toBeNull()
    unmount()
    document.body.innerHTML = ''
    expect((await panel(stepNode('output', { data: { order: 'a' } }), undefined)).querySelector('dl[aria-label="Data"]')).toBeNull()
  })
})

describe("NodePanel: a stored list, group and rows", () => {
  const FORM: Field[] = [
    { key: 'phrases', label: 'Phrases', kind: 'list' },
    { key: 'empty', label: 'Empty', kind: 'list' },
    { key: 'reply', label: 'Reply', kind: 'group', fields: [{ key: 'text', label: 'Text', kind: 'text' }] },
    { key: 'steps', label: 'Steps', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'text' }] },
  ]
  const node: GraphNode = {
    id: 'step',
    type: 'host.step',
    known: true,
    trigger: false,
    calls_model: false,
    ports: ['out'],
    config: { phrases: ['refund', 'chargeback'], empty: [], reply: { text: 'Hi.' }, steps: [{ to: 'a' }, { to: 'b' }] },
  }

  // Fails without: a list drawn as its lines, an empty one said so, and a group and rows as their fields' words, none as JSON.
  it('draws a list as its lines and a group and rows as words', async () => {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form: FORM, registry: null }) })
    await nextTick()

    expect(root.querySelector('pre')).toBeNull()
    const under = (key: string): HTMLElement => root.querySelector<HTMLElement>(`ul[aria-labelledby="${[...root.querySelectorAll('dt')].find((dt) => dt.textContent === key)!.id}"]`)!
    const words = (element: Element): string => [...element.querySelectorAll('dt, dd')].map((part) => part.textContent).join(' ')

    expect([...under('phrases').querySelectorAll('li')].map((line) => line.textContent)).toEqual(['refund', 'chargeback'])
    expect(root.textContent).toContain('An empty list.')
    expect([...under('steps').querySelectorAll('li')].map(words)).toEqual(['To a', 'To b'])
    expect(words(under('reply'))).toBe('Text Hi.')
  })

  // Fails without: rows with no items said as an empty list, a key no field names as its own row, and an item that is no object as stored beside the others in words.
  it('draws empty rows, a key no field names and an item it cannot draw in words beside it', async () => {
    const odd: GraphNode = { ...node, config: { none: [], reply: { text: 'Hi.', extra: 1 }, steps: [{ to: 'a' }, []] } }
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [odd], edges: [] }, node: odd, scrolls: false, form: [...FORM, { key: 'none', label: 'None', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'text' }] }], registry: null }) })
    await nextTick()

    const dd = (key: string): HTMLElement => [...root.querySelectorAll('dt')].find((dt) => dt.textContent === key)!.nextElementSibling as HTMLElement
    const words = (element: Element): string => [...element.querySelectorAll('dt, dd')].map((part) => part.textContent!.trim()).join(' ')

    expect(dd('none').textContent!.trim()).toBe('An empty list.')
    expect(words(dd('reply'))).toBe('Text Hi. extra 1')
    const items = [...dd('steps').querySelectorAll(':scope > ul > li')]
    expect(words(items[0]!)).toBe('To a')
    expect(items[1]!.querySelector('pre')!.textContent).toBe('[]')
  })
})

describe("NodePanel: what a stored trigger's run is given", () => {
  const RECORD_FORM: Field[] = [{ key: 'record', label: 'Record', kind: 'choice', options: 'records' }]
  const EVENT_FORM: Field[] = [{ key: 'event', label: 'Event', kind: 'choice', options: 'events' }]
  const registry = {
    nodes: [],
    tools: [],
    guards: [],
    histories: [],
    sources: [],
    models: [],
    default_model: null,
    skills: [],
    tool_details: [],
    records: [{ name: 'orders', fields: ['id', 'status'], typed: [{ name: 'id', type: 'integer', list: false }, { name: 'status', type: 'string', list: false }] }],
    events: ['order-shipped'],
  } as unknown as Registry

  async function panel(node: GraphNode, form: Field[]): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry, slug: 'order-note' }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await vi.waitFor(() => expect(root.querySelector('[role="group"]')).not.toBeNull())
    await nextTick()

    return root
  }

  const given = (root: HTMLElement): HTMLElement => [...root.querySelectorAll<HTMLElement>('[role="group"]')].find((group) => group.textContent?.includes('What a run is given'))!

  // Fails without: the read-only panel of a record trigger saying what a run is given, as the editor's form does.
  it("says a stored record trigger's lines, read from the registry", async () => {
    const root = await panel(triggerNode('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)

    expect(given(root).textContent).toContain('Named where your application registers the record, and read here.')
    expect(linesOf(given(root))).toEqual(['record Text, always orders', 'event Text, one of created', 'key Text', 'fields › id Whole number', 'fields › status Text', 'changed List of texts'])
  })

  // Fails without: an event that names no field read from the flow's newest kept start, as the editor's form reads it.
  it("reads a stored event trigger's fields from the flow's newest kept start", async () => {
    get.mockResolvedValue({ fields: [{ name: 'total', type: 'number', list: false }] })
    const root = await panel(triggerNode('trigger.event', { event: 'order-shipped' }), EVENT_FORM)

    await vi.waitFor(() => expect(linesOf(given(root))).toEqual(['event Text, always order-shipped', 'fields › total Number']))
    expect(get).toHaveBeenCalledWith('flows/order-note/event-fields/order-shipped')
  })
})

describe('NodePanel: a stored flow trigger', () => {
  const start = (fields: unknown): GraphNode => triggerNode('trigger.flow', { flow: 'order-follow-up', on: ['done', 'failed', 'refused'], fields, when: [{ field: 'order.id', equals: 7 }] })

  async function panel(node: GraphNode): Promise<HTMLElement> {
    get.mockResolvedValue({ version: 5, active: 5, endings: [], rows: [{ path: 'order.id', type: 'integer', list: false, ends: ['reply'], refused: null }] })
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form: fieldsOf(REGISTRY, 'trigger.flow'), registry: REGISTRY, slug: 'order-note' }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await settleTimers()

    return root
  }

  const under = (root: HTMLElement, key: string): HTMLElement => [...root.querySelectorAll('dt')].find((dt) => dt.textContent === key)!.nextElementSibling as HTMLElement

  // Fails without: the ticked fields listed with their types and notes, and what a run is given, read from what the flow returns.
  it('lists the ticked fields, the conditions and what a run is given, with nothing to press', async () => {
    const root = await panel(start(['order.id', 'gone']))

    expect(linesOf(under(root, 'fields'))).toEqual(['order.id Whole number Only where the run ends at reply.', 'gone Version 5 does not return it.'])
    expect(linesOf(under(root, 'when'))).toEqual(['order.id is 7 (Number)'])
    expect(linesOf([...root.querySelectorAll<HTMLElement>('[role="group"]')].find((group) => group.textContent!.includes('What a run is given'))!)).toContain('fields › order › id Whole number')
    expect(root.querySelector('input, select, button')).toBeNull()
  })

  // Fails without: an empty list said so, and a value that is no list of texts shown as it is stored.
  it('says an empty list, and shows what is no list of texts as stored', async () => {
    expect(under(await panel(start([])), 'fields').textContent!.trim()).toBe('An empty list.')
    unmount()
    document.body.innerHTML = ''
    expect(under(await panel(start({ id: true })), 'fields').querySelector('pre')).not.toBeNull()
  })
})

describe("NodePanel's stored temperature", () => {
  const registry = {
    nodes: [],
    tools: [],
    guards: [],
    histories: [],
    sources: [],
    models: ['claude-haiku-4-5'],
    default_model: null,
    skills: [],
    tool_details: [],
    model_details: [{ model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 1, by_sdk: true, off: false }],
  } satisfies Registry

  async function stored(config: Record<string, unknown>): Promise<HTMLElement> {
    const node: GraphNode = { ...agent, config }
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form: [MODEL], registry }) })
    await nextTick()

    return root
  }

  const said = (root: HTMLElement): string[] => [...[...root.querySelectorAll('dt')].find((dt) => dt.textContent === 'temperature')!.parentElement!.querySelectorAll('dd')].map((dd) => dd.textContent!.trim())

  // Fails without: the thinking's sentence said beside a stored temperature it holds back, and the number alone for any other.
  it('says a temperature beside a thinking that is on with the reason, and one out of range as its number alone', async () => {
    expect(said(await stored({ model: 'claude-haiku-4-5', temperature: 0.7, options: { thinking: { type: 'enabled' } } }))).toEqual([
      '0.7',
      'With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.',
    ])
    unmount()
    expect(said(await stored({ model: 'claude-haiku-4-5', temperature: 1.5, options: { thinking: { type: 'enabled' } } }))).toEqual(['1.5'])
  })
})

describe("NodePanel: a stored node's structured answer", () => {
  const OUTPUT: Field = { key: 'output', label: 'Structured answer', kind: 'schema' }
  const answering: GraphNode = {
    ...agent,
    config: { output: { type: 'object', properties: { kind: { type: 'string', enum: ['answer', 'decline'] } }, required: ['kind'] } },
  }

  async function panel(form: Field[]): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [answering], edges: [] }, node: answering, scrolls: false, form, registry: null }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    return root
  }

  // Fails without: the answer's branch in the panel, so a stored answer is drawn as its JSON and not as a line a field.
  it('says the answer a line a field where the form names it, and as stored where it does not', async () => {
    const said = await panel([OUTPUT])

    expect(said.querySelector('pre')).toBeNull()
    expect(said.textContent).toContain('Text, required, one of answer, decline')
    unmount()
    document.body.innerHTML = ''

    const stored = await panel([])

    expect(stored.querySelector('pre')?.textContent).toContain('"properties"')
  })
})

describe('NodePanel: a node that calls a flow', () => {
  const call = { node: 'step', flow: { slug: 'customer-note', name: 'Customer note' }, version: { number: 3, hash: 'd47a0b92ffffffff' }, active: { number: 3, hash: 'd47a0b92ffffffff' }, behind: false }
  const node: GraphNode = { ...stepNode('subflow', { flow: 'customer-note' }), ports: ['out', 'failed', 'refused'], reads: ['input.fields.id'] }

  async function panel(editing: boolean, callChecked = false): Promise<HTMLElement> {
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, editing, call, callChecked, registry: null }) }, { before: (app) => app.component('RouterLink', AnchorStub) })
    await nextTick()

    return root
  }

  // Fails without: the line of a stored version missing, or standing above what the node reads or under its settings; or the ports' sentence missing.
  it('says the version between what the node reads and its stored settings, and what each port means', async () => {
    const text = words(await panel(false))
    const at = (part: string): number => text.indexOf(part)

    expect(text).toContain('out: the called run ended done; this node puts out its output and its run. failed: it failed.')
    expect(text).toContain('Version 3 d47a0b92, the version of Customer note that was active when this version was made.')
    expect(at('Reads from the run')).toBeLessThan(at('The version it calls'))
    expect(at('The version it calls')).toBeLessThan(at('Settings, as stored'))
  })

  // Fails without: a read-only panel of an edited graph saying a version was made where the call is the one a save would take.
  it('says of a checked call what a save would take, also read-only', async () => {
    expect(words(await panel(false, true))).toContain('Saved now, this version will call version 3 d47a0b92 of Customer note, the one active there.')
  })

  // Fails without: the line drawn twice on an edited canvas, where the form draws it under "Flow".
  it('leaves the line to the form while the node is edited', async () => {
    expect(words(await panel(true))).not.toContain('The version it calls')
  })
})

describe("NodePanel: a stored sub-flow's input", () => {
  const FIELDS: InputField[] = [
    inputField('order', { type: 'integer', required: true }),
    inputField('tone', { values: ['warm', 'plain'] }),
    inputField('greeting'),
    inputField('price', { type: 'number' }),
    inputField('gift', { type: 'boolean' }),
    inputField('tags', { list: true }),
    inputField('notice', { type: 'group', required: true, fields: [inputField('title', { required: true }), inputField('city')] }),
    inputField('lots', { type: 'group', list: true, fields: [inputField('name', { required: true }), inputField('quantity', { type: 'integer' })] }),
  ]
  const INPUT = {
    reference: { path: 'input.fields.reference' },
    lots: { value: [{ name: 'Paper', quantity: 20 }, { quantity: 4, name: 'Ink' }] },
    notice: { fields: { city: { value: 'Vilnius' }, title: { path: 'input.fields.title' }, extra: 'Note' } },
    tags: { value: ['late', 'gift'] },
    gift: { value: true },
    price: { value: 48.5 },
    greeting: 'Dear {{ input.fields.name }}, thank you.',
    tone: { value: 'warm' },
    order: { value: 1042 },
  }
  const version = { number: 3, hash: 'd47a0b92ffffffff' }
  const EVENT: InputTakes = { version: 3, trigger: 'trigger.event', source: 'order-paid', on: [], named: [], fields: null }

  async function panel(input: unknown, fields: InputField[] | InputTakes | null | 'gone' = FIELDS, editing = false): Promise<HTMLElement> {
    const named = (): InputTakes => ({ version: 3, trigger: 'trigger.manual', source: null, on: [], named: [], fields: Array.isArray(fields) ? fieldsToStore(fields)! : null })
    const takes = fields === 'gone' ? null : fields === null || Array.isArray(fields) ? named() : fields
    const call: NodeCall = { node: 'step', flow: { slug: 'customer-note', name: 'Customer note' }, version, active: version, behind: false, takes }
    const node: GraphNode = { ...stepNode('subflow', input === undefined ? { flow: 'customer-note' } : { flow: 'customer-note', input }), ports: ['out'] }
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, editing, call, registry: null }) }, { before: (app) => app.component('RouterLink', AnchorStub) })
    await nextTick()

    return root
  }

  /** The names drawn, in their order, a group's own among them. */
  const names = (root: HTMLElement): string[] => [...root.querySelectorAll('dd dl dt code')].map((code) => code.textContent!)
  /** What stands under a name: its value and what is said of it. */
  const under = (root: HTMLElement, name: string): string => {
    const term = [...root.querySelectorAll('dd dl dt')].find((one) => one.querySelector('code')?.textContent === name)!

    return words(term.parentElement as HTMLElement).replace(words(term as HTMLElement), '').trim()
  }

  // Fails without: a stored input shown as a block of JSON, or in the order it was written and not that of the fields.
  it('reads each entry under its name and type, in the order of the fields the called version takes', async () => {
    const root = await panel(INPUT)

    expect(names(root)).toEqual(['order', 'tone', 'greeting', 'price', 'gift', 'tags', 'notice', 'title', 'city', 'extra', 'lots', 'name', 'quantity', 'name', 'quantity', 'reference'])
    expect(words(root)).toContain('order Whole number, required')
    expect(words(root)).toContain('tone Text, one of warm, plain')
    expect(root.querySelector('pre')).toBeNull()
  })

  // Fails without: a fixed value in quotes or braces, a yes or no as a boolean, or a list and its items run together.
  it('reads a fixed value as a value, a list one under the other and a list of groups item by item', async () => {
    const root = await panel(INPUT)

    expect([under(root, 'order'), under(root, 'tone'), under(root, 'price'), under(root, 'gift')]).toEqual(['1042', 'warm', '48.5', 'Yes'])
    expect([...root.querySelectorAll('li')].map((item) => item.textContent)).toEqual(expect.arrayContaining(['late', 'gift']))
    expect(words(root).replace(/ /g, '')).toContain('Item1nameText,requiredPaperquantityWholenumber20Item2nameText,requiredInk')
  })

  // Fails without: a chosen value or a value inside a text read as stored braces and not as its piece.
  it('reads a value of the run as its piece, in a text and alone', async () => {
    const root = await panel(INPUT)

    expect([...root.querySelectorAll('[data-path]')].map((piece) => piece.getAttribute('data-path'))).toEqual(['input.fields.name', 'input.fields.title', 'input.fields.reference'])
    expect(under(root, 'greeting')).toContain('Dear')
  })

  // Fails without: an entry the called version does not name shown with nothing said, or with a button to remove it.
  it('says of a field the version does not name that it is not taken, at any depth, with no button', async () => {
    const root = await panel(INPUT)

    expect(under(root, 'reference')).toContain('Version 3 of Customer note does not take it.')
    expect(under(root, 'extra')).toContain('Version 3 of Customer note does not take it.')
    expect(under(root, 'tone')).not.toContain('does not take it')
    expect([...root.querySelectorAll('dd dl button')]).toEqual([])
  })

  // Fails without: the one text of a version that names no field taken for a field it does not take.
  it('takes the text of a version that names no field', async () => {
    const root = await panel({ text: 'Hello' }, null)

    expect(under(root, 'text')).toBe('Hello')
    expect(words(root).replace(/ /g, '')).toContain('textTextHello')
  })

  // Fails without: nothing drawn, or the entries said not to be taken, where the version pinned is gone.
  it('reads the entries by their names alone where the version it calls is gone', async () => {
    const root = await panel({ order: { path: 'input.fields.id' }, tone: { value: 'warm' }, tags: { value: ['late'] }, notice: { fields: { title: 'Roof' } } }, 'gone')

    expect(names(root)).toEqual(['order', 'tone', 'tags', 'notice', 'title'])
    expect(under(root, 'tone')).toBe('warm')
    expect(words(root)).not.toContain('does not take it')
    expect(words(root)).not.toContain('Text')
  })

  // Fails without: an entry of none of the four forms, or a form that does not suit its field, drawn as though it did.
  it('shows as stored an entry of none of the forms and one its field cannot be', async () => {
    const root = await panel({ order: 12, tone: { fields: { a: 'b' } }, greeting: { other: 1 }, tags: { value: {} }, price: { value: 'dear' } })

    expect(under(root, 'tone').replace(/\s/g, '')).toContain('{"fields":{"a":"b"}}')
    expect(under(root, 'greeting').replace(/\s/g, '')).toBe('{"other":1}')
    expect(under(root, 'tags').replace(/\s/g, '')).toBe('{}')
    expect(under(root, 'price')).toBe('"dear"')
    expect(under(root, 'order')).toBe('12')
  })

  // Fails without: an empty text stored as it is drawn as a name with nothing under it.
  it('shows an empty text as two quotes, plain or fixed', async () => {
    const root = await panel({ greeting: '', tone: '', title: { value: '' }, reference: '' }, [...FIELDS, inputField('title')])

    expect([under(root, 'greeting'), under(root, 'tone'), under(root, 'title')]).toEqual(['""', '""', '""'])
    expect(under(root, 'reference')).toContain('""')
  })

  // Fails without: the kept starts of an event asked for where there is no input to read by them, or beside the form that asks itself.
  it('asks for no kept start where it draws no input', async () => {
    get.mockClear()
    await panel(undefined, EVENT)
    await panel({ fields: { value: {} } }, EVENT, true)
    await settleTimers()

    expect(get).not.toHaveBeenCalled()
  })

  // Fails without: an entry said not to be taken by a version whose fields are only inferred from the newest start kept.
  it('says of no entry that it is not taken where the fields come from the newest start kept', async () => {
    get.mockResolvedValue({ fields: [{ name: 'total', type: 'number', list: false }] })
    const root = await panel({ fields: { fields: { total: { value: 5 }, gone: 'x' } }, other: 'y' }, EVENT)
    await settleTimers()

    expect(under(root, 'total')).toBe('5')
    expect(words(root)).toContain('total Number')
    expect(words(root)).not.toContain('does not take it')
  })

  // Fails without: a list of values or of items read to a screen reader as a list with no name.
  it('names each list by the name it stands under', async () => {
    const root = await panel(INPUT)
    const named = [...root.querySelectorAll('dd dl ul')].map((list) => root.querySelector(`[id="${list.getAttribute('aria-labelledby')}"] code`)?.textContent)

    expect(named).toEqual(['tags', 'lots'])
  })

  // Fails without: a list with nothing in it, a no or a nought read as nothing or as stored.
  it('reads an empty list, a no and a nought', async () => {
    const root = await panel({ tags: { value: [] }, gift: { value: false }, price: { value: 0 } })

    expect([under(root, 'tags'), under(root, 'gift'), under(root, 'price')]).toEqual(['An empty list.', 'No', '0'])
  })

  // Fails without: the fields of a record, an event or a flow not read by what the call takes, or the source's name drawn among them.
  it.each<[string, InputTakes, unknown, string[], string]>([
    ['a record', { version: 3, trigger: 'trigger.record', source: 'order', on: ['created'], named: [{ name: 'total', type: 'number', list: false }], fields: null }, { fields: { fields: { total: { value: 5 } } }, key: '7' }, ['key', 'fields', 'total'], 'total Number'],
    ['an event', { version: 3, trigger: 'trigger.event', source: 'order-paid', on: [], named: [{ name: 'total', type: 'number', list: false }], fields: null }, { fields: { fields: { total: { value: 5 } } } }, ['fields', 'total'], 'total Number'],
    ['a flow', { version: 3, trigger: 'trigger.flow', source: 'tenders', on: ['done'], named: [{ name: 'notice.city', type: 'string', list: false }], fields: null }, { fields: { fields: { notice: { fields: { city: { value: 'Vilnius' } } } } }, run: { path: 'input.run' } }, ['run', 'fields', 'notice', 'city'], 'city Text'],
  ])("reads what a flow that starts at %s is given under its fields", async (_source, takes, input, expected, typed) => {
    const root = await panel(input, takes)

    expect(names(root)).toEqual(expected)
    expect(words(root)).toContain(typed)
    expect(words(root)).not.toContain('does not take it')
    expect(words(root)).not.toContain('Text, always')
  })

  // Fails without: an entry given a type, or said not to be taken, while the kept start is read or where it cannot be.
  it.each([
    ['is read', () => new Promise(() => {})],
    ['cannot be read', () => Promise.reject(new Error('gone'))],
  ])('reads the entries by their names alone while the kept start %s', async (_state, answer) => {
    get.mockImplementationOnce(answer)
    const root = await panel({ fields: { fields: { total: { value: 5 } } } }, EVENT)
    await settleTimers()

    expect(names(root)).toEqual(['fields', 'total'])
    expect(words(root)).not.toContain('Number')
    expect(words(root)).not.toContain('does not take it')
  })

  /** What stands under the stored key `input`; null where no such key is drawn. */
  const stored = (root: HTMLElement): string | null => [...root.querySelectorAll('dt')].find((term) => term.textContent === 'input')?.nextElementSibling?.textContent?.replace(/\s/g, '') ?? null

  // Fails without: an input that is no map drawn as entries, or an empty one as an empty block.
  it.each<[unknown, string]>([
    ['a text', 'atext'],
    [['a'], '["a"]'],
    [{}, '{}'],
    [null, 'null'],
  ])('shows an input that is no map of entries as stored: %j', async (input, expected) => {
    const root = await panel(input)

    expect(root.querySelector('dd dl')).toBeNull()
    expect(stored(root)).toBe(expected)
  })

  // Fails without: a key or a block drawn for an input that is not stored.
  it('draws nothing of an input that is not stored', async () => {
    const root = await panel(undefined)

    expect(stored(root)).toBeNull()
    expect(root.querySelector('dd dl')).toBeNull()
  })
})

describe('NodePanel: what a failed step does', () => {
  const GROUP = 'When this step fails'

  async function panel(config: Record<string, unknown>, type = 'agent'): Promise<HTMLElement> {
    const node = stepNode(type, config)
    const { root } = mount({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form: fieldsOf(REGISTRY, type), registry: REGISTRY }) }, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await nextTick()

    return root
  }

  const headings = (root: HTMLElement): string[] => [...root.querySelectorAll(':scope dl > div > dt')].map((dt) => words(dt))

  // Fails without: the group drawn as a built group of settings, in the words of its choices.
  it("shows what a stored step does when it fails, under the group's label", async () => {
    const root = await panel({ try_again: 2, on_failure: 'error' })
    const heading = [...root.querySelectorAll('dt')].find((dt) => words(dt) === GROUP)!

    expect([...heading.nextElementSibling!.querySelectorAll('dl > div')].map((pair) => `${words(pair.querySelector('dt'))}: ${words(pair.querySelector('dd'))}`)).toEqual(['Try again: Twice', 'Then: Leave by the port error'])
    expect(headings(root)).not.toContain('try_again')
    expect(words(root)).not.toContain('No settings.')

    unmount()
    expect(words(await panel({}))).not.toContain(GROUP)
  })

  // Fails without: a key left out only where the group draws it for the type.
  it('keeps a stored key as a plain setting on a type whose group does not draw it', async () => {
    const root = await panel({ on_failure: 'error' }, 'output')

    expect(headings(root)).toEqual(['on_failure'])
    expect(words(root)).not.toContain(GROUP)
  })
})
