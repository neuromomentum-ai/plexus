import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { ApiError } from '../api'
import type { Graph } from '../graph/edit'
import type { Field, GraphNode, Registry, TypedName } from '../types'
import { stubLayout } from '../values/fixture'
import NodeForm from './NodeForm.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const RECORD_FORM: Field[] = [
  { key: 'record', label: 'Record', kind: 'choice', help: 'One of the records your application registered in its code.', options: 'records' },
  { key: 'on', label: 'Events', kind: 'names', help: 'At least one.', options: { created: 'Created', updated: 'Updated', deleted: 'Deleted' } },
]
const EVENT_FORM: Field[] = [{ key: 'event', label: 'Event', kind: 'choice', help: 'One of the events your application registered in its code.', options: 'events' }]

const untyped = (name: string): TypedName => ({ name, type: 'any', list: false })

const registry = (more: Partial<Registry> = {}): Registry => ({
  nodes: [],
  tools: [],
  guards: [],
  histories: [],
  sources: [],
  models: [],
  default_model: null,
  skills: [],
  tool_details: [],
  records: [
    {
      name: 'orders',
      fields: ['id', 'status', 'total'],
      typed: [{ name: 'id', type: 'integer', list: false }, { name: 'status', type: 'string', list: false }, untyped('total')],
    },
    { name: 'invoices', fields: ['number'], typed: [untyped('number')] },
  ],
  events: ['order-paid', 'order-shipped'],
  ...more,
})

const node = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'start', type, known: true, trigger: true, calls_model: false, ports: ['out'], config })

let app: App | null = null

beforeEach(() => {
  get.mockReset().mockResolvedValue({ fields: [] })
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** Mounts the form for a node as the canvas does: an edit replaces the node's config, and the form is read again from it. */
async function shown(start: GraphNode, form: Field[], registered: Registry | null = registry(), others: Graph = { nodes: [], edges: [] }): Promise<{ root: HTMLElement; node: GraphNode; changes: Record<string, unknown>[]; give: (config: Record<string, unknown>) => Promise<void> }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive({ node: start })
  const changes: Record<string, unknown>[] = []
  app = createApp({
    render: () =>
      h(NodeForm, {
        node: held.node,
        slug: 'order-follow-up',
        form,
        stored: { nodes: [start], edges: [] },
        was: start.id,
        versionNumber: 1,
        registry: registered,
        knowledge: [],
        skills: [],
        heldSkills: [],
        heldKnowledge: [],
        graph: { nodes: [...others.nodes, held.node], edges: others.edges },
        problems: [],
        onChange: (config: Record<string, unknown>) => {
          changes.push(config)
          held.node = { ...held.node, config }
        },
      }),
  })
  // NamesField resolves RouterLink when it is drawn; no option here links anywhere.
  app.component('RouterLink', { render: () => null })
  app.mount(root)
  await nextTick()

  /** A config the form did not make, as an Undo gives it back. */
  const give = async (config: Record<string, unknown>): Promise<void> => {
    held.node = { ...held.node, config }
    await nextTick()
    await nextTick()
  }

  return { root, get node() { return held.node }, changes, give }
}

const group = (root: HTMLElement, label: string): HTMLElement | null =>
  [...root.querySelectorAll<HTMLElement>('div')].find((div) => div.firstElementChild?.textContent === label) ?? null
const select = (root: HTMLElement): HTMLSelectElement => root.querySelector('select')!
const tick = async (root: HTMLElement, label: string): Promise<void> => {
  const box = [...root.querySelectorAll<HTMLInputElement>('input[type=checkbox]')].find((input) => input.closest('label')?.textContent?.trim() === label)!
  box.click()
  await nextTick()
}
const describing = (root: HTMLElement, control: Element): string =>
  (control.getAttribute('aria-describedby') ?? '')
    .split(' ')
    .map((id) => root.querySelector(`[id="${id}"]`)?.textContent ?? '')
    .join(' ')

const GIVEN = 'What a run is given'
/** The lines of the group of what a run is given, their spaces made one. */
const linesOf = (element: HTMLElement): string[] => [...element.querySelectorAll('li')].map((line) => line.textContent!.replace(/\s+/g, ' ').trim())

describe('a record trigger', () => {
  // Fails without: what a run of the chosen record is given, with the types the registration names, shown beside the record.
  it("draws the seven lines of what a run is given, read only, under the note of where they are named", async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created', 'updated'] }), RECORD_FORM)
    const fields = group(root, GIVEN)!

    expect(linesOf(fields)).toEqual([
      'record Text, always orders',
      'event Text, one of created, updated',
      'key Text',
      'fields › id Whole number',
      'fields › status Text',
      'fields › total any value: its type is not named',
      'changed List of texts',
    ])
    expect(fields.textContent).toContain('Named where your application registers the record, and read here.')
    expect(fields.querySelector('input, select, textarea, button')).toBeNull()
  })

  // Fails without: the group stands inside the record's own cell, so the form reads Record, What a run is given, Events.
  it('draws the group once, after the record and the events, as a labelled group', async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)
    const text = root.textContent!
    const fields = group(root, GIVEN)!

    expect(text.indexOf('Record')).toBeLessThan(text.indexOf('Events'))
    expect(text.indexOf('Events')).toBeLessThan(text.indexOf(GIVEN))
    expect(fields.getAttribute('role')).toBe('group')
    expect(root.querySelector(`[id="${fields.getAttribute('aria-labelledby')}"]`)!.textContent).toBe(GIVEN)
    expect(root.querySelectorAll('[role=group]')).toHaveLength(1)
  })

  // Fails without: the group keeps the first record's fields after another record is chosen, or its events after another is ticked.
  it("shows another record's fields, and the events as ticked, at once", async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)

    select(root).value = 'invoices'
    select(root).dispatchEvent(new Event('change'))
    await nextTick()
    await tick(root, 'Deleted')

    expect(linesOf(group(root, GIVEN)!)).toEqual(['record Text, always invoices', 'event Text, one of created, deleted', 'key Text', 'fields › number any value: its type is not named', 'changed List of texts'])
  })

  // Fails without: a name the registry does not hold is dropped from the choice, or given a group of fields nobody registered.
  it('keeps a stored name that is not registered in the choice and draws no group for it', async () => {
    const { root } = await shown(node('trigger.record', { record: 'carts', on: ['created'] }), RECORD_FORM)

    expect(select(root).selectedOptions[0]!.textContent).toBe('carts (not registered here)')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: with no record registered the form says nothing of how to register one, or loses the stored choice.
  it('says how to register a record where none is, keeps the choice and ties the sentence to it', async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM, registry({ records: [] }))
    const sentence = [...root.querySelectorAll('p')].find((p) => p.textContent?.startsWith('No record is registered.'))!

    expect(sentence.textContent).toBe('No record is registered. Your application registers one in its code with Plexus::record().')
    expect(sentence.querySelector('code, .font-mono')!.textContent).toBe('Plexus::record()')
    expect(select(root).selectedOptions[0]!.textContent).toBe('orders (not registered here)')
    expect(describing(root, select(root))).toContain('No record is registered.')
    expect(root.textContent).not.toContain('One of the records your application registered in its code.')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: the registry's arrival is mistaken for an empty one, so the sentence shows while it is still being read.
  it('says nothing of registering one before the registry has arrived', async () => {
    const { root } = await shown(node('trigger.record', {}), RECORD_FORM, null)

    expect(root.textContent).not.toContain('No record is registered.')
    expect(root.textContent).toContain('One of the records your application registered in its code.')
  })

  // Fails without: the events are written in the order they were ticked, so two people who set alike make two versions.
  it('writes the events in the order created, updated, deleted whatever the order of the ticks', async () => {
    const form = await shown(node('trigger.record', { record: 'orders' }), RECORD_FORM)
    const { root } = form
    const events = () => form.node.config.on

    await tick(root, 'Deleted')
    await tick(root, 'Created')
    expect(events()).toEqual(['created', 'deleted'])
    await tick(root, 'Updated')
    expect(events()).toEqual(['created', 'updated', 'deleted'])
  })

  // Fails without: a stored event outside the three is moved before them, or dropped, when another is ticked.
  it('keeps a stored event of another name after the three', async () => {
    const form = await shown(node('trigger.record', { record: 'orders', on: ['archived', 'deleted'] }), RECORD_FORM)

    await tick(form.root, 'Created')

    expect(form.node.config.on).toEqual(['created', 'deleted', 'archived'])
  })

  // Fails without: the order of the three is imposed on a host's own node type, whose version hash holds its own order.
  it("leaves a host's own node type with the order as ticked", async () => {
    const form = await shown(node('acme.watch', { record: 'orders' }), RECORD_FORM)

    await tick(form.root, 'Deleted')
    await tick(form.root, 'Created')

    expect(form.node.config.on).toEqual(['deleted', 'created'])
  })

  // Fails without: a host's own type that chooses among records is promised that these fields go into a run.
  it("draws no group for a host's own node type", async () => {
    const { root } = await shown(node('acme.watch', { record: 'orders' }), RECORD_FORM)

    expect(group(root, GIVEN)).toBeNull()
  })
})

describe('the conditions and the window of a trigger', () => {
  const WHEN: Field = { key: 'when', label: 'Conditions', kind: 'conditions', help: 'At most ten, all of which must hold. With none, every event counts.' }
  const WINDOW: Field = { key: 'coalesce_seconds', label: 'One run for the events of', kind: 'number', help: 'Seconds, from 1 to 3600.' }
  const FORM = [...RECORD_FORM, WHEN, WINDOW]
  const labelled = (root: HTMLElement, label: string) => root.querySelector<HTMLInputElement | HTMLSelectElement>(`[id="${[...root.querySelectorAll('label')].find((of) => of.textContent?.trim() === label)!.htmlFor}"]`)!
  const conditions = (root: HTMLElement): HTMLElement => root.querySelector<HTMLElement>('[role="group"][aria-labelledby$="-label"]')!
  const type = async (control: HTMLInputElement, text: string): Promise<void> => {
    control.value = text
    control.dispatchEvent(new Event('input'))
    await nextTick()
  }
  const press = async (root: HTMLElement, name: string): Promise<void> => {
    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === name)!.click()
    await nextTick()
    await nextTick()
  }

  // Fails without: the conditions drawn as rows of the record's fields, with their help once, and the window as a number.
  it('draws the conditions as rows and the window as a number, each with its help', async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['updated'], when: [{ field: 'status', equals: 'paid' }], coalesce_seconds: 30 }), FORM)
    const seconds = labelled(root, 'One run for the events of') as HTMLInputElement

    expect(labelled(root, 'Field').value).toBe('status')
    expect([...(labelled(root, 'Field') as HTMLSelectElement).options].map((option) => option.value)).toEqual(['id', 'status', 'total'])
    expect([seconds.type, seconds.value]).toEqual(['number', '30'])
    expect([describing(root, conditions(root)), describing(root, seconds)]).toEqual([WHEN.help, WINDOW.help])
    expect(root.textContent!.split(WHEN.help!)).toHaveLength(2)
  })

  // Fails without: a condition written as the trigger stores it, and the key taken out with the last row, never an empty list.
  it('writes a condition and a number, and takes the keys out when they are emptied', async () => {
    const start = { record: 'orders', on: ['updated'] }
    const form = await shown(node('trigger.record', start), FORM)

    await press(form.root, 'Add a condition')
    const field = labelled(form.root, 'Field') as HTMLSelectElement
    field.value = 'status'
    field.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()
    await type(form.root.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!, 'paid')
    await type(labelled(form.root, 'One run for the events of') as HTMLInputElement, '60')
    expect(form.node.config).toEqual({ ...start, when: [{ field: 'status', equals: 'paid' }], coalesce_seconds: 60 })

    await press(form.root, 'Remove')
    await type(labelled(form.root, 'One run for the events of') as HTMLInputElement, '')
    expect(form.node.config).toStrictEqual(start)
  })

  // Fails without: the one read of the event's kept fields given to the conditions, whose field then offers them.
  it("offers an event's kept fields where its registration names none", async () => {
    get.mockResolvedValue({ fields: [{ name: 'who', type: 'string', list: false }] })
    const { root } = await shown(node('trigger.event', { event: 'order-shipped', when: [{ field: 'who', equals: 'x' }] }), [...EVENT_FORM, WHEN], registry({ event_details: [{ name: 'order-shipped', holds: [] }] }))
    await vi.waitFor(() => expect(labelled(root, 'Field').tagName).toBe('SELECT'))

    expect([...(labelled(root, 'Field') as HTMLSelectElement).options].map((option) => option.text)).toEqual(['who (Text)'])
    expect(get).toHaveBeenCalledTimes(1)
  })
})

describe('an event trigger', () => {
  const holding = registry({ event_details: [{ name: 'order-paid', holds: [{ name: 'total', type: 'number', list: false }] }, { name: 'order-shipped', holds: [] }] })
  /** The group once the read of a kept start, where there is one, has answered. */
  const given = async (root: HTMLElement): Promise<HTMLElement> => {
    await vi.waitFor(() => expect(group(root, GIVEN)?.querySelector('p')).not.toBeNull())

    return group(root, GIVEN)!
  }

  // Fails without: the fields the registration says the event holds, said as a record's are, and no read of a start for them.
  it('says the fields the registration names, and where they are named', async () => {
    const { root } = await shown(node('trigger.event', { event: 'order-paid' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(linesOf(fields)).toEqual(['event Text, always order-paid', 'fields › total Number'])
    expect(fields.textContent).toContain('Named where your application registers the event, and read here.')
    expect(get).not.toHaveBeenCalled()
  })

  // Fails without: the one read of the fields of the flow's newest kept start of the event, where the registration names none.
  it('reads the fields of the newest start the flow kept where the registration names none, and says so', async () => {
    get.mockResolvedValue({ fields: [{ name: 'order', type: 'integer', list: false }] })
    const { root } = await shown(node('trigger.event', { event: 'order-shipped' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(get).toHaveBeenCalledWith('flows/order-follow-up/event-fields/order-shipped')
    expect(linesOf(fields)).toEqual(['event Text, always order-shipped', 'fields › order Whole number'])
    expect(fields.textContent).toContain('Read from the newest start this flow has kept.')
  })

  // Fails without: an event nothing names the fields of drawn as if it held none, with no word that nothing is known.
  it('says that nothing names its fields yet where neither the registration nor a kept start does', async () => {
    const { root } = await shown(node('trigger.event', { event: 'order-shipped' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(linesOf(fields)).toEqual(['event Text, always order-shipped'])
    expect(fields.textContent).toContain('Nothing says which fields it holds yet.')
  })

  // Fails without: a failed read of the kept start said as a failure, not as an event nothing names.
  it('says that its fields could not be read where the read of the kept start fails', async () => {
    get.mockRejectedValue(new ApiError(500))
    const { root } = await shown(node('trigger.event', { event: 'order-shipped' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(linesOf(fields)).toEqual(['event Text, always order-shipped'])
    expect(fields.textContent).toContain('The fields of the event order-shipped could not be read: try once more, or reload the page.')
    expect(fields.textContent).not.toContain('Nothing says which fields it holds yet.')
  })

  // Fails without: an event nobody registered is given the sentence of one that is registered.
  it('draws no group for an event that is not registered, and keeps its name', async () => {
    const { root } = await shown(node('trigger.event', { event: 'cart-left' }), EVENT_FORM)

    expect(select(root).selectedOptions[0]!.textContent).toBe('cart-left (not registered here)')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: with no event registered the form says nothing of how to register one.
  it('says how to register an event where none is', async () => {
    const { root } = await shown(node('trigger.event', {}), EVENT_FORM, registry({ events: [] }))
    const sentence = [...root.querySelectorAll('p')].find((p) => p.textContent?.startsWith('No event is registered.'))!

    expect(sentence.textContent).toBe('No event is registered. Your application registers one in its code with Plexus::event().')
    expect(sentence.querySelector('code, .font-mono')!.textContent).toBe('Plexus::event()')
    expect(describing(root, select(root))).toContain('No event is registered.')
    expect(group(root, GIVEN)).toBeNull()
  })
})

describe("a trigger's input", () => {
  const INPUT_FORM: Field[] = [{ key: 'input', label: 'Input', kind: 'fields', help: 'What a run of this flow is given, as named fields.' }]
  const press = async (root: HTMLElement, name: string): Promise<void> => {
    ;[...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)!.click()
    await nextTick()
    await nextTick()
  }
  const input = (root: HTMLElement): HTMLElement => {
    const label = [...root.querySelectorAll('span')].find((span) => span.textContent === 'Input')!

    return root.querySelector<HTMLElement>(`[aria-labelledby="${label.id}"]`)!
  }

  // Fails without: the fields kind drawn by the JSON box of a kind the form does not know.
  it("draws a manual trigger's input as rows, and no JSON box for it", async () => {
    const { root } = await shown(node('trigger.manual', {}), INPUT_FORM)

    expect(input(root).getAttribute('role')).toBe('group')
    expect(input(root).querySelector('textarea')).toBeNull()
    expect([...root.querySelectorAll('button')].some((one) => one.textContent?.trim() === 'Add a field')).toBe(true)
    expect(root.textContent).toContain('What a run of this flow is given, as named fields.')
  })

  // Fails without: an empty list or another object left behind, so the draft's hash is not that of the graph never edited.
  it('leaves the config as it began after a field is added and removed', async () => {
    const start = { label: 'kept' }
    const form = await shown(node('trigger.manual', start), INPUT_FORM)

    await press(form.root, 'Add a field')
    expect(form.node.config).toEqual({ label: 'kept', input: [{ name: '', type: 'string' }] })
    await press(form.root, 'Remove this field')

    expect(form.node.config).toStrictEqual(start)
  })

  // Fails without: a stored input rows cannot draw being typed over, or emptied in more than one step of Undo.
  it('shows a stored input rows cannot draw, empties it in one edit, and shows it again when that edit is undone', async () => {
    const form = await shown(node('trigger.manual', { input: 'x' }), INPUT_FORM)

    expect(input(form.root).querySelector('input, textarea, select')).toBeNull()
    expect(input(form.root).querySelector('pre')!.textContent).toBe('"x"')
    await press(form.root, 'Start with rows')

    expect(form.changes).toEqual([{}])
    await form.give({ input: 'x' })
    expect(input(form.root).querySelector('pre')!.textContent).toBe('"x"')
    expect(form.root.textContent).toContain('Rows cannot draw this setting as it is stored.')
  })

  // Fails without: an emptied field given back the stored empty value, so "Start with rows" leaves `{}` that the save refuses.
  it('takes out a stored empty object that rows cannot draw', async () => {
    const form = await shown(node('trigger.manual', { input: {} }), INPUT_FORM)

    await press(form.root, 'Start with rows')

    expect(form.changes).toEqual([{}])
  })
})

describe("the fields of the graph's trigger, for the values a field offers", () => {
  const AGENT: GraphNode = { id: 'answer', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: {} }
  const triggers = (more: Partial<Registry> = {}): Registry =>
    registry({
      nodes: [
        { type: 'trigger.event', trigger: true, calls_model: false, form: EVENT_FORM },
        { type: 'trigger.manual', trigger: true, calls_model: false, form: [] },
      ],
      event_details: [{ name: 'order-paid', holds: [{ name: 'total', type: 'number', list: false }] }, { name: 'order-shipped', holds: [] }],
      ...more,
    })
  const before = (trigger: GraphNode): Graph => ({ nodes: [trigger], edges: [{ from: trigger.id, port: 'out', to: 'answer' }] })

  // Fails without: the read keyed on the graph's trigger, so a node after an event trigger is offered the fields its kept start names.
  it("reads the kept start's fields once on an agent's panel, where the graph's trigger is an event nothing names", async () => {
    await shown(AGENT, [], triggers(), before(node('trigger.event', { event: 'order-shipped' })))

    await vi.waitFor(() => expect(get).toHaveBeenCalledTimes(1))
    expect(get).toHaveBeenCalledWith('flows/order-follow-up/event-fields/order-shipped')
  })

  // Fails without: the read kept to an event the registration names no field of.
  it('reads nothing where the trigger is manual, or its event names its fields', async () => {
    await shown(AGENT, [], triggers(), before(node('trigger.manual', {})))
    app?.unmount()
    await shown(AGENT, [], triggers(), before(node('trigger.event', { event: 'order-paid' })))
    await nextTick()

    expect(get).not.toHaveBeenCalled()
  })
})

describe('a text with values', () => {
  const AGENT_FORM: Field[] = [
    { key: 'instructions', label: 'Instructions', kind: 'long_text', help: 'The system instructions the model is given.' },
    { key: 'prompt', label: 'Prompt', kind: 'long_text', help: 'The message the model is asked.', template: true, default: '{{ input.text }}' },
  ]
  const agent = (config: Record<string, unknown>): GraphNode => ({ id: 'answer', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config })
  const named = (root: HTMLElement, label: string): Element => {
    const by = [...root.querySelectorAll('label, span')].find((one) => one.textContent === label)!

    return by instanceof HTMLLabelElement ? root.querySelector(`[id="${by.htmlFor}"]`)! : root.querySelector(`[aria-labelledby="${by.id}"]`)!
  }

  beforeAll(() => {
    stubLayout()
  })

  // Fails without: the long_text branch that draws a field with `template` by the editor, and any other by a textarea.
  it("draws an agent's Prompt by the editor and its Instructions by a textarea, and a host's long text by a textarea", async () => {
    const { root } = await shown(agent({ instructions: 'Be brief.', prompt: 'Sort {{ input.text }}' }), AGENT_FORM)

    expect(named(root, 'Prompt').getAttribute('role')).toBe('textbox')
    expect(named(root, 'Prompt').getAttribute('contenteditable')).toBe('true')
    expect(named(root, 'Instructions').tagName).toBe('TEXTAREA')
    app?.unmount()

    const host = await shown(node('acme.note', { body: '{{ input.text }}' }), [{ key: 'body', label: 'Body', kind: 'long_text' }])
    expect(named(host.root, 'Body').tagName).toBe('TEXTAREA')
  })

  // Fails without: the help of a text with values said once, after the field's own.
  it("says the field's own help, then how a value is put in, once", async () => {
    const { root } = await shown(agent({}), AGENT_FORM)

    expect(root.textContent!.split('The message the model is asked.')).toHaveLength(2)
    expect(root.textContent).toContain('The message the model is asked. Type the words; put a value of the run in with the button, or by typing {{.')
  })
})

describe("a condition's cases", () => {
  const CASES_FORM: Field[] = [{ key: 'cases', label: 'Cases', kind: 'cases', help: 'Tried in order. The first that holds names the port the run leaves by. Required.' }]
  const condition = (config: Record<string, unknown>): GraphNode => ({ id: 'route', type: 'condition', known: true, trigger: false, calls_model: false, ports: ['else'], config })
  const press = async (root: HTMLElement, name: string): Promise<void> => {
    ;[...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === name)!.click()
    await nextTick()
    await nextTick()
  }

  // Fails without: the cases kind drawn by the JSON box of a kind the form does not know, with its help said twice.
  it('draws the cases as rows, its help once, and no JSON box for them', async () => {
    const { root } = await shown(condition({ cases: [{ port: 'urgent', path: 'input.text', equals: 'now' }] }), CASES_FORM)
    const label = [...root.querySelectorAll('span')].find((span) => span.textContent === 'Cases')!
    const cases = root.querySelector<HTMLElement>(`[aria-labelledby="${label.id}"]`)!

    expect(cases.getAttribute('role')).toBe('group')
    expect(cases.querySelector('textarea')).toBeNull()
    expect(cases.querySelector('legend')!.textContent!.trim()).toBe('urgent')
    expect(root.textContent!.split('Tried in order.')).toHaveLength(2)
  })

  // Fails without: an emptied field given back the stored null, so "Start with rows" leaves what rows cannot draw.
  it('takes out stored cases rows cannot draw when started with rows', async () => {
    const form = await shown(condition({ cases: null }), CASES_FORM)

    await press(form.root, 'Start with rows')

    expect(form.changes).toEqual([{}])
  })

  // Fails without: a number box with no number in a case flagging the field, so the draft is not saved.
  it('flags the cases while a compared number holds none', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const flagged: [string, boolean][] = []
    const route = condition({ cases: [{ port: 'many', path: 'input.count', equals: 5 }] })
    app = createApp({
      render: () =>
        h(NodeForm, {
          node: route,
          slug: 'route',
          form: CASES_FORM,
          stored: { nodes: [route], edges: [] },
          was: 'route',
          versionNumber: 1,
          registry: registry(),
          knowledge: [],
          skills: [],
          heldSkills: [],
          heldKnowledge: [],
          graph: { nodes: [route], edges: [] },
          problems: [],
          onInvalid: (key: string, is: boolean) => flagged.push([key, is]),
        }),
    })
    app.mount(root)
    await nextTick()

    const box = root.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!
    box.value = 'many'
    box.dispatchEvent(new Event('input'))
    await nextTick()

    expect(flagged).toEqual([['cases', true]])
  })
})

describe("a tool's arguments and an output's data", () => {
  const TOOL_FORM: Field[] = [
    { key: 'tool', label: 'Tool', kind: 'choice', help: 'The name of a registered tool. Required.', options: 'tools' },
    { key: 'arguments', label: 'Arguments', kind: 'arguments', help: 'The arguments the tool takes, as the tool names them. Each reaches the tool as a text.' },
  ]
  const DATA_FORM: Field[] = [{ key: 'data', label: 'Data', kind: 'values', help: "Extra named values of the answer. The names text, fixed, ended_at and route are the output's own and may not be used." }]
  const step = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'step', type, known: true, trigger: false, calls_model: false, ports: ['out'], config })
  const tools = registry({ tools: ['read_feed'], tool_details: [{ name: 'read_feed', description: null, brought_by: [], arguments: [{ name: 'feeds', description: 'The feeds to read.' }] }] })
  const press = async (root: HTMLElement, name: string): Promise<void> => {
    ;[...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === name)!.click()
    await nextTick()
    await nextTick()
  }

  // Fails without: the arguments kind drawn by the JSON box, with the server's help said beside the field's own.
  it("draws the chosen tool's arguments, its help once, and no JSON box for them", async () => {
    const { root } = await shown(step('tool', { tool: 'read_feed', arguments: { feeds: 'tech' } }), TOOL_FORM, tools)
    const group = root.querySelector<HTMLElement>('[role=group]')!

    expect(group.querySelector('textarea')).toBeNull()
    expect(document.getElementById(group.querySelector('[role=textbox]')!.getAttribute('aria-labelledby')!)!.textContent).toBe('feeds')
    expect(root.textContent).toContain('The arguments read_feed takes, as the tool names them.')
    expect(root.textContent).not.toContain('The arguments the tool takes')
  })

  // Fails without: the data kind drawn by the JSON box, with its help said twice.
  it('draws the data as rows, its help once', async () => {
    const { root } = await shown(step('output', { data: { order: 'a' } }), DATA_FORM)

    expect(root.querySelector('legend')!.textContent!.trim()).toBe('order')
    expect(root.textContent!.split('Extra named values of the answer.')).toHaveLength(2)
  })

  // Fails without: an emptied field given back the stored empty text, so "Start with rows" leaves what rows cannot draw.
  it('takes out stored data rows cannot draw when started with rows', async () => {
    const form = await shown(step('output', { data: '' }), DATA_FORM)

    await press(form.root, 'Start with rows')

    expect(form.changes).toEqual([{}])
  })
})
