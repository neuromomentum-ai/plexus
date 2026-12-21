import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field, GraphNode, Registry } from '../types'
import NodePanel from './NodePanel.vue'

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

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(form: Field[] | undefined): Promise<HTMLElement> {
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(NodePanel, { graph: { nodes: [agent], edges: [] }, node: agent, scrolls: false, form, registry: null }) })
  app.component('RouterLink', { render: () => null })
  app.mount(root)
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
  const MODEL: Field = { key: 'model', label: 'Model', kind: 'choice', options: 'models' }
  const thinking: GraphNode = {
    ...agent,
    config: { instructions: 'Answer.', output: { type: 'object', required: ['text'] }, model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } },
  }

  async function panel(): Promise<HTMLElement> {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [thinking], edges: [] }, node: thinking, scrolls: false, form: [INSTRUCTIONS, MODEL], registry: null }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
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
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry: null }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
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
    const root = document.createElement('div')
    document.body.append(root)
    const held = reactive({ node: route([{ port: 'urgent', path: 'input.urgent', equals: true }]) })
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [held.node], edges: [] }, node: held.node, scrolls: false, form: [CASES], registry: null }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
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
    app?.unmount()
    document.body.innerHTML = ''
    expect((await panel(route([{ port: 'urgent', path: 'input.urgent', equals: true }]), undefined)).querySelector('ol[aria-label="Cases"]')).toBeNull()
  })
})

describe("NodePanel: a stored trigger's conditions", () => {
  const WHEN: Field = { key: 'when', label: 'Conditions', kind: 'conditions' }
  const start = (when: unknown): GraphNode => ({ id: 'start', type: 'trigger.event', known: true, trigger: true, calls_model: false, ports: ['out'], config: { event: 'order-paid', when } })

  async function panel(node: GraphNode, form: Field[] | undefined): Promise<HTMLElement> {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry: null }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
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
    app?.unmount()
    document.body.innerHTML = ''
    expect((await panel(start([{ field: 'status', equals: 'paid' }]), undefined)).querySelector('ol[aria-label="Conditions"]')).toBeNull()
  })
})

describe("NodePanel: a stored tool's arguments and an output's data", () => {
  const ARGUMENTS: Field = { key: 'arguments', label: 'Arguments', kind: 'arguments' }
  const DATA: Field = { key: 'data', label: 'Data', kind: 'values' }
  const step = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'step', type, known: true, trigger: false, calls_model: false, ports: ['out'], config })

  async function panel(node: GraphNode, form: Field[] | undefined): Promise<HTMLElement> {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry: null }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
    await nextTick()

    return root
  }

  // Fails without: the stored arguments and data drawn as names with their pieces where the form names them, in the place of their JSON.
  it('draws stored arguments and data as names with their pieces where the form names them', async () => {
    const tool = await panel(step('tool', { tool: 'read_feed', arguments: { feeds: '{{ input.text }}' } }), [ARGUMENTS])

    expect(tool.querySelector('dl[aria-label="Arguments"] dt')!.textContent).toBe('feeds')
    expect(tool.querySelector('dl[aria-label="Arguments"] [data-path]')!.getAttribute('data-path')).toBe('input.text')
    app?.unmount()
    document.body.innerHTML = ''

    const output = await panel(step('output', { data: { order: 'a' } }), [DATA])

    expect(output.querySelector('dl[aria-label="Data"] dt')!.textContent).toBe('order')
  })

  // A pin: data rows cannot draw, or a panel with no form, show the JSON as stored.
  it('shows data rows cannot draw, or with no form, as stored', async () => {
    expect((await panel(step('output', { data: ['order'] }), [DATA])).querySelector('dl[aria-label="Data"]')).toBeNull()
    app?.unmount()
    document.body.innerHTML = ''
    expect((await panel(step('output', { data: { order: 'a' } }), undefined)).querySelector('dl[aria-label="Data"]')).toBeNull()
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
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form: FORM, registry: null }) })
    app.mount(root)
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
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [odd], edges: [] }, node: odd, scrolls: false, form: [...FORM, { key: 'none', label: 'None', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'text' }] }], registry: null }) })
    app.mount(root)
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
  const trigger = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'start', type, known: true, trigger: true, calls_model: false, ports: ['out'], config })

  async function panel(node: GraphNode, form: Field[]): Promise<HTMLElement> {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form, registry, slug: 'order-note' }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
    await vi.waitFor(() => expect(root.querySelector('[role="group"]')).not.toBeNull())
    await nextTick()

    return root
  }

  const given = (root: HTMLElement): HTMLElement => [...root.querySelectorAll<HTMLElement>('[role="group"]')].find((group) => group.textContent?.includes('What a run is given'))!
  const linesOf = (group: HTMLElement): string[] => [...group.querySelectorAll('li')].map((line) => line.textContent!.replace(/\s+/g, ' ').trim())

  // Fails without: the read-only panel of a record trigger saying what a run is given, as the editor's form does.
  it("says a stored record trigger's lines, read from the registry", async () => {
    const root = await panel(trigger('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)

    expect(given(root).textContent).toContain('Named where your application registers the record, and read here.')
    expect(linesOf(given(root))).toEqual(['record Text, always orders', 'event Text, one of created', 'key Text', 'fields › id Whole number', 'fields › status Text', 'changed List of texts'])
  })

  // Fails without: an event that names no field read from the flow's newest kept start, as the editor's form reads it.
  it("reads a stored event trigger's fields from the flow's newest kept start", async () => {
    get.mockResolvedValue({ fields: [{ name: 'total', type: 'number', list: false }] })
    const root = await panel(trigger('trigger.event', { event: 'order-shipped' }), EVENT_FORM)

    await vi.waitFor(() => expect(linesOf(given(root))).toEqual(['event Text, always order-shipped', 'fields › total Number']))
    expect(get).toHaveBeenCalledWith('flows/order-note/event-fields/order-shipped')
  })
})

describe("NodePanel's stored temperature", () => {
  const MODEL: Field = { key: 'model', label: 'Model', kind: 'choice', options: 'models' }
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
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [node], edges: [] }, node, scrolls: false, form: [MODEL], registry }) })
    app.mount(root)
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
    app!.unmount()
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
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(NodePanel, { graph: { nodes: [answering], edges: [] }, node: answering, scrolls: false, form, registry: null }) })
    app.component('RouterLink', { render: () => null })
    app.mount(root)
    await nextTick()

    return root
  }

  // Fails without: the answer's branch in the panel, so a stored answer is drawn as its JSON and not as a line a field.
  it('says the answer a line a field where the form names it, and as stored where it does not', async () => {
    const said = await panel([OUTPUT])

    expect(said.querySelector('pre')).toBeNull()
    expect(said.textContent).toContain('Text, required, one of answer, decline')
    app?.unmount()
    document.body.innerHTML = ''

    const stored = await panel([])

    expect(stored.querySelector('pre')?.textContent).toContain('"properties"')
  })
})
