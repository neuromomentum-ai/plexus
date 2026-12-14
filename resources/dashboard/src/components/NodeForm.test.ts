import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field, GraphNode, Registry } from '../types'
import NodeForm from './NodeForm.vue'

const RECORD_FORM: Field[] = [
  { key: 'record', label: 'Record', kind: 'choice', help: 'One of the records your application registered in its code.', options: 'records' },
  { key: 'on', label: 'Events', kind: 'names', help: 'At least one.', options: { created: 'Created', updated: 'Updated', deleted: 'Deleted' } },
]
const EVENT_FORM: Field[] = [{ key: 'event', label: 'Event', kind: 'choice', help: 'One of the events your application registered in its code.', options: 'events' }]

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
    { name: 'orders', fields: ['id', 'status', 'total'] },
    { name: 'invoices', fields: ['number'] },
  ],
  events: ['order-paid', 'order-shipped'],
  ...more,
})

const node = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'start', type, known: true, trigger: true, calls_model: false, ports: ['out'], config })

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** Mounts the form for a node as the canvas does: an edit replaces the node's config, and the form is read again from it. */
async function shown(start: GraphNode, form: Field[], registered: Registry | null = registry()): Promise<{ root: HTMLElement; node: GraphNode }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive({ node: start })
  app = createApp({
    render: () =>
      h(NodeForm, {
        node: held.node,
        form,
        stored: { nodes: [start], edges: [] },
        was: start.id,
        versionNumber: 1,
        registry: registered,
        knowledge: [],
        skills: [],
        heldSkills: [],
        heldKnowledge: [],
        graph: { nodes: [held.node], edges: [] },
        problems: [],
        onChange: (config: Record<string, unknown>) => {
          held.node = { ...held.node, config }
        },
      }),
  })
  // NamesField resolves RouterLink when it is drawn; no option here links anywhere.
  app.component('RouterLink', { render: () => null })
  app.mount(root)
  await nextTick()

  return { root, get node() { return held.node } }
}

const group = (root: HTMLElement, label: string): HTMLElement | null =>
  [...root.querySelectorAll<HTMLElement>('div')].find((div) => div.firstElementChild?.textContent === label) ?? null
const codes = (element: HTMLElement): string[] => [...element.querySelectorAll('code, .font-mono')].map((code) => code.textContent ?? '')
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

describe('a record trigger', () => {
  // Fails without: the fields a record may send into a run are not shown beside the record, so a person chooses it blind.
  it('shows the fields of the chosen record, read only, with what they are', async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)
    const fields = group(root, 'Fields that may go')!

    expect(codes(fields)).toEqual(['id', 'status', 'total'])
    expect(fields.textContent).toContain("Read from your application's code and not changed here. No other field of the record goes into a run.")
    expect(fields.querySelector('input, select, textarea')).toBeNull()
  })

  // Fails without: the group stands inside the record's own cell, so the form reads Record, Fields that may go, Events.
  it('draws the group once, after the record and the events, as a labelled group', async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)
    const text = root.textContent!
    const fields = group(root, 'Fields that may go')!

    expect(text.indexOf('Record')).toBeLessThan(text.indexOf('Events'))
    expect(text.indexOf('Events')).toBeLessThan(text.indexOf('Fields that may go'))
    expect(fields.getAttribute('role')).toBe('group')
    expect(root.querySelector(`[id="${fields.getAttribute('aria-labelledby')}"]`)!.textContent).toBe('Fields that may go')
    expect(root.querySelectorAll('[role=group]')).toHaveLength(1)
  })

  // Fails without: the group keeps the first record's fields after another record is chosen.
  it("shows another record's fields at once when it is chosen", async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)

    select(root).value = 'invoices'
    select(root).dispatchEvent(new Event('change'))
    await nextTick()

    expect(codes(group(root, 'Fields that may go')!)).toEqual(['number'])
  })

  // Fails without: a name the registry does not hold is dropped from the choice, or given a group of fields nobody registered.
  it('keeps a stored name that is not registered in the choice and draws no group for it', async () => {
    const { root } = await shown(node('trigger.record', { record: 'carts', on: ['created'] }), RECORD_FORM)

    expect(select(root).selectedOptions[0]!.textContent).toBe('carts (not registered here)')
    expect(group(root, 'Fields that may go')).toBeNull()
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
    expect(group(root, 'Fields that may go')).toBeNull()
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

    expect(group(root, 'Fields that may go')).toBeNull()
  })
})

describe('the conditions and the window of a trigger', () => {
  const WHEN: Field = { key: 'when', label: 'Conditions', kind: 'json', help: 'A list of at most ten, all of which must hold.' }
  const WINDOW: Field = { key: 'coalesce_seconds', label: 'One run for the events of', kind: 'number', help: 'Seconds, from 1 to 3600.' }
  const FORM = [...RECORD_FORM, WHEN, WINDOW]
  const labelled = (root: HTMLElement, label: string) => root.querySelector<HTMLInputElement | HTMLTextAreaElement>(`[id="${[...root.querySelectorAll('label')].find((of) => of.textContent === label)!.htmlFor}"]`)!
  const type = async (control: HTMLInputElement | HTMLTextAreaElement, text: string): Promise<void> => {
    control.value = text
    control.dispatchEvent(new Event('input'))
    await nextTick()
  }

  // Fails without: the JSON field and the number field of the two settings, each with its help.
  it('draws the conditions as JSON and the window as a number, each with its help', async () => {
    const { root } = await shown(node('trigger.record', { record: 'orders', on: ['updated'], when: [{ field: 'status', equals: 'paid' }], coalesce_seconds: 30 }), FORM)
    const [conditions, seconds] = [labelled(root, 'Conditions'), labelled(root, 'One run for the events of')]

    expect(conditions.tagName).toBe('TEXTAREA')
    expect(JSON.parse(conditions.value)).toEqual([{ field: 'status', equals: 'paid' }])
    expect([seconds.type, seconds.value]).toEqual(['number', '30'])
    expect([describing(root, conditions), describing(root, seconds)]).toEqual([WHEN.help, WINDOW.help])
  })

  // Fails without: an emptied field taking its key out of the settings; `[]` and null are no way to write that there is none.
  it('writes a typed list and a number, and takes the keys out when they are emptied', async () => {
    const start = { record: 'orders', on: ['updated'] }
    const form = await shown(node('trigger.record', start), FORM)

    await type(labelled(form.root, 'Conditions'), '[{"field": "status", "changed": true}]')
    await type(labelled(form.root, 'One run for the events of'), '60')
    expect(form.node.config).toEqual({ ...start, when: [{ field: 'status', changed: true }], coalesce_seconds: 60 })

    await type(labelled(form.root, 'Conditions'), '[]')
    await type(labelled(form.root, 'One run for the events of'), '')
    expect(form.node.config).toStrictEqual(start)

    await type(labelled(form.root, 'Conditions'), '[{"field": "status", "changed": true}]')
    await type(labelled(form.root, 'Conditions'), '')
    expect(form.node.config).toStrictEqual(start)
  })
})

describe('an event trigger', () => {
  // Fails without: the form does not say what the application's code answers for the chosen event.
  it('says where the fields of a registered event come from', async () => {
    const { root } = await shown(node('trigger.event', { event: 'order-paid' }), EVENT_FORM)
    const fields = group(root, 'Fields that may go')!

    expect(fields.textContent).toContain("What your application's code answers for this event.")
    expect(fields.textContent).toContain('Not changed here.')
  })

  // Fails without: an event nobody registered is given the sentence of one that is registered.
  it('draws no group for an event that is not registered, and keeps its name', async () => {
    const { root } = await shown(node('trigger.event', { event: 'cart-left' }), EVENT_FORM)

    expect(select(root).selectedOptions[0]!.textContent).toBe('cart-left (not registered here)')
    expect(group(root, 'Fields that may go')).toBeNull()
  })

  // Fails without: with no event registered the form says nothing of how to register one.
  it('says how to register an event where none is', async () => {
    const { root } = await shown(node('trigger.event', {}), EVENT_FORM, registry({ events: [] }))
    const sentence = [...root.querySelectorAll('p')].find((p) => p.textContent?.startsWith('No event is registered.'))!

    expect(sentence.textContent).toBe('No event is registered. Your application registers one in its code with Plexus::event().')
    expect(sentence.querySelector('code, .font-mono')!.textContent).toBe('Plexus::event()')
    expect(describing(root, select(root))).toContain('No event is registered.')
    expect(group(root, 'Fields that may go')).toBeNull()
  })
})
