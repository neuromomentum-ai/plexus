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
