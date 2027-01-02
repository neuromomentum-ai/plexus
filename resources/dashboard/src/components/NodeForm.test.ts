import { EditorView } from '@codemirror/view'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, reactive, ref, type VNode } from 'vue'
import { ApiError } from '../api'
import { BUILT_IN_TYPES } from '../graph/builtIn'
import type { Graph } from '../graph/edit'
import { failureFieldsOf, fieldsOf, sectionsOf } from '../registry'
import type { Field, GraphNode, GuardDetail, Registry, ReturnedField, TypedName } from '../types'
import { stubLayout } from '../values/fixture'
import NodeForm from './NodeForm.vue'
import { NO_FALLBACK, button, choicesOf, choose, control, describedLines, describing, linesOf, mountsApps, press, settle, settleTimers, type, typeNoNumber, NoLinkStub, AnchorStub, words } from '../testing'
import { provideOpenGroups } from '../graph/openGroups'
import { stepNode, triggerNode } from '../graph/testing'
import { GUARD_LIMIT, REGISTRY, WITHHOLD, agentForm, classBox, head, headOf, heads, lineOf, nodeForm } from './testing'
import { DURATION_LIMIT, MAIL_FIELDS, WHEN } from './fields/testing'
import { BAD_INPUT } from './fields/unsent'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post }))

const RECORD_FORM: Field[] = [
  { key: 'record', label: 'Record', kind: 'choice', help: 'A help of the field.', options: 'records' },
  { key: 'on', label: 'Events', kind: 'names', help: 'At least one.', options: { created: 'Created', updated: 'Updated', deleted: 'Deleted' } },
]
const EVENT_FORM: Field[] = [{ key: 'event', label: 'Event', kind: 'choice', help: 'A help of the field.', options: 'events' }]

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

beforeEach(() => {
  get.mockReset().mockResolvedValue({ fields: [] })
})

const { mount, unmount } = mountsApps()

/** Mounts the form for a node as the canvas does: an edit replaces the node's config, and the form is read again from it. */
async function shown(
  start: GraphNode,
  form: Field[],
  registered: Registry | null = registry(),
  others: Graph = { nodes: [], edges: [] },
  following?: { followed: boolean },
  problems: string[] = [],
  extra: Record<string, unknown> = {},
): Promise<{ root: HTMLElement; node: GraphNode; changes: Record<string, unknown>[]; ports: unknown[]; added: string[]; invalid: [string, boolean][]; give: (config: Record<string, unknown>) => Promise<void>; remount: () => Promise<void>; save: () => void }> {
  const held = reactive({ node: start, epoch: 0, version: 1 })
  const changes: Record<string, unknown>[] = []
  const ports: unknown[] = []
  const added: string[] = []
  const invalid: [string, boolean][] = []
  // NamesField resolves RouterLink when it is drawn; no option here links anywhere.
  const { root } = mount({
    render: () =>
      h(NodeForm, {
        key: held.epoch,
        following,
        node: held.node,
        slug: 'order-follow-up',
        form,
        stored: { nodes: [start], edges: [] },
        was: start.id,
        versionNumber: held.version,
        registry: registered,
        knowledge: [],
        skills: [],
        heldSkills: [],
        heldKnowledge: [],
        graph: { nodes: [...others.nodes, held.node], edges: others.edges },
        problems,
        ...extra,
        onChange: (config: Record<string, unknown>, moved?: unknown) => {
          changes.push(config)
          ports.push(moved)
          held.node = { ...held.node, config }
        },
        onModelAdded: (model: string) => added.push(model),
        onInvalid: (key: string, is: boolean) => invalid.push([key, is]),
      }),
  }, { before: (app) => app.component('RouterLink', 'call' in extra ? AnchorStub : NoLinkStub) })
  await nextTick()

  /** A config the form did not make, as an Undo gives it back. */
  const give = async (config: Record<string, unknown>): Promise<void> => {
    held.node = { ...held.node, config }
    await nextTick()
    await nextTick()
  }

  /** The form drawn anew, as the canvas draws it after an Undo. */
  const remount = async (): Promise<void> => {
    held.epoch++
    await nextTick()
  }

  /** The page after a save: it shows the next version. */
  const save = (): void => {
    held.version++
  }

  return { root, get node() { return held.node }, changes, ports, added, invalid, give, remount, save }
}

const group = (root: HTMLElement, label: string): HTMLElement | null =>
  [...root.querySelectorAll<HTMLElement>('div')].find((div) => div.firstElementChild?.textContent === label) ?? null
const select = (root: HTMLElement): HTMLSelectElement => root.querySelector('select')!
/** The words of every button drawn. */
const buttons = (root: HTMLElement): string[] => [...root.querySelectorAll('button')].map((one) => one.textContent!.trim())
const tick = async (root: HTMLElement, label: string): Promise<void> => {
  const box = [...root.querySelectorAll<HTMLInputElement>('input[type=checkbox]')].find((input) => input.closest('label')?.textContent?.trim() === label)!
  box.click()
  await nextTick()
}

const GIVEN = 'What a run is given'

describe('the groups of a form', () => {
  const drawn = (form: () => VNode) =>
    mount({ render: form }, { before: (app) => app.component('RouterLink', NoLinkStub) }).root
  const pressHead = async (root: HTMLElement, title: string): Promise<void> => {
    head(root, title).click()
    await settle()
  }
  const judge = (): VNode =>
    nodeForm(stepNode('judge', {}), undefined, { form: fieldsOf(REGISTRY, 'judge'), registry: REGISTRY })
  /** An agent compared with the stored one, whose settings were these. */
  const against = (was: Record<string, unknown>) => ({
    was: 'step',
    stored: { nodes: [stepNode('agent', was)], edges: [] },
  })

  // Fails without: an agent's settings in its five groups and the one of failing, the first open and the others closed.
  it('lays an agent in its groups', () => {
    const instructions = 'Write a summary of the article in three sentences.'
    const root = drawn(() => agentForm({ instructions, model: 'demo-model' }))

    expect(heads(root).map((one) => [one.title, one.open])).toEqual([
      ['What it is asked', true],
      ['Model', false],
      ['Knowledge, tools and skills', false],
      ['Conversation and turns', false],
      ['What it answers', false],
      ['When this step fails', false],
    ])
    expect(words(root)).toContain('The two texts the model reads on every call.')
    expect(lineOf(root, 'Model')).toBe('demo-model')
    expect(lineOf(root, 'Conversation and turns')).toBe('The thread, 1 turn')
  })

  // Fails without: each field in the body of its own group, the settings of the model after the model's own fields.
  it('puts the settings of the model in the group of the model', () => {
    const root = drawn(() => agentForm({ model: 'demo-model' }))
    const body = document.getElementById(head(root, 'Model').getAttribute('aria-controls')!)!

    expect([...body.querySelectorAll('label')].map(words)).toEqual([
      'Model',
      'Provider',
      'Max tokens',
      'Timeout, seconds',
    ])
    expect(words(body.querySelector('[role=group] > span'))).toBe('Settings of demo-model')
  })

  // Fails without: a closed group that keeps its fields, their faults and what was typed.
  it('keeps a typed text and its fault in a closed group', async () => {
    const said: [string, boolean][] = []
    const root = drawn(() => agentForm({}, { onInvalid: (key: string, invalid: boolean) => said.push([key, invalid]) }))

    await pressHead(root, 'Model')
    await typeNoNumber(control(root, 'Timeout, seconds'))
    await pressHead(root, 'Model')

    expect(said).toEqual([['timeout', true]])
    expect(head(root, 'Model').getAttribute('aria-expanded')).toBe('false')
    await pressHead(root, 'Model')
    expect(control(root, 'Timeout, seconds').getAttribute('aria-invalid')).toBe('true')
  })

  // Fails without: a text that cannot be sent kept under its field's key while other groups open and close.
  it('keeps a text that cannot be sent through the presses of other groups', async () => {
    const unsent = new Map([['step timeout', BAD_INPUT]])
    const root = drawn(() => agentForm({}, { unsent }))

    await pressHead(root, 'Conversation and turns')
    await pressHead(root, 'Conversation and turns')
    expect([...unsent]).toEqual([['step timeout', BAD_INPUT]])

    await pressHead(root, 'Model')
    expect(control(root, 'Timeout, seconds').getAttribute('aria-invalid')).toBe('true')
  })

  // Fails without: a host's type written before this version drawn as today.
  it('draws a form with no group as it did', () => {
    const form = [{ key: 'words', label: 'Words', kind: 'text', help: 'What is said.' }]
    const root = drawn(() => nodeForm(stepNode('host.plain', {}), undefined, { form, sections: [] }))

    expect(heads(root)).toEqual([])
    expect(control(root, 'Words').id).toMatch(/-field-0$/)
  })

  // Fails without: the groups read from the page's set, by the type of the step.
  it('opens the same groups on the next step of the type, and no other type', async () => {
    const shownForm = ref('one')
    const forms: Record<string, () => VNode> = {
      one: () => agentForm({}, { key: 'one' }),
      two: () => agentForm({}, { key: 'two' }),
      judge,
    }
    const page = { setup: () => (provideOpenGroups(), () => forms[shownForm.value]!()) }
    const { root } = mount(page, { before: (app) => app.component('RouterLink', NoLinkStub) })
    const isOpen = (): boolean => heads(root).find((one) => one.title === 'Model')!.open

    await pressHead(root, 'Model')
    shownForm.value = 'two'
    await settle()
    expect(isOpen()).toBe(true)

    shownForm.value = 'judge'
    await settle()
    expect(isOpen()).toBe(false)
  })

  // Fails without: a closed group saying that a field of it, or a setting of its model, is not as the version stored it.
  it.each([
    ['a field', { timeout: 30 }, {}],
    ['a setting of the model', { temperature: 0.2 }, { temperature: 0.4 }],
  ])('says on a closed group that %s in it changed', async (_, was, now) => {
    const model = 'claude-haiku-4-5'
    const detail = { model, provider: 'anthropic', temperature: 1, by_sdk: true, off: false }
    const registered = { ...REGISTRY, model_details: [detail] }
    const root = drawn(() => agentForm({ model, ...now }, { registry: registered, ...against({ model, ...was }) }))
    await settle()

    expect(lineOf(root, 'Model')).toBe(`${model}, changed`)
    expect(headOf(root, 'What it answers')).toBe('What it answers A text')
  })

  // Fails without: the first group a form draws being open where the type's first holds no field.
  it('opens the first group that holds a field, after the fields of none', () => {
    const says = 'What is stamped.'
    const root = drawn(() =>
      nodeForm(stepNode('host.mark', {}), undefined, {
        form: [
          { key: 'mark', label: 'Mark', kind: 'text', section: 'mark' },
          { key: 'words', label: 'Words', kind: 'text' },
        ],
        sections: [{ name: 'bare', title: 'Bare', says }, { name: 'mark', title: 'The mark', says }],
      }),
    )

    expect(heads(root)).toEqual([{ title: 'The mark', open: true }])
    expect([...root.querySelectorAll('label')].map(words).slice(0, 2)).toEqual(['Words', 'Mark'])
    expect(control(root, 'Mark').id).toMatch(/-field-0$/)
  })
})

describe('a problem at its field', () => {
  const TIMEOUT = 'timeout must be a whole number of seconds from 1 to 600'
  const GONE = 'reads nodes.draft.text, and the graph has no node draft'
  const drawn = (form: () => VNode) =>
    mount({ render: form }, { before: (app) => app.component('RouterLink', NoLinkStub) }).root
  /** How often the form says a sentence outside the box at its top. */
  const atFields = (root: HTMLElement, sentence: string): number => words(root).split(sentence).length - 2
  const isOpen = (root: HTMLElement, title: string): boolean => heads(root).find((one) => one.title === title)!.open

  // Fails without: the check's sentence at a plain field, once, with the field's border and its group open.
  it('says a problem at its field and opens its group', async () => {
    const root = drawn(() => agentForm({ timeout: 900 }, { problems: [TIMEOUT] }))
    await settle()
    const box = control(root, 'Timeout, seconds')

    expect(isOpen(root, 'Model')).toBe(true)
    expect(headOf(root, 'Model')).toBe('Model 1 problem')
    expect(words(root)).toContain(`Timeout, seconds${TIMEOUT}How many seconds one call may take`)
    expect(atFields(root, TIMEOUT)).toBe(1)
    expect(describing(root, box)).toContain(TIMEOUT)
    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect(control(root, 'Max tokens').getAttribute('aria-invalid')).toBeNull()
  })

  // Fails without: the sentence of a gone value, which has no key, counted on the group of the text that says it.
  it('counts a gone value on the group of the text that reads it', async () => {
    const root = drawn(() => agentForm({ prompt: 'Shorten {{ nodes.draft.text }}' }, { problems: [GONE] }))
    await settle()

    expect(headOf(root, 'What it is asked')).toBe('What it is asked 1 problem')
    expect(words(root)).toContain('Prompt reads draft › text, and the graph has no node draft')
  })

  // Fails without: a problem of no field left in the box alone, with every group as it was.
  it('leaves a problem of no field in the box', () => {
    const sentence = 'no tool is registered as "send"'
    const root = drawn(() => agentForm({}, { problems: [sentence] }))

    expect(atFields(root, sentence)).toBe(0)
    expect(heads(root).filter((one) => one.open).map((one) => one.title)).toEqual(['What it is asked'])
    expect(headOf(root, 'Knowledge, tools and skills')).not.toContain('problem')
  })

  // Fails without: the pieces with a border of a fault given it.
  it.each<[Field['kind'], Partial<Field>]>([
    ['text', {}],
    ['long_text', {}],
    ['number', {}],
    ['toggle', {}],
    ['choice', { options: ['a'] }],
    ['duration', {}],
    ['pattern', {}],
    ['node', {}],
    ['port', { of: 'node' }],
  ])('draws a %s at fault', (kind, more) => {
    const form = [{ key: 'mark', label: 'Mark', kind, ...more }]
    const root = drawn(() => nodeForm(stepNode('host.mark', {}), undefined, { form, problems: ['mark must be set'] }))

    expect(control(root, 'Mark').getAttribute('aria-invalid')).toBe('true')
    expect(describing(root, control(root, 'Mark'))).toContain('mark must be set')
  })

  const version = { number: 5, hash: 'a' }
  const fields = [{ name: 'order', type: 'integer' }]
  const called = {
    node: 'step',
    flow: { slug: 'note', name: 'Note' },
    version,
    active: version,
    behind: false,
    takes: { version: 5, trigger: 'trigger.manual', source: null, on: [], named: [], fields },
  }

  /** Whether the help stands between the problem and the last control before it. */
  function helpBetween(root: HTMLElement, help: string, problem: string): boolean {
    const follows = (one: Element, other: Element): boolean => (other.compareDocumentPosition(one) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
    const said = [...root.querySelectorAll('p, span')].filter((one) => one.textContent!.includes(problem)).at(-1)!
    const control = [...root.querySelectorAll('input, select, textarea, button, [role=textbox]')].filter((one) => follows(said, one)).at(-1)!

    return [...root.querySelectorAll('p')].some((one) => one.textContent!.includes(help) && follows(one, control) && follows(said, one))
  }

  // Fails without: each problem a head counts said once at its field, a place in it included, drawn or as stored,
  // with no help between it and the control.
  it.each<[Field['kind'], Partial<Field>, unknown]>([
    ['text', {}, 'a'],
    ['long_text', {}, 'a'],
    ['long_text', { template: true }, 'a'],
    ['number', {}, 1],
    ['toggle', {}, true],
    ['choice', { options: ['a'] }, 'a'],
    ['duration', {}, '2 hours'],
    ['pattern', {}, '/a/'],
    ['node', {}, 'step'],
    ['port', { of: 'node' }, 'out'],
    ['names', { options: ['a'] }, ['a']],
    ['list', {}, ['a']],
    ['group', { fields: [{ key: 'auth', label: 'Auth', kind: 'text' }] }, { auth: 'x' }],
    ['rows', { fields: [{ key: 'auth', label: 'Auth', kind: 'text' }] }, [{ auth: 'x' }]],
    ['schema', {}, { type: 'object', properties: { auth: { type: 'string' } } }],
    ['classes', {}, { auth: { a: 'A.', b: 'B.' } }],
    ['json', {}, { auth: 'x' }],
    ['fields', {}, [{ name: 'auth', type: 'string' }]],
    ['cases', {}, [{ port: 'auth', path: 'input.text', exists: true }]],
    ['conditions', {}, [{ field: 'auth', equals: 'x' }]],
    ['arguments', {}, { auth: 'x' }],
    ['values', {}, { auth: 'x' }],
    ['shaped', {}, [{ name: 'auth', from: { value: 'x' } }]],
    ['value', {}, 'input.text'],
    ['returns', { of: 'flow' }, ['auth']],
    ['given', {}, { auth: 5 }],
  ])('says at a field of the kind %s %j what its head counts', (kind, more, held) => {
    const problems = ['mark must be set', 'mark.auth must be a token', 'mark.other must be a token']
    const group = { name: 'marks', title: 'Marks', says: 'What is marked.' }
    const help = 'What the mark is for.'
    const form = [{ key: 'mark', label: 'Mark', kind, section: group.name, help, ...more }]

    for (const config of [{}, { mark: held }, { mark: held, flow: 'note' }, { mark: 7 }]) {
      const more = { form, sections: [group], problems, call: called }
      const root = drawn(() => nodeForm(stepNode('host.mark', config), undefined, more))

      expect([config, headOf(root, group.title)]).toEqual([config, `${group.title} 3 problems`])
      expect([config, problems.map((sentence) => atFields(root, sentence))]).toEqual([config, [1, 1, 1]])
      expect([config, helpBetween(root, help, problems[0]!)]).toEqual([config, false])
      unmount()
      document.body.innerHTML = ''
    }
  })

  // Fails without: the sentence of a row, which begins with its number, counted on the group whose row says it.
  it.each<[Field['kind'], unknown, string]>([
    ['cases', [{ port: 'a', path: '', exists: true }], 'case 1 needs a path'],
    ['cases', 7, 'case 1 needs a path'],
    ['conditions', [{ field: '', equals: 'x' }], 'condition 1 needs a field'],
  ])('counts the problem of a row of the kind %s, stored as %j', async (kind, held, sentence) => {
    const form = [{ key: 'mark', label: 'Mark', kind, section: 'marks' }]
    const sections = [{ name: 'marks', title: 'Marks', says: 'What is marked.' }]
    const node = stepNode('host.mark', { mark: held })
    const root = drawn(() => nodeForm(node, undefined, { form, sections, problems: [sentence] }))
    await settle()

    expect(headOf(root, 'Marks')).toBe('Marks 1 problem')
  })

  // Fails without: the sentence of a row counted once, on the group of the field a press of it leads to.
  it('counts the problem of a row on the first of two groups with such rows', async () => {
    const names = ['one', 'two']
    const form = names.map((key): Field => ({ key, label: key, kind: 'conditions', section: key }))
    const sections = names.map((name) => ({ name, title: name, says: 'What is marked.' }))
    const problems = ['condition 1 needs a field']
    const root = drawn(() => nodeForm(stepNode('host.mark', {}), undefined, { form, sections, problems }))
    await settle()

    expect(names.map((name) => / 1 problem$/.test(headOf(root, name)))).toEqual([true, false])
  })

  // Fails without: the check's sentence at the field beside the words its rows have for a fault of their own.
  it('says the problem at the field while its rows say a fault too', async () => {
    const order = { name: 'order', type: 'string' }
    const manual = triggerNode('trigger.manual', { input: [order] })
    const problems = ['input names order twice']
    const form = fieldsOf(REGISTRY, 'trigger.manual')
    const { root } = await shown(manual, form, REGISTRY, undefined, undefined, problems)

    await press(root, 'Add a field')
    await type([...root.querySelectorAll<HTMLInputElement>('input[type=text]')].at(-1)!, 'order')

    expect(atFields(root, 'input names order twice')).toBe(1)
  })

  // Fails without: the group opened for a problem forgotten at the next step, since no one pressed it.
  it('closes on the next step the group it opened', async () => {
    const step = ref('one')
    const forms: Record<string, () => VNode> = {
      one: () => agentForm({}, { key: 'one', problems: [TIMEOUT] }),
      two: () => agentForm({}, { key: 'two' }),
    }
    let page: ReturnType<typeof provideOpenGroups>
    const Page = { setup: () => ((page = provideOpenGroups()), () => forms[step.value]!()) }
    const { root } = mount(Page, { before: (app) => app.component('RouterLink', NoLinkStub) })
    await settle()
    expect(isOpen(root, 'Model')).toBe(true)

    page!.chose()
    step.value = 'two'
    await settle()
    expect(isOpen(root, 'Model')).toBe(false)
  })

  // Fails without: a text that cannot be sent counted on the head of the group that hides it.
  it('counts a text that cannot be sent on a closed group', async () => {
    const root = drawn(() => agentForm({}))

    await typeNoNumber(control(root, 'Timeout, seconds'))
    await settle()
    expect(isOpen(root, 'Model')).toBe(true)

    head(root, 'Model').click()
    await settle()
    expect(isOpen(root, 'Model')).toBe(false)
    expect(headOf(root, 'Model')).toMatch(/1 problem$/)
  })

  // Fails without: each setting of the model that cannot be sent counted by itself, and taken back with an Undo.
  it('counts every setting of the model that cannot be sent', async () => {
    const model = 'mistral-large'
    const registered = {
      ...REGISTRY,
      model_details: [{ model, provider: 'mistral', temperature: 1.5, by_sdk: false, off: false }],
      model_settings: [{ key: 'seed', label: 'Seed', kind: 'number' as const, path: ['seed'], models: [model] }],
    }
    const form = await shown(stepNode('agent', { model }), fieldsOf(REGISTRY, 'agent'), registered, undefined, undefined, [], {
      sections: sectionsOf(REGISTRY, 'agent'),
    })

    await typeNoNumber(control(form.root, 'Temperature'))
    expect(headOf(form.root, 'Model')).toMatch(/ 1 problem$/)
    await typeNoNumber(control(form.root, 'Seed'))
    expect(headOf(form.root, 'Model')).toMatch(/ 2 problems$/)
    expect(form.invalid).toEqual([[expect.any(String), true]])

    await form.give({ model, timeout: 30 })
    expect(headOf(form.root, 'Model')).not.toContain('problem')
    expect(form.invalid.at(-1)).toEqual([expect.any(String), false])
  })

  // Fails without: the two settings of failing counted, opened and marked as any other field.
  it('says a problem of a failed step at its choice', async () => {
    const sentence = 'try_again must be 1, 2 or 3'
    const root = drawn(() => agentForm({ try_again: 5 }, { problems: [sentence] }))
    await settle()

    expect(isOpen(root, 'When this step fails')).toBe(true)
    expect(headOf(root, 'When this step fails')).toBe('When this step fails 1 problem')
    expect(words(root)).toMatch(new RegExp(`${sentence}How many`))
    expect(describedLines(root, control(root, 'Try again'))[0]!.trim()).toBe(sentence)
    expect(atFields(root, sentence)).toBe(1)
  })
})

describe('a record trigger', () => {
  // Fails without: what a run of the chosen record is given, with the types the registration names, shown beside the record.
  it("draws the seven lines of what a run is given, read only, under the note of where they are named", async () => {
    const { root } = await shown(triggerNode('trigger.record', { record: 'orders', on: ['created', 'updated'] }), RECORD_FORM)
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
    const { root } = await shown(triggerNode('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)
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
    const { root } = await shown(triggerNode('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM)

    select(root).value = 'invoices'
    select(root).dispatchEvent(new Event('change'))
    await nextTick()
    await tick(root, 'Deleted')

    expect(linesOf(group(root, GIVEN)!)).toEqual(['record Text, always invoices', 'event Text, one of created, deleted', 'key Text', 'fields › number any value: its type is not named', 'changed List of texts'])
  })

  // Fails without: a name the registry does not hold is dropped from the choice, or given a group of fields nobody registered.
  it('keeps a stored name that is not registered in the choice and draws no group for it', async () => {
    const { root } = await shown(triggerNode('trigger.record', { record: 'carts', on: ['created'] }), RECORD_FORM)

    expect(select(root).selectedOptions[0]!.textContent).toBe('carts (not registered here)')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: with no record registered the form says nothing of how to register one, or loses the stored choice.
  it('says how to register a record where none is, keeps the choice and ties the sentence to it', async () => {
    const { root } = await shown(triggerNode('trigger.record', { record: 'orders', on: ['created'] }), RECORD_FORM, registry({ records: [] }))
    const sentence = [...root.querySelectorAll('p')].find((p) => p.textContent?.startsWith('No record is registered.'))!

    expect(sentence.textContent).toBe('No record is registered. Your application registers one in its code with Plexus::record().')
    expect(sentence.querySelector('code, .font-mono')!.textContent).toBe('Plexus::record()')
    expect(select(root).selectedOptions[0]!.textContent).toBe('orders (not registered here)')
    expect(describing(root, select(root))).toContain('No record is registered.')
    expect(root.textContent).not.toContain('A help of the field.')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: the registry's arrival is mistaken for an empty one, so the sentence shows while it is still being read.
  it('says nothing of registering one before the registry has arrived', async () => {
    const { root } = await shown(triggerNode('trigger.record', {}), RECORD_FORM, null)

    expect(root.textContent).not.toContain('No record is registered.')
    expect(root.textContent).toContain('A help of the field.')
  })

  // Fails without: the events are written in the order they were ticked, so two people who set alike make two versions.
  it('writes the events in the order created, updated, deleted whatever the order of the ticks', async () => {
    const form = await shown(triggerNode('trigger.record', { record: 'orders' }), RECORD_FORM)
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
    const form = await shown(triggerNode('trigger.record', { record: 'orders', on: ['archived', 'deleted'] }), RECORD_FORM)

    await tick(form.root, 'Created')

    expect(form.node.config.on).toEqual(['created', 'deleted', 'archived'])
  })

  // Fails without: the order of the three is imposed on a host's own node type, whose version hash holds its own order.
  it("leaves a host's own node type with the order as ticked", async () => {
    const form = await shown(triggerNode('acme.watch', { record: 'orders' }), RECORD_FORM)

    await tick(form.root, 'Deleted')
    await tick(form.root, 'Created')

    expect(form.node.config.on).toEqual(['deleted', 'created'])
  })

  // Fails without: a host's own type that chooses among records is promised that these fields go into a run.
  it("draws no group for a host's own node type", async () => {
    const { root } = await shown(triggerNode('acme.watch', { record: 'orders' }), RECORD_FORM)

    expect(group(root, GIVEN)).toBeNull()
  })
})

describe('the conditions and the window of a trigger', () => {
  const WINDOW: Field = { key: 'coalesce_seconds', label: 'One run for the events of', kind: 'number', help: 'A help of the field.' }
  const FORM = [...RECORD_FORM, WHEN, WINDOW]
  const conditions = (root: HTMLElement): HTMLElement => root.querySelector<HTMLElement>('[role="group"][aria-labelledby$="-label"]')!

  // Fails without: the conditions drawn as rows of the record's fields, with their help once, and the window as a number.
  it('draws the conditions as rows and the window as a number, each with its help', async () => {
    const { root } = await shown(triggerNode('trigger.record', { record: 'orders', on: ['updated'], when: [{ field: 'status', equals: 'paid' }], coalesce_seconds: 30 }), FORM)
    const seconds = control(root, 'One run for the events of') as HTMLInputElement

    expect(control(root, 'Field').value).toBe('status')
    expect([...(control(root, 'Field') as HTMLSelectElement).options].map((option) => option.value)).toEqual(['id', 'status', 'total'])
    expect([seconds.type, seconds.value]).toEqual(['number', '30'])
    expect([describing(root, conditions(root)), describing(root, seconds)]).toEqual([WHEN.help, WINDOW.help])
    expect(root.textContent!.split(WHEN.help!)).toHaveLength(2)
  })

  // Fails without: a condition written as the trigger stores it, and the key taken out with the last row, never an empty list.
  it('writes a condition and a number, and takes the keys out when they are emptied', async () => {
    const start = { record: 'orders', on: ['updated'] }
    const form = await shown(triggerNode('trigger.record', start), FORM)

    await press(form.root, 'Add a condition')
    const field = control(form.root, 'Field') as HTMLSelectElement
    field.value = 'status'
    field.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()
    await type(form.root.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!, 'paid')
    await type(control(form.root, 'One run for the events of') as HTMLInputElement, '60')
    expect(form.node.config).toEqual({ ...start, when: [{ field: 'status', equals: 'paid' }], coalesce_seconds: 60 })

    await press(form.root, 'Remove')
    await type(control(form.root, 'One run for the events of') as HTMLInputElement, '')
    expect(form.node.config).toStrictEqual(start)
  })

  // Fails without: the one read of the event's kept fields given to the conditions, whose field then offers them.
  it("offers an event's kept fields where its registration names none", async () => {
    get.mockResolvedValue({ fields: [{ name: 'who', type: 'string', list: false }] })
    const { root } = await shown(triggerNode('trigger.event', { event: 'order-shipped', when: [{ field: 'who', equals: 'x' }] }), [...EVENT_FORM, WHEN], registry({ event_details: [{ name: 'order-shipped', holds: [] }] }))
    await vi.waitFor(() => expect(control(root, 'Field').tagName).toBe('SELECT'))

    expect([...(control(root, 'Field') as HTMLSelectElement).options].map((option) => option.text)).toEqual(['who (Text)'])
    expect(get).toHaveBeenCalledTimes(1)
  })
})

describe('a mail trigger', () => {
  const form: Field[] = [
    { key: 'mailbox', label: 'Mailbox', kind: 'choice', help: 'A help of the field.', options: 'mailboxes' },
    { ...WHEN, help: 'At most ten, all of which must hold. With none, every mail counts.' },
  ]
  const mailed = registry({ mailboxes: [{ name: 'support', fields: MAIL_FIELDS }] })
  const row = [{ field: 'subject', contains: 'invoice' }]
  const comparedBy = (root: HTMLElement): HTMLSelectElement => root.querySelector('[aria-label="How it is compared"]')!

  // Fails without: the check's sentence of a mail trigger with no mailbox is not drawn.
  it('shows the problem of a mail trigger with no mailbox chosen', async () => {
    const { root } = await shown(triggerNode('trigger.mail', {}), form, mailed, undefined, undefined, ['no mailbox is registered as ""'])

    expect(linesOf(root.querySelector('section')!)).toEqual(['no mailbox is registered as ""'])
    expect(root.querySelector('section h3 svg')).not.toBeNull()
    expect(select(root).selectedOptions[0]!.textContent).toBe('Not set')
    expect(describing(root, select(root))).toContain('A help of the field.')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: with no mailbox registered the form says nothing of how to register one.
  it('says that no mailbox is registered', async () => {
    const { root } = await shown(triggerNode('trigger.mail', {}), form, registry({ mailboxes: [] }))
    const sentence = [...root.querySelectorAll('p')].find((p) => p.textContent?.startsWith('No mailbox is registered.'))!

    expect(sentence.textContent).toBe('No mailbox is registered. Your application registers one in its code with Plexus::mailbox().')
    expect(sentence.querySelector('code, .font-mono')!.textContent).toBe('Plexus::mailbox()')
    expect(choicesOf(select(root))).toEqual(['Not set'])
    expect(describing(root, select(root))).toContain('No mailbox is registered.')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: a mailbox that is gone loses its name or its conditions, or the value asks for a kind.
  it('keeps the stored conditions of a mailbox that is gone', async () => {
    const drawn = await shown(triggerNode('trigger.mail', { mailbox: 'billing', when: row }), form, mailed)
    const { root } = drawn

    expect(select(root).selectedOptions[0]!.textContent).toBe('billing (not registered here)')
    expect(control(root, 'Field').value).toBe('subject')
    expect(comparedBy(root).value).toBe('contains')
    expect(root.querySelector<HTMLInputElement>('[aria-label="What it is compared with"]')!.value).toBe('invoice')
    expect(root.querySelector('[aria-label="Kind of the compared value"]')).toBeNull()
    expect(drawn.changes).toEqual([])
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: a mail's fields are typed by hand, or offered "changed".
  it('offers the four fields of a mail as Text', async () => {
    const { root } = await shown(triggerNode('trigger.mail', { mailbox: 'support', when: row }), form, mailed)

    expect(choicesOf(control(root, 'Field'))).toEqual(['from (Text)', 'to (Text)', 'subject (Text)', 'text (Text)'])
    expect(choicesOf(comparedBy(root))).toEqual(['is', 'is not', 'is one of', 'contains', 'does not contain'])
    expect(linesOf(group(root, GIVEN)!)).toEqual(['mailbox Text, always support', 'fields › from Text', 'fields › to Text', 'fields › subject Text', 'fields › text Text'])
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
    const { root } = await shown(triggerNode('trigger.event', { event: 'order-paid' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(linesOf(fields)).toEqual(['event Text, always order-paid', 'fields › total Number'])
    expect(fields.textContent).toContain('Named where your application registers the event, and read here.')
    expect(get).not.toHaveBeenCalled()
  })

  // Fails without: the one read of the fields of the flow's newest kept start of the event, where the registration names none.
  it('reads the fields of the newest start the flow kept where the registration names none, and says so', async () => {
    get.mockResolvedValue({ fields: [{ name: 'order', type: 'integer', list: false }] })
    const { root } = await shown(triggerNode('trigger.event', { event: 'order-shipped' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(get).toHaveBeenCalledWith('flows/order-follow-up/event-fields/order-shipped')
    expect(linesOf(fields)).toEqual(['event Text, always order-shipped', 'fields › order Whole number'])
    expect(fields.textContent).toContain('Read from the newest start this flow has kept.')
  })

  // Fails without: an event nothing names the fields of drawn as if it held none, with no word that nothing is known.
  it('says that nothing names its fields yet where neither the registration nor a kept start does', async () => {
    const { root } = await shown(triggerNode('trigger.event', { event: 'order-shipped' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(linesOf(fields)).toEqual(['event Text, always order-shipped'])
    expect(fields.textContent).toContain('Nothing says which fields it holds yet.')
  })

  // Fails without: a failed read of the kept start said as a failure, not as an event nothing names.
  it('says that its fields could not be read where the read of the kept start fails', async () => {
    get.mockRejectedValue(new ApiError(500))
    const { root } = await shown(triggerNode('trigger.event', { event: 'order-shipped' }), EVENT_FORM, holding)
    const fields = await given(root)

    expect(linesOf(fields)).toEqual(['event Text, always order-shipped'])
    expect(fields.textContent).toContain('The fields of the event order-shipped could not be read: try once more, or reload the page.')
    expect(fields.textContent).not.toContain('Nothing says which fields it holds yet.')
  })

  // Fails without: an event nobody registered is given the sentence of one that is registered.
  it('draws no group for an event that is not registered, and keeps its name', async () => {
    const { root } = await shown(triggerNode('trigger.event', { event: 'cart-left' }), EVENT_FORM)

    expect(select(root).selectedOptions[0]!.textContent).toBe('cart-left (not registered here)')
    expect(group(root, GIVEN)).toBeNull()
  })

  // Fails without: with no event registered the form says nothing of how to register one.
  it('says how to register an event where none is', async () => {
    const { root } = await shown(triggerNode('trigger.event', {}), EVENT_FORM, registry({ events: [] }))
    const sentence = [...root.querySelectorAll('p')].find((p) => p.textContent?.startsWith('No event is registered.'))!

    expect(sentence.textContent).toBe('No event is registered. Your application registers one in its code with Plexus::event().')
    expect(sentence.querySelector('code, .font-mono')!.textContent).toBe('Plexus::event()')
    expect(describing(root, select(root))).toContain('No event is registered.')
    expect(group(root, GIVEN)).toBeNull()
  })
})

describe('a flow trigger', () => {
  const FORM = fieldsOf(REGISTRY, 'trigger.flow')
  const flows = registry({ flows: [{ slug: 'order-follow-up', name: 'Order follow-up' }, { slug: 'supplier-mail', name: 'Supplier mail' }] })
  const row = (path: string, type: ReturnedField['type'] = 'string'): ReturnedField => ({ path, type, list: false, ends: null, refused: null })
  const START = { flow: 'supplier-mail', on: ['done'], fields: ['order_id', 'category'], when: [{ field: 'category', equals: 'complaint' }] }

  beforeEach(() => {
    get.mockResolvedValue({ version: 4, active: 4, endings: [{ node: 'reply', type: 'output', says: true }], rows: [row('order_id'), row('total', 'number'), row('category')] })
  })

  const opened = async (config: Record<string, unknown>) => {
    const form = await shown(triggerNode('trigger.flow', config), FORM, flows)
    await settleTimers()

    return form
  }
  const boxOf = (root: HTMLElement, path: string): HTMLInputElement => root.querySelector<HTMLInputElement>(`input[aria-label="${path}"]`)!
  const offered = (root: HTMLElement): string[] => [...(control(root, 'Field') as HTMLSelectElement).options].map((option) => option.text)

  // Fails without: each setting drawn by its field, with its help once, and what a run is given under them.
  it('draws the flow, the endings, the fields to tick, the conditions and what a run is given', async () => {
    const { root, changes } = await opened(START)

    expect([...(control(root, 'Flow') as HTMLSelectElement).options].map((option) => option.value)).toEqual(['', 'order-follow-up', 'supplier-mail'])
    expect([...root.querySelectorAll<HTMLInputElement>('input[type=checkbox]')].map((box) => box.checked)).toEqual([true, false, false, true, false, true])
    expect(offered(root)).toEqual(['order_id (Text)', 'category (Text)'])
    expect(linesOf(group(root, GIVEN)!)).toEqual(['flow Text, always supplier-mail', 'run Whole number', 'status Text, one of done', 'failure Text', 'fields › order_id Text', 'fields › category Text'])
    expect(root.querySelector('textarea')).toBeNull()
    expect(FORM.map((field) => root.textContent!.split(field.help!).length)).toEqual([2, 2, 2, 2])
    expect(changes).toEqual([])
  })

  // Fails without: a tick written in the order of the rows and read at once by the conditions and by what a run is given, and an Undo that asks nothing again.
  it('offers a field to the conditions as it is ticked, and gives it back with one Undo and no other read', async () => {
    const form = await opened(START)

    boxOf(form.root, 'total').click()
    await settle()
    expect(form.node.config).toEqual({ ...START, fields: ['order_id', 'total', 'category'] })
    expect(offered(form.root)).toContain('total (Number)')
    expect(form.root.textContent).toContain('fields › total')

    await form.give(START)
    expect(boxOf(form.root, 'total').checked).toBe(false)
    expect(offered(form.root)).not.toContain('total (Number)')
    expect(get.mock.calls).toEqual([['flows/supplier-mail/returns']])
  })

  // Fails without: the button under a read that failed, which reads the flow once more and leaves the focus on the field it stood in.
  it('reads what the flow returns again where it could not be read', async () => {
    get.mockRejectedValueOnce(new TypeError('network'))
    const form = await opened(START)
    expect(form.root.textContent).toContain('What the flow returns could not be read.')

    button(form.root, 'Read again')!.focus()
    await press(form.root, 'Read again')
    await settle()

    expect(form.root.textContent).not.toContain('could not be read')
    expect(boxOf(form.root, 'total').checked).toBe(false)
    expect((document.activeElement as HTMLElement).tagName).toBe('FIELDSET')
    expect(form.node.config).toEqual(START)
  })

  // Fails without: the live region that is empty while the flow is read, so that the same sentence is told anew after a second read that failed.
  it('tells a screen reader that a second read could not be read either', async () => {
    get.mockRejectedValueOnce(new TypeError('network'))
    const form = await opened(START)
    const told = [...form.root.querySelectorAll('[role=status]')].find((one) => one.textContent === 'What the flow returns could not be read.')!

    let fail = (): void => {}
    get.mockImplementationOnce(() => new Promise((_, reject) => (fail = () => reject(new TypeError('network')))))
    await press(form.root, 'Read again')
    await settle()
    expect(told.textContent).toBe('')

    fail()
    await settleTimers()
    expect(told.isConnected).toBe(true)
    expect(told.textContent).toBe('What the flow returns could not be read.')
  })

  // Fails without: the endings written in their own order, whichever is ticked first.
  it('writes the endings in their order', async () => {
    const form = await opened({ flow: 'supplier-mail' })

    await tick(form.root, 'Refused')
    await tick(form.root, 'Done')

    expect(form.node.config.on).toEqual(['done', 'refused'])
  })

  // Fails without: the sentence in the help's place where the flow is the one being edited, and its returns read once more after a save.
  it('says that a flow listens to its own end, and reads what it returns again after a save', async () => {
    const form = await opened({ flow: 'order-follow-up', on: ['done'] })

    expect(describing(form.root, control(form.root, 'Flow'))).toBe('This flow itself. Each of its runs starts the next, until the chain is as deep as it may be (plexus.chain.max_depth).')
    expect(form.root.textContent).not.toContain(FORM[0]!.help)

    form.save()
    await settleTimers()
    expect(get.mock.calls).toEqual([['flows/order-follow-up/returns'], ['flows/order-follow-up/returns']])
  })
})

describe("a trigger's input", () => {
  const INPUT_FORM: Field[] = [{ key: 'input', label: 'Input', kind: 'fields', help: 'What a run of this flow is given, as named fields.' }]
  const input = (root: HTMLElement): HTMLElement => {
    const label = [...root.querySelectorAll('span')].find((span) => span.textContent === 'Input')!

    return root.querySelector<HTMLElement>(`[aria-labelledby="${label.id}"]`)!
  }

  // Fails without: the fields kind drawn by the JSON box of a kind the form does not know.
  it("draws a manual trigger's input as rows, and no JSON box for it", async () => {
    const { root } = await shown(triggerNode('trigger.manual', {}), INPUT_FORM)

    expect(input(root).getAttribute('role')).toBe('group')
    expect(input(root).querySelector('textarea')).toBeNull()
    expect([...root.querySelectorAll('button')].some((one) => one.textContent?.trim() === 'Add a field')).toBe(true)
    expect(root.textContent).toContain('What a run of this flow is given, as named fields.')
  })

  // Fails without: an empty list or another object left behind, so the draft's hash is not that of the graph never edited.
  it('leaves the config as it began after a field is added and removed', async () => {
    const start = { label: 'kept' }
    const form = await shown(triggerNode('trigger.manual', start), INPUT_FORM)

    await press(form.root, 'Add a field')
    expect(form.node.config).toEqual({ label: 'kept', input: [{ name: '', type: 'string' }] })
    await press(form.root, 'Remove this field')

    expect(form.node.config).toStrictEqual(start)
  })

  // Fails without: a stored input rows cannot draw being typed over, or emptied in more than one step of Undo.
  it('shows a stored input rows cannot draw, empties it in one edit, and shows it again when that edit is undone', async () => {
    const form = await shown(triggerNode('trigger.manual', { input: 'x' }), INPUT_FORM)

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
    const form = await shown(triggerNode('trigger.manual', { input: {} }), INPUT_FORM)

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
    await shown(AGENT, [], triggers(), before(triggerNode('trigger.event', { event: 'order-shipped' })))

    await vi.waitFor(() => expect(get).toHaveBeenCalledTimes(1))
    expect(get).toHaveBeenCalledWith('flows/order-follow-up/event-fields/order-shipped')
  })

  // Fails without: the read kept to an event the registration names no field of.
  it('reads nothing where the trigger is manual, or its event names its fields', async () => {
    await shown(AGENT, [], triggers(), before(triggerNode('trigger.manual', {})))
    unmount()
    await shown(AGENT, [], triggers(), before(triggerNode('trigger.event', { event: 'order-paid' })))
    await nextTick()

    expect(get).not.toHaveBeenCalled()
  })
})

describe('a text with values', () => {
  const AGENT_FORM: Field[] = [
    { key: 'instructions', label: 'Instructions', kind: 'long_text', help: 'A help of the field.' },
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

  // Fails without: NodeForm telling ValueText the stored version holds no prompt, so its default typed again writes none.
  it('writes no prompt for the default typed again where the stored version holds none, after the form is drawn again', async () => {
    const form = await shown(agent({ instructions: 'Be brief.' }), AGENT_FORM)

    await form.give({ instructions: 'Be brief.', prompt: 'x{{ input.text }}' })
    await form.remount()
    const view = EditorView.findFromDOM(named(form.root, 'Prompt').closest<HTMLElement>('.cm-editor')!)!
    view.dispatch({ changes: { from: 0, to: 1 } })
    await nextTick()

    expect(form.changes.at(-1)).toEqual({ instructions: 'Be brief.' })
  })

  // Fails without: the long_text branch that draws a field with `template` by the editor, and any other by a textarea.
  it("draws an agent's Prompt by the editor and its Instructions by a textarea, and a host's long text by a textarea", async () => {
    const { root } = await shown(agent({ instructions: 'Be brief.', prompt: 'Sort {{ input.text }}' }), AGENT_FORM)

    expect(named(root, 'Prompt').getAttribute('role')).toBe('textbox')
    expect(named(root, 'Prompt').getAttribute('contenteditable')).toBe('true')
    expect(named(root, 'Instructions').tagName).toBe('TEXTAREA')
    unmount()

    const host = await shown(triggerNode('acme.note', { body: '{{ input.text }}' }), [{ key: 'body', label: 'Body', kind: 'long_text' }])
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
  const CASES_FORM: Field[] = [{ key: 'cases', label: 'Cases', kind: 'cases', help: 'A help of the field.' }]
  const condition = (config: Record<string, unknown>): GraphNode => ({ id: 'route', type: 'condition', known: true, trigger: false, calls_model: false, ports: ['else'], config })

  // Fails without: the cases kind drawn by the JSON box of a kind the form does not know, with its help said twice.
  it('draws the cases as rows, its help once, and no JSON box for them', async () => {
    const { root } = await shown(condition({ cases: [{ port: 'urgent', path: 'input.text', equals: 'now' }] }), CASES_FORM)
    const label = [...root.querySelectorAll('span')].find((span) => span.textContent === 'Cases')!
    const cases = root.querySelector<HTMLElement>(`[aria-labelledby="${label.id}"]`)!

    expect(cases.getAttribute('role')).toBe('group')
    expect(cases.querySelector('textarea')).toBeNull()
    expect(cases.querySelector('legend')!.textContent!.trim()).toBe('urgent')
    expect(root.textContent!.split('A help of the field.')).toHaveLength(2)
  })

  // Fails without: an emptied field given back the stored null, so "Start with rows" leaves what rows cannot draw.
  it('takes out stored cases rows cannot draw when started with rows', async () => {
    const form = await shown(condition({ cases: null }), CASES_FORM)

    await press(form.root, 'Start with rows')

    expect(form.changes).toEqual([{}])
  })

  // Fails without: a number box with no number in a case flagging the field, so the draft is not saved.
  it('flags the cases while a compared number holds none', async () => {
    const flagged: [string, boolean][] = []
    const route = condition({ cases: [{ port: 'many', path: 'input.count', equals: 5 }] })
    const { root } = mount({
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
    await nextTick()

    const box = root.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!
    box.value = 'many'
    box.dispatchEvent(new Event('input'))
    await nextTick()

    expect(flagged).toEqual([['cases', true]])
  })
})

describe("an agent's structured answer", () => {
  const OUTPUT_FORM: Field[] = [{ key: 'output', label: 'Structured answer', kind: 'schema', help: 'A help of the field.' }]
  const agent = (config: Record<string, unknown>): GraphNode => ({ id: 'answer', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config })

  // Fails without: the answer's help drawn by the field above its rows, and not again under it by the form.
  it('says its help once, above its rows', async () => {
    const { root } = await shown(agent({ output: { type: 'object', properties: { kind: { type: 'string' } }, required: ['kind'] } }), OUTPUT_FORM)
    const help = [...root.querySelectorAll('p')].find((one) => one.textContent?.trim() === 'A help of the field.')!

    expect(root.textContent!.split('A help of the field.')).toHaveLength(2)
    expect(help.compareDocumentPosition(root.querySelector('fieldset')!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })
})

describe("a tool's arguments and an output's data", () => {
  const TOOL_FORM: Field[] = [
    { key: 'tool', label: 'Tool', kind: 'choice', help: 'A help of the field.', options: 'tools' },
    { key: 'arguments', label: 'Arguments', kind: 'arguments', help: 'The arguments the tool takes, as the tool names them. Each is filled by its type.' },
  ]
  const DATA_FORM: Field[] = [{ key: 'data', label: 'Data', kind: 'values', help: "Extra named values of the answer. The names text, fixed, ended_at and route are the output's own and may not be used." }]
  const tools = registry({ tools: ['read_feed'], tool_details: [{ name: 'read_feed', description: null, brought_by: [], arguments: [{ name: 'feeds', description: 'The feeds to read.', type: 'string', required: true }], limits: null }] })

  // Fails without: the arguments kind drawn by the JSON box, with the server's help said beside the field's own.
  it("draws the chosen tool's arguments, its help once, and no JSON box for them", async () => {
    const { root } = await shown(stepNode('tool', { tool: 'read_feed', arguments: { feeds: 'tech' } }), TOOL_FORM, tools)
    const group = root.querySelector<HTMLElement>('[role=group]')!

    expect(group.querySelector('textarea')).toBeNull()
    expect(document.getElementById(group.querySelector('[role=textbox]')!.getAttribute('aria-labelledby')!)!.textContent).toBe('feeds')
    expect(root.textContent).toContain('The arguments read_feed takes, as the tool names them.')
    expect(root.textContent).not.toContain('The arguments the tool takes')
  })

  // Fails without: what the chosen tool does and its limits under the choice of it, and nothing of a tool that is not chosen.
  it('says under the choice of the tool what it does and its limits', async () => {
    const detail = { ...tools.tool_details[0]!, description: 'Reads the newest posts.', limits: { most_calls: 2, call_usd: null, evaluated: false, instead: 'x', set_at: null } }
    const set = registry({ tools: ['read_feed'], tool_details: [detail] })
    const { root } = await shown(stepNode('tool', { tool: 'read_feed' }), TOOL_FORM, set)
    const none = await shown(stepNode('tool', {}), TOOL_FORM, set)

    expect(root.textContent).toContain('Reads the newest posts.')
    expect(root.textContent).toContain('At most 2 calls a run · not called in evaluations')
    expect(none.root.textContent).not.toContain('Reads the newest posts.')
  })

  // Fails without: the field's own help first under the choice of a tool, then what the chosen tool does, then its limits.
  it('says what the field is before what the chosen tool does', async () => {
    const detail = { ...tools.tool_details[0]!, description: 'Reads the newest posts.', limits: { most_calls: 2, call_usd: null, evaluated: true, instead: null, set_at: null } }
    const { root } = await shown(stepNode('tool', { tool: 'read_feed' }), TOOL_FORM, registry({ tools: ['read_feed'], tool_details: [detail] }))
    const said = root.textContent!
    const help = said.indexOf(TOOL_FORM[0]!.help!)

    expect(help).toBeGreaterThan(-1)
    expect(said.indexOf('Reads the newest posts.')).toBeGreaterThan(help)
    expect(said.indexOf('At most 2 calls a run')).toBeGreaterThan(said.indexOf('Reads the newest posts.'))
  })

  // Fails without: what each tool an agent may be given does and its limits under its tick, ticked or not.
  it('says under each tool of an agent what it does and its limits', async () => {
    const one = { ...tools.tool_details[0]!, description: 'Reads the newest posts.', limits: { most_calls: 2, call_usd: null, evaluated: true, instead: null, set_at: null } }
    const set = registry({ tools: ['read_feed', 'look_up'], tool_details: [one, { ...one, name: 'look_up', description: 'Looks a topic up.', limits: null }] })
    const { root } = await shown(stepNode('agent', { tools: ['look_up'] }), [{ key: 'tools', label: 'Tools', kind: 'names', options: 'tools' }], set)
    const said = [...root.querySelectorAll('input[type=checkbox]')].map((box) => (box.getAttribute('aria-describedby') ?? '').split(' ').map((id) => document.getElementById(id)?.textContent?.trim()))

    expect(said).toEqual([['Reads the newest posts.', 'At most 2 calls a run'], ['Looks a topic up.']])
  })

  // Fails without: the data kind drawn by the JSON box, with its help said twice.
  it('draws the data as rows, its help once', async () => {
    const { root } = await shown(stepNode('output', { data: { order: 'a' } }), DATA_FORM)

    expect(root.querySelector('legend')!.textContent!.trim()).toBe('order')
    expect(root.textContent!.split('Extra named values of the answer.')).toHaveLength(2)
  })

  // Fails without: an emptied field given back the stored empty text, so "Start with rows" leaves what rows cannot draw.
  it('takes out stored data rows cannot draw when started with rows', async () => {
    const form = await shown(stepNode('output', { data: '' }), DATA_FORM)

    await press(form.root, 'Start with rows')

    expect(form.changes).toEqual([{}])
  })
})

describe("a Transform's values", () => {
  const VALUES_FORM: Field[] = [{ key: 'values', label: 'Values', kind: 'shaped' }]
  const row = { name: 'language', from: { value: 'lt' } }

  // Fails without: the kind drawn by its own rows with no line of help, and sent as a list.
  it('draws the values as rows with no line of help, and sends them', async () => {
    const { root, changes } = await shown(stepNode('transform', { values: [row] }), VALUES_FORM)
    const group = root.querySelector('[role=group]')!

    expect(group.querySelector('legend')!.textContent!.trim()).toBe('language')
    expect([...group.querySelectorAll('p')].map((line) => line.textContent)).toEqual([])
    await type(group.querySelector<HTMLInputElement>('input[aria-label="Value"]')!, 'en')

    expect(changes).toEqual([{ values: [{ name: 'language', from: { value: 'en' } }] }])
  })

  // Fails without: an emptied field given back the stored value the rows cannot draw, so "Start with rows" leaves it.
  it('takes out a stored value the rows cannot draw when started with rows', async () => {
    const wrong = await shown(stepNode('transform', { values: 'x' }), VALUES_FORM)

    await press(wrong.root, 'Start with rows')

    expect(wrong.changes).toEqual([{}])
  })
})

describe('one value of the run', () => {
  const LOOP_FORM: Field[] = [
    { key: 'list', label: 'The list', kind: 'value', only: 'list', help: 'The step runs once for each item.' },
    { key: 'gives', label: 'Each item gives', kind: 'value', from: 'loop' },
  ]

  // Fails without: the kind drawn by its choice with its help once under it, and its path written into the config.
  it('draws a choice for each field, its help once under it, and writes the path', async () => {
    const { root, changes } = await shown(stepNode('foreach', { list: 'input.items', gives: 'nodes.step.item' }), LOOP_FORM)
    const list = root.querySelector<HTMLElement>('[data-path="input.items"]')!.closest('button')!

    expect([...root.querySelectorAll('[data-path]')].map((piece) => piece.getAttribute('data-path'))).toEqual(['input.items', 'nodes.step.item'])
    expect(describing(root, list)).toContain('The step runs once for each item.')
    expect(root.textContent!.split('The step runs once for each item.')).toHaveLength(2)

    await press(root, 'Remove input › items')

    expect(changes).toEqual([{ gives: 'nodes.step.item' }])
  })
})

describe('the seven kinds a field of a node may be', () => {
  const step = (config: Record<string, unknown>): GraphNode => ({ id: 'step', type: 'host.step', known: true, trigger: false, calls_model: false, ports: ['out'], config })
  const route: GraphNode = { id: 'route', type: 'agent', known: true, trigger: false, calls_model: false, ports: ['billing', 'support'], config: {} }
  const ask: GraphNode = { id: 'ask', type: 'agent', known: true, trigger: false, calls_model: false, ports: ['yes', 'no'], config: {} }
  const SEVEN: Field[] = [
    { key: 'phrases', label: 'Phrases', kind: 'list', help: 'Each held back.' },
    { key: 'for', label: 'Wait for', kind: 'duration', required: true, help: 'How long the run waits.' },
    { key: 'pattern', label: 'Pattern', kind: 'pattern' },
    { key: 'node', label: 'Node', kind: 'node' },
    { key: 'port', label: 'Port', kind: 'port', of: 'node' },
    { key: 'reply', label: 'Reply', kind: 'group', fields: [{ key: 'text', label: 'Text', kind: 'text' }] },
    { key: 'steps', label: 'Steps', kind: 'rows', fields: [{ key: 'text', label: 'Text', kind: 'text' }] },
  ]
  const STORED = { phrases: ['refund'], for: '2 hours', pattern: '/a/', node: 'route', port: 'billing', reply: { text: 'Hi.' }, steps: [{ text: 'One.' }] }

  // Fails without: FieldOf drawing each of the seven kinds by its own control.
  it('draws each by its own control, its help once, and no JSON box but the one of other settings', async () => {
    const { root } = await shown(step(STORED), SEVEN, registry(), { nodes: [route, ask], edges: [] })

    expect(root.querySelectorAll('textarea')).toHaveLength(1)
    expect(control(root, 'Wait for').value).toBe('2')
    expect(control(root, 'Port').value).toBe('billing')
    expect(root.textContent!.split('How long the run waits.')).toHaveLength(2)
  })

  // Fails without: the port given the node's config as the values beside it, and its emptying written into the config.
  it('empties the port in the config when its node is changed', async () => {
    const form = await shown(step(STORED), SEVEN, registry(), { nodes: [route, ask], edges: [] })

    const node = control(form.root, 'Node')
    node.value = 'ask'
    node.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()

    expect(form.changes.at(-1)).toEqual({ ...Object.fromEntries(Object.entries(STORED).filter(([key]) => key !== 'port')), node: 'ask' })
  })

  // Fails without: an emptied list given back a stored empty value rows cannot draw.
  it('takes out a stored list rows cannot draw when started with rows', async () => {
    const form = await shown(step({ phrases: '' }), [SEVEN[0]!])

    button(form.root, 'Start with rows').click()
    await nextTick()

    expect(form.changes).toEqual([{}])
  })

  // Fails without: a wait with no number flagging the node, so the draft is not saved.
  it('flags a wait with no number', async () => {
    const flagged: [string, boolean][] = []
    const wait = step({})
    mount({
      render: () =>
        h(NodeForm, {
          node: wait,
          slug: 'wait',
          form: [SEVEN[1]!],
          stored: { nodes: [wait], edges: [] },
          was: 'step',
          versionNumber: 1,
          registry: registry(),
          knowledge: [],
          skills: [],
          heldSkills: [],
          heldKnowledge: [],
          graph: { nodes: [wait], edges: [] },
          problems: [],
          onInvalid: (key: string, is: boolean) => flagged.push([key, is]),
        }),
    })
    await nextTick()

    expect(flagged).toEqual([['for', true]])
  })
})

describe("an approval's limit", () => {
  const approval = (config: Record<string, unknown>): GraphNode => ({ id: 'ask', type: 'approval', known: true, trigger: false, calls_model: false, ports: ['yes', 'no'], config })

  // Fails without: an emptied number that comes back as the stored "" taken for the field's own, so the unit chosen stays.
  it('keeps the unit chosen through a number emptied over a stored empty limit', async () => {
    const form = await shown(approval({ limit: '' }), [DURATION_LIMIT])
    const box = form.root.querySelector('input')!
    const unit = form.root.querySelector('select')!
    const type = async (text: string): Promise<void> => {
      box.value = text
      box.dispatchEvent(new Event('input'))
      await nextTick()
      await nextTick()
    }

    unit.value = 'day'
    unit.dispatchEvent(new Event('change'))
    await nextTick()
    await type('5')
    await type('')
    expect(form.changes.at(-1)).toEqual({ limit: '' })
    await type('7')

    expect(form.changes.at(-1)).toEqual({ limit: '7 days' })
  })
})

describe('a classify node', () => {
  const CLASSIFY_FORM: Field[] = [
    { key: 'classes', label: 'Classes', kind: 'classes', help: 'What the message is sorted by.' },
    { key: 'route', label: 'Leaves by the labels of', kind: 'choice', help: 'A help of the field.', options: 'classes' },
    { key: 'stops', label: 'Leave by a port of its own when', kind: 'names', options: { refused: 'the model refuses', cut: 'the reply is cut short' } },
  ]
  const LANGUAGE = { labels: { en: 'English.', lt: 'Lithuanian.' } }
  const TOPIC = { labels: { billing: 'A bill.', refund: 'Money back.' } }
  const classify = (config: Record<string, unknown>): GraphNode => ({ id: 'sort', type: 'classify', known: true, trigger: false, calls_model: true, ports: ['en', 'lt'], config })
  const inputOf = (root: HTMLElement, words: string, at = 0): HTMLInputElement =>
    [...root.querySelectorAll<HTMLInputElement>('input')].filter((input) => root.querySelector(`label[for="${input.id}"]`)?.textContent?.trim() === words)[at]!
  const route = (root: HTMLElement): HTMLSelectElement | null => {
    const label = [...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === 'Leaves by the labels of')

    return label === undefined ? null : (document.getElementById(label.htmlFor) as HTMLSelectElement)
  }

  // Fails without: the kind classes drawn by ClassesField in NodeForm's chain, and no JSON box for them.
  it('draws the classes as rows', async () => {
    const { root } = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic' }), CLASSIFY_FORM)

    expect([...root.querySelectorAll('fieldset[id*="--class-"] > legend')].map((legend) => legend.textContent?.trim())).toEqual(['language', 'topic'])
    expect(root.querySelectorAll('textarea')).toHaveLength(0)
  })

  // Fails without: the context's config, so the route's list follows the classes as they are typed.
  it("offers the classes as they are typed, Choose a class for none chosen", async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC } }), CLASSIFY_FORM)

    await type(inputOf(classBox(form.root, 1), 'Name'), 'subject')

    expect([...route(form.root)!.options].map((option) => option.textContent?.trim())).toEqual(['Choose a class', 'language', 'subject'])
  })

  // Fails without: the only class said in the route's place, and no route written for it.
  it('says the only class, and draws the choice where a stored route names another', async () => {
    const one = await shown(classify({ classes: { language: LANGUAGE } }), CLASSIFY_FORM)

    expect(route(one.root)).toBeNull()
    expect(one.root.textContent).toContain('language, its only class.')
    expect(one.changes).toEqual([])

    unmount()
    const other = await shown(classify({ classes: { language: LANGUAGE }, route: 'topic' }), CLASSIFY_FORM)

    expect(route(other.root)?.value).toBe('topic')
  })

  // Fails without: a label of the routing class renamed carrying its edge in the same change, and one of another class none.
  it('carries the ports of a label renamed in the routing class alone', async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'language' }), CLASSIFY_FORM)

    await type(inputOf(classBox(form.root, 0), 'Label'), 'eng')
    await type(inputOf(classBox(form.root, 1), 'Label'), 'bill')

    expect(form.ports).toEqual([[{ from: 'en', to: 'eng' }], undefined])
    expect(form.changes[0]!.classes).toEqual({ language: { labels: { lt: 'Lithuanian.', eng: 'English.' } }, topic: TOPIC })
  })

  // Fails without: the ports the node's edges leave by handed to the classes from the graph, so no label moves onto a stop's edge.
  it("moves no label onto the port of a stop's edge", async () => {
    const edges = [{ from: 'sort', port: 'cut', to: 'cut-off' }, { from: 'sort', port: 'en', to: 'english' }]
    const form = await shown(classify({ classes: { language: LANGUAGE }, stops: ['cut'] }), CLASSIFY_FORM, registry(), { nodes: [], edges })

    for (const text of ['c', 'cu', 'cut', 'cute']) {
      await type(inputOf(form.root, 'Label'), text)
    }

    expect(form.ports).toEqual([[{ from: 'en', to: 'c' }], [{ from: 'c', to: 'cu' }], undefined, [{ from: 'cu', to: 'cute' }]])
  })

  // Fails without: the only class's labels carrying their ports where no route is stored.
  it('carries the ports of a label of the only class', async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE } }), CLASSIFY_FORM)

    await type(inputOf(form.root, 'Label'), 'eng')

    expect(form.ports).toEqual([[{ from: 'en', to: 'eng' }]])
  })

  // Fails without: the route following its class renamed in the same change, and taken out with its class removed.
  it('takes the route with its class renamed, and out with its class removed', async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic' }), CLASSIFY_FORM)

    await type(inputOf(classBox(form.root, 1), 'Name'), 'subject')

    expect(form.changes.at(-1)).toEqual({ classes: { language: LANGUAGE, subject: TOPIC }, route: 'subject' })

    ;[...form.root.querySelectorAll('button')].find((one) => one.getAttribute('aria-label') === 'Remove class 2')!.click()
    await nextTick()
    await nextTick()

    expect(form.changes.at(-1)).toEqual({ classes: { language: LANGUAGE } })
    expect(form.root.textContent).toContain('language, its only class.')
  })

  // Fails without: a class or a label whose name is emptied or doubled written under its last whole name, so leaving the panel loses none.
  it('keeps a class and a label whose names are not whole under their last names when the panel is left', async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic' }), CLASSIFY_FORM)

    await type(inputOf(classBox(form.root, 0), 'Name'), '')
    await type(inputOf(classBox(form.root, 0), 'It means'), 'English, the language.')
    await type(inputOf(classBox(form.root, 0), 'Name'), 'topic')
    await type(inputOf(classBox(form.root, 1), 'Label'), '')
    unmount()

    expect(form.invalid.at(-1)).toEqual([expect.any(String), false])
    expect(form.changes.at(-1)!.classes).toEqual({ language: { labels: { en: 'English, the language.', lt: 'Lithuanian.' } }, topic: TOPIC })
  })

  // Fails without: an unfinished name of a class or a label the stored version holds written under its stored name, its route and edge following.
  it('writes a stored class and label emptied key by key under their stored names', async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic' }), CLASSIFY_FORM)

    for (const text of ['topi', 'top', 'to', 't', '']) {
      await type(inputOf(classBox(form.root, 1), 'Name'), text)
    }
    for (const text of ['refun', 'ref', 'r', '']) {
      await type(inputOf(classBox(form.root, 1), 'Label', 1), text)
    }
    unmount()

    expect(form.changes.at(-1)).toEqual({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic' })
  })

  // Fails without: a stored class typed onto another's name written under its stored name, not the last keystroke's.
  it('writes a stored class typed onto the name of another under its stored name', async () => {
    const TONE = { labels: { calm: 'Calm.', warm: 'Warm.' } }
    const form = await shown(classify({ classes: { language: LANGUAGE, tone: TONE, topic: TOPIC }, route: 'topic' }), CLASSIFY_FORM)

    for (const text of ['t', 'to', 'ton', 'tone']) {
      await type(inputOf(classBox(form.root, 2), 'Name'), text)
    }
    unmount()

    expect(form.changes.at(-1)).toEqual({ classes: { language: LANGUAGE, tone: TONE, topic: TOPIC }, route: 'topic' })
  })

  // Fails without: a class never stored written under its last whole name once it is emptied.
  it('writes a new class emptied key by key under its last whole name', async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic' }), CLASSIFY_FORM)

    button(form.root, 'Add a class').click()
    await nextTick()
    await nextTick()
    for (const text of ['t', 'to', 'ton', '']) {
      await type(inputOf(classBox(form.root, 2), 'Name'), text)
    }
    await type(inputOf(classBox(form.root, 2), 'Label'), 'calm')
    await type(inputOf(classBox(form.root, 2), 'Label', 1), 'warm')

    expect(Object.keys(form.changes.at(-1)!.classes as object)).toEqual(['language', 'topic', 'ton'])
  })

  // Fails without: the node's stops handed to the classes from the config, said for the routing class alone.
  it("says a label of the routing class named as one of the node's stops", async () => {
    const form = await shown(classify({ classes: { language: LANGUAGE, topic: TOPIC }, route: 'topic', stops: ['refused'] }), CLASSIFY_FORM)

    await type(inputOf(classBox(form.root, 0), 'Label'), 'refused')
    expect(form.root.textContent).not.toContain('refused is also a stop of this node')

    await type(inputOf(classBox(form.root, 1), 'Label'), 'refused')
    expect(form.root.textContent).toContain('refused is also a stop of this node: a port may be only one of them.')
  })

  // Fails without: an emptied class map given back a stored empty value rows cannot draw.
  it('takes out stored classes rows cannot draw when started with rows', async () => {
    const form = await shown(classify({ classes: '' }), [CLASSIFY_FORM[0]!])

    button(form.root, 'Start with rows').click()
    await nextTick()

    expect(form.changes).toEqual([{}])
  })
})

describe("the model's block", () => {
  const MODEL_FORM: Field[] = [
    { key: 'instructions', label: 'Instructions', kind: 'long_text' },
    { key: 'model', label: 'Model', kind: 'choice', options: 'models' },
    { key: 'provider', label: 'Provider', kind: 'choice', options: 'providers' },
    { key: 'max_tokens', label: 'Max tokens', kind: 'number' },
    { key: 'timeout', label: 'Timeout, seconds', kind: 'number' },
    { key: 'history', label: 'History', kind: 'choice', options: 'histories' },
  ]
  const detail = (model: string, provider: string | null, temperature: number | null, bySdk = false) => ({ model, provider, temperature, by_sdk: bySdk, off: false })
  const models = (configure = true): Registry =>
    registry({
      models: ['claude-haiku-4-5', 'gpt-5-mini', 'gpt-5.2', 'local-one', 'mistral-large'],
      providers: ['anthropic', 'openai'],
      model_details: [
        detail('claude-haiku-4-5', 'anthropic', 1, true),
        detail('gpt-5-mini', 'openai', null),
        detail('gpt-5.2', 'openai', null),
        detail('local-one', null, null),
        detail('mistral-large', 'mistral', null),
      ],
      can: { configure },
    })
  const agent = (config: Record<string, unknown>): GraphNode => ({ id: 'answer', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config })

  // Fails without: the block drawn after the model's own fields, and nothing written by drawing it.
  it('draws the settings of the model after its fields and writes nothing untouched', async () => {
    const stored = { model: 'claude-haiku-4-5', max_tokens: 400, temperature: 0.7, options: { thinking: { type: 'enabled' }, beta: ['x'] } }
    const { root, changes } = await shown(agent(stored), MODEL_FORM, models())
    const labels = [...root.querySelectorAll('label, [role=group] > span')].map((one) => one.textContent?.trim())

    expect(labels.indexOf('Settings of claude-haiku-4-5')).toBeGreaterThan(labels.indexOf('Timeout, seconds'))
    expect(labels.indexOf('Settings of claude-haiku-4-5')).toBeLessThan(labels.indexOf('History'))
    expect(control(root, 'Temperature').value).toBe('0.7')
    expect(changes).toEqual([])
  })

  // Fails without: the provider set with the model it follows, in the same change.
  it('sets the provider with the model in one change, and leaves one a person set otherwise', async () => {
    const form = await shown(agent({ model: 'claude-haiku-4-5', provider: 'anthropic' }), MODEL_FORM, models())

    await choose(control(form.root, 'Model'), 'gpt-5.2')
    expect(form.changes).toEqual([{ model: 'gpt-5.2', provider: 'openai' }])

    await choose(control(form.root, 'Provider'), 'anthropic')
    await choose(control(form.root, 'Model'), 'gpt-5-mini')
    expect(form.changes.at(-1)).toEqual({ model: 'gpt-5-mini', provider: 'anthropic' })
  })

  // Fails without: the form's memory of a provider it set by following, kept through the provider's default for the model.
  it("follows the model after the provider's default where the form set the provider by following", async () => {
    const form = await shown(agent({ model: 'claude-haiku-4-5', provider: 'anthropic' }), MODEL_FORM, models())

    await choose(control(form.root, 'Model'), '')
    expect(form.changes.at(-1)).toEqual({ provider: 'anthropic' })
    await choose(control(form.root, 'Model'), 'gpt-5.2')
    expect(form.changes.at(-1)).toEqual({ provider: 'openai', model: 'gpt-5.2' })
  })

  // Fails without: the memory of a provider set by following held by the holder the form is handed, which outlives its redraw.
  it('keeps the memory of a provider set by following through a redraw of the form', async () => {
    const form = await shown(agent({ model: 'claude-haiku-4-5', provider: 'anthropic' }), MODEL_FORM, models(), undefined, { followed: false })

    await choose(control(form.root, 'Model'), '')
    await choose(control(form.root, 'Model'), 'gpt-5.2')
    await form.give({ provider: 'anthropic' })
    await form.remount()
    await choose(control(form.root, 'Model'), 'gpt-5.2')

    expect(form.changes.at(-1)).toEqual({ provider: 'openai', model: 'gpt-5.2' })
  })

  // Fails without: a provider chosen by hand clearing the memory in the holder, so a redraw does not bring it back.
  it('keeps a provider chosen by hand through a redraw of the form', async () => {
    const following = { followed: true }
    const form = await shown(agent({ provider: 'anthropic' }), MODEL_FORM, models(), undefined, following)

    await choose(control(form.root, 'Provider'), 'anthropic')
    await form.remount()
    await choose(control(form.root, 'Model'), 'gpt-5.2')

    expect(following.followed).toBe(false)
    expect(form.changes.at(-1)).toEqual({ provider: 'anthropic', model: 'gpt-5.2' })
  })

  // Fails without: a followed provider taken out where the new model names none, or one config/ai.php lacks.
  it.each([['local-one'], ['mistral-large']])('takes a followed provider out for %s', async (model) => {
    const form = await shown(agent({ model: 'claude-haiku-4-5', provider: 'anthropic' }), MODEL_FORM, models())

    await choose(control(form.root, 'Model'), model)
    expect(form.changes.at(-1)).toEqual({ model })
  })

  // Fails without: the model added beside the choice chosen with the provider it was added under, held as one of Settings whose
  // temperature is not known yet, and the canvas asked to read the registry again.
  it('chooses a model added beside the choice, says nothing yet of its temperature, and asks for the registry again', async () => {
    get.mockImplementation(async (path: string) => (path === 'settings' ? { stamp: 's', migrated: true, can: { configure: true }, providers: [{ name: 'openai', set: true, last4: null, default: true, models: 1 }] } : { fields: [] }))
    post.mockReset().mockResolvedValue({})
    const form = await shown(agent({ model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 0.7 }), MODEL_FORM, models())

    button(form.root, 'Add a model').click()
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()
    const id = control(form.root, 'Model id')
    id.value = 'gpt-6'
    id.dispatchEvent(new Event('input'))
    form.root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await new Promise((resolve) => setTimeout(resolve))
    await nextTick()

    expect(form.changes.at(-1)).toEqual({ model: 'gpt-6', provider: 'openai', temperature: 0.7 })
    expect(form.root.textContent).not.toContain('gpt-6 takes no temperature')
    expect(form.added).toEqual(['gpt-6'])
    expect(control(form.root, 'Model').value).toBe('gpt-6')
    expect(form.root.textContent).not.toContain('Not among the models of Settings.')
  })

  // Fails without: the sentence in the place of the button for one who may not change the settings, the stored model kept and said.
  it('says who adds a model to one who may not, and keeps a stored model Settings lacks', async () => {
    const { root } = await shown(agent({ model: 'claude-3-opus' }), MODEL_FORM, models(false))

    expect([...root.querySelectorAll('button')].some((one) => one.textContent?.trim() === 'Add a model')).toBe(false)
    expect(root.textContent).toContain('A model is added by one who may change the settings.')
    expect(control(root, 'Model').value).toBe('claude-3-opus')
    expect(root.textContent).toContain('Not among the models of Settings. It is kept until another is chosen.')
  })

  // Fails without: "Add a model" right under the model's choice, before its help and its changed line.
  it('draws Add a model under the choice, then the help, then the changed line', async () => {
    const form = MODEL_FORM.map((field) => (field.key === 'model' ? { ...field, help: 'One of the models of Settings.' } : field))
    const { root } = await shown(agent({ model: 'claude-haiku-4-5', provider: 'anthropic' }), form, models())

    await choose(control(root, 'Model'), 'gpt-5.2')
    const select = control(root, 'Model')
    const add = button(root, 'Add a model')
    const help = document.getElementById(`${select.id}-help`)!
    const changed = document.getElementById(`${select.id}-changed`)!
    const after = (first: Node, second: Node): boolean => (first.compareDocumentPosition(second) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0

    expect(help.textContent?.trim()).toBe('One of the models of Settings.')
    expect([after(select, add), after(add, help), after(help, changed)]).toEqual([true, true, true])
  })

  // Fails without: a key nobody describes listed, removed in one change, and the removal said by its key as the version shown holds it.
  it('lists a key nobody describes and removes it in one change', async () => {
    const form = await shown(agent({ model: 'gpt-5.2', note: { a: 1 } }), MODEL_FORM, models())

    expect(form.root.textContent).toContain('{"a":1}')
    expect(form.root.textContent).toContain("Keys this node's type does not describe.")
    await press(form.root, 'Remove note')

    expect(form.changes).toEqual([{ model: 'gpt-5.2' }])
    expect(form.root.textContent).not.toContain('Also stored in this node')
    expect(form.root.textContent).toContain('note has been removed since version 1.')
  })

  // Fails without: a key of `options` listed by its path, removed with `options` when it is left empty, and the temperature's field on at once.
  it('removes the thinking by its path, options with it, and turns the temperature on', async () => {
    const thinking = { type: 'enabled', budget_tokens: 2000 }
    const form = await shown(agent({ model: 'claude-haiku-4-5', temperature: 0.7, options: { thinking } }), MODEL_FORM, models())

    expect(control(form.root, 'Temperature').readOnly).toBe(true)
    expect(form.root.textContent).toContain('Settings of the model that no field above describes.')
    expect(buttons(form.root)).not.toContain('Remove temperature')
    await press(form.root, 'Remove options › thinking')

    expect(form.changes).toEqual([{ model: 'claude-haiku-4-5', temperature: 0.7 }])
    expect(control(form.root, 'Temperature').readOnly).toBe(false)
  })

  // Fails without: a temperature not sent listed with its reason under no help, and kept by an edit of another field.
  it('lists a temperature the model takes none of, and keeps it through another edit', async () => {
    const form = await shown(agent({ model: 'gpt-5-mini', temperature: 0.7, max_tokens: 400 }), MODEL_FORM, models())

    expect(form.root.textContent).toContain('gpt-5-mini takes no temperature, so it is not sent.')
    expect(form.root.textContent).not.toContain("Keys this node's type does not describe.")
    expect(form.changes).toEqual([])
    const box = control(form.root, 'Max tokens')
    box.value = '500'
    box.dispatchEvent(new Event('input'))
    await nextTick()

    expect(form.changes.at(-1)).toEqual({ model: 'gpt-5-mini', temperature: 0.7, max_tokens: 500 })
  })

  // Fails without: what was removed read against the model chosen now, so a key the stored model drew and this one lists is said once removed.
  it('says a key removed that only the model chosen now lists', async () => {
    const named = models()
    named.model_settings = [{ key: 'top', label: 'Top', kind: 'number', path: ['top'], models: ['gpt-5.2'] }]
    const form = await shown(agent({ model: 'gpt-5.2', options: { top: 2 } }), MODEL_FORM, named)

    await choose(control(form.root, 'Model'), 'gpt-5-mini')
    await press(form.root, 'Remove options › top')

    expect(form.changes.at(-1)).toEqual({ model: 'gpt-5-mini', provider: 'openai' })
    expect(form.root.textContent).toContain('options › top is 2 in version 1.')
  })

  // Fails without: a removed temperature left out of the lines under Also stored where the Temperature field says it.
  it('says a removed temperature out of range once, under the Temperature field', async () => {
    const form = await shown(agent({ model: 'claude-haiku-4-5', temperature: 1.4 }), MODEL_FORM, models())

    await press(form.root, 'Remove temperature')

    expect(form.changes.at(-1)).toEqual({ model: 'claude-haiku-4-5' })
    expect(form.root.textContent!.split('is 1.4 in version 1.').length - 1).toBe(1)
  })

  // Fails without: a temperature on a model Settings does not hold listed with the sentence that says so.
  it('lists a temperature on a model Settings does not hold', async () => {
    const { root } = await shown(agent({ model: 'claude-3-opus', temperature: 0.7 }), MODEL_FORM, models())

    expect(root.textContent).toContain('claude-3-opus is not among the models of Settings, so whether it is sent is not known here.')
  })
})

describe('Also stored in this node', () => {

  // Fails without: the JSON box taken from every type of the package, its keys listed under "Also stored in this node".
  it.each(BUILT_IN_TYPES.map((one) => [one.type]))('draws no JSON box on %s', async (type) => {
    const { root } = await shown(stepNode(type, { note: 1 }), [])

    expect(root.querySelector('textarea')).toBeNull()
    expect(buttons(root)).toContain('Remove note')
  })

  // Fails without: an application's type kept to its box, "Other settings" with a form and "Settings" with none.
  it("keeps the box of an application's type", async () => {
    const labels = (root: HTMLElement): string[] => [...root.querySelectorAll('label')].map((one) => one.textContent!.trim())
    const withForm = await shown(stepNode('acme.step', { note: 1 }), [{ key: 'body', label: 'Body', kind: 'text' }])

    expect(labels(withForm.root)).toContain('Other settings')
    unmount()
    const without = await shown(stepNode('acme.step', { note: 1 }), [])

    expect(labels(without.root)).toContain('Settings')
    expect(without.root.textContent).not.toContain('Also stored in this node')
  })

  // Fails without: removeStored() moving the focus to the last line that says what was removed once no entry is left.
  it('moves the focus after the last Remove to the last line that says what was removed', async () => {
    const { root } = await shown(stepNode('output', { note: 1, tag: 'kept' }), [])

    button(root, 'Remove note').click()
    await nextTick()
    await nextTick()
    expect(document.activeElement).toBe(button(root, 'Remove tag'))

    button(root, 'Remove tag').click()
    await nextTick()
    await nextTick()
    const lines = [...root.querySelectorAll('p')].filter((one) => one.textContent?.includes('version 1'))
    expect(lines.map((one) => one.textContent?.trim().split(' ')[0])).toEqual(['note', 'tag'])
    expect(document.activeElement).toBe(lines.at(-1))
    expect(lines.at(-1)!.getAttribute('tabindex')).toBe('-1')
  })
})

describe("a guard's options", () => {
  const GUARD_FORM: Field[] = [
    { key: 'use', label: 'Guard', kind: 'choice', help: 'A help of the field.', options: 'guards' },
    { key: 'text', label: 'Text', kind: 'long_text', template: true, default: '{{ last.text }}' },
  ]
  const ECHO: GuardDetail = { name: 'echo', requires: [], fields: [{ key: 'text', label: 'Guarded text', kind: 'text' }, { key: 'tone', label: 'Tone', kind: 'text' }], validates: false }
  const guards = registry({ guards: ['withhold', 'limit', 'echo'], guard_details: [WITHHOLD, GUARD_LIMIT, ECHO] })
  const guard = (config: Record<string, unknown>): GraphNode => ({ id: 'guard_1', type: 'guard', known: true, trigger: false, calls_model: false, ports: ['out'], config })

  const STRICT: GuardDetail = { name: 'strict', requires: ['pattern', 'level'], fields: [{ key: 'pattern', label: 'Pattern', kind: 'pattern' }], validates: false }
  /** The names of the option rows drawn. */
  const option = (root: HTMLElement): string[] => [...root.querySelectorAll('code')].filter((one) => one.id.endsWith('-option')).map((one) => one.textContent!.trim())

  // Fails without: the guard's options drawn under its name, and a stray key listed as stored and among no options.
  it('draws the options under the guard and a key no field names under Also stored', async () => {
    const form = await shown(guard({ use: 'withhold', pattern: '/a/', fallback: 'No.', note: 1 }), GUARD_FORM, guards)

    expect(form.root.textContent).toContain('Options of withhold')
    expect(control(form.root, 'Pattern').value).toBe('/a/')
    expect(option(form.root)).toEqual([])
    expect(buttons(form.root)).toContain('Remove note')
    expect(form.root.textContent).not.toContain('version 1.')
    expect(form.changes).toEqual([])
  })

  // Fails without: the guard's options drawn after the node's last field, its Text.
  it("draws the guard's options after the Text", async () => {
    const form = await shown(guard({ use: 'withhold', pattern: '/a/', fallback: 'No.' }), GUARD_FORM, guards)
    const text = [...form.root.querySelectorAll('label, span')].find((one) => one.textContent?.trim() === 'Text')!
    const options = document.getElementById(form.root.querySelector('[role=group][aria-labelledby$="-guard-options-heading"]')!.getAttribute('aria-labelledby')!)!

    expect(options.textContent?.trim()).toBe('Options of withhold')
    expect(text.compareDocumentPosition(options) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: a required option no field names kept as its row, which must be given a value, and a stray key listed.
  it('keeps a required option no field names as a row, and lists a stray key', async () => {
    const form = await shown(guard({ use: 'strict', pattern: '/a/', level: 2, note: 1 }), GUARD_FORM, registry({ guards: ['strict'], guard_details: [STRICT] }))

    expect(option(form.root)).toEqual(['level'])
    expect(buttons(form.root)).toContain('Remove note')
    expect(buttons(form.root)).not.toContain('Remove level')
  })

  // Fails without: an option's edit reaching the node, and its fault holding the save.
  it("sends an option's edit and flags its fault", async () => {
    const form = await shown(guard({ use: 'limit', most: 3 }), GUARD_FORM, guards)
    const most = control(form.root, 'Most')

    await type(most, '4')
    expect(form.changes).toEqual([{ use: 'limit', most: 4 }])
    await typeNoNumber(most as HTMLInputElement)

    expect(form.invalid.map(([, is]) => is)).toEqual([true])
  })

  // Fails without: the keys of a guard the registry does not describe listed under "Also stored in this node", where they can be removed.
  it('lists the keys of a guard it does not know under Also stored', async () => {
    const form = await shown(guard({ use: 'gone', pattern: '/a/' }), GUARD_FORM, guards)

    expect(form.root.textContent).not.toContain('Options of')
    expect(form.root.textContent).toContain('Also stored in this node')
    expect(buttons(form.root)).toContain('Remove pattern')
  })

  // Fails without: a guard's field keyed as one of the node's own left to the node's field, so the key has one control.
  it("draws a guard's field of the node's own key once, by the node's field", async () => {
    const form = await shown(guard({ use: 'echo', text: 'Hi', tone: 'calm' }), GUARD_FORM, guards)
    const labels = [...form.root.querySelectorAll('label')].map((one) => one.textContent!.trim())

    expect(labels).toContain('Tone')
    expect(labels).not.toContain('Guarded text')
  })

  // Fails without: the node's problems handed to the guard's block, so its refusal stands under the option and still in the panel's list.
  it("says the guard's refusal under its option and among the node's problems", async () => {
    const form = await shown(guard({ use: 'withhold', pattern: '/a/' }), GUARD_FORM, guards, { nodes: [], edges: [] }, undefined, [NO_FALLBACK])
    const fallback = control(form.root, 'Fallback')

    expect(fallback.getAttribute('aria-invalid')).toBe('true')
    expect((fallback.getAttribute('aria-describedby') ?? '').split(' ').map((id) => document.getElementById(id)?.textContent?.trim())).toContain(NO_FALLBACK)
    expect([...form.root.querySelectorAll('li')].map((line) => line.textContent?.trim())).toContain(NO_FALLBACK)
    expect(form.invalid).toEqual([])
  })
})

describe('a sub-flow node', () => {
  const FORM: Field[] = [
    { key: 'flow', label: 'Flow', kind: 'choice', options: 'flows' },
    { key: 'input', label: 'Input', kind: 'given', help: 'What the called flow is given, by the fields it takes. Each is a text of your own or a value of this run.' },
  ]
  const call = { node: 'step', flow: { slug: 'customer-note', name: 'Customer note' }, version: { number: 5, hash: '41d0b6e2ffffffff' }, active: { number: 5, hash: '41d0b6e2ffffffff' }, behind: false }
  const TAKES = { version: 5, trigger: 'trigger.manual', source: null, on: [], named: [], fields: [{ name: 'order', type: 'integer' }] }
  const node = stepNode('subflow', { flow: 'customer-note' })

  // Fails without: the line hidden by a problem of the node, or not drawn under the choice of the flow.
  it('says the version a save would call under the flow, also while a required field is missing', async () => {
    const { root } = await shown(node, FORM, registry({ flows: [{ slug: 'customer-note', name: 'Customer note' }] }), undefined, undefined, ['the input of customer-note needs order'], { call, callChecked: true })

    expect(words(root)).toContain('Saved now, this version will call version 5 41d0b6e2 of Customer note, the one active there.')
    expect(words(root)).toContain('the input of customer-note needs order')
    expect(words(root).indexOf('Flow')).toBeLessThan(words(root).indexOf('The version it calls'))
  })

  // Fails without: the version's own call said as one a save would take.
  it('says of a call the check did not answer when the version was made', async () => {
    const { root } = await shown(node, FORM, registry(), undefined, undefined, [], { call })

    expect(words(root)).toContain('the version of Customer note that was active when this version was made.')
  })

  // Fails without: the label tied to nothing, so a screen reader reads the sentence with no name.
  it('names the line by its label', async () => {
    const { root } = await shown(node, FORM, registry(), undefined, undefined, [], { call })
    const line = root.querySelector('[role="group"][aria-labelledby]')!

    expect(document.getElementById(line.getAttribute('aria-labelledby')!)?.textContent).toBe('The version it calls')
  })

  // Fails without: the form of what the called version takes, its edit sent as the node's setting and no JSON box.
  it('draws what the called run is given by the fields of its version', async () => {
    const { root, changes } = await shown(node, FORM, registry(), undefined, undefined, [], { call: { ...call, takes: TAKES } })

    await type(control(root, 'order Whole number'), '7')

    expect(changes).toEqual([{ flow: 'customer-note', input: { order: { value: 7 } } }])
    expect(words(root).split('What the called flow is given').length).toBe(2)
    expect(root.querySelector('textarea')).toBeNull()
  })

  // Fails without: an input stored as no map put back by "Start again", as a stored empty text is under another field.
  it('takes out an input that is no map', async () => {
    const { root, changes } = await shown({ ...node, config: { flow: 'customer-note', input: '' } }, FORM, registry(), undefined, undefined, [], { call: { ...call, takes: TAKES } })

    await press(root, 'Start again')

    expect(changes).toEqual([{ flow: 'customer-note' }])
  })

  // Fails without: an input stored empty got back as it was stored once its last entry is taken out.
  it.each([[{}], [[]]])('leaves an input stored as %j so where nothing is given', async (input) => {
    const { root, changes } = await shown({ ...node, config: { flow: 'customer-note', input } }, FORM, registry(), undefined, undefined, [], { call: { ...call, takes: TAKES } })

    await type(control(root, 'order Whole number'), '7')
    await type(control(root, 'order Whole number'), '')

    expect(changes.at(-1)).toEqual({ flow: 'customer-note', input })
  })

  // Fails without: the section left out while no version is known, its warning of a changed setting with it.
  it('draws nothing of the input while the version is not known', async () => {
    const { root } = await shown({ ...node, config: { flow: 'customer-note', input: { order: { value: 7 } } } }, FORM, registry(), undefined, undefined, [], { call: undefined, following: { followed: true } })

    expect(words(root)).not.toContain('Input')
    expect(root.querySelector('textarea')).toBeNull()
  })

  // Fails without: the problem of an input said while the input itself, stored as no map, is not drawn.
  it('says the problem of the input while the version is not known', async () => {
    const sentence = 'input must be a map of names to values'
    const stored = { ...node, config: { flow: 'customer-note', input: 7 } }
    const { root } = await shown(stored, FORM, registry(), undefined, undefined, [sentence])

    expect(words(root).split(sentence)).toHaveLength(3)
  })
})

describe('what a failed step does', () => {
  const GROUP = 'When this step fails'
  const FAILURE = failureFieldsOf(REGISTRY, 'agent')
  const host = registry({ nodes: [{ type: 'host.reply', trigger: false, calls_model: false, form: [], failure: FAILURE }] })
  const stored = () => stepNode('host.reply', { a: 1, on_failure: 'error' })
  const box = (root: HTMLElement): HTMLTextAreaElement => root.querySelector('textarea')!

  // Fails without: the group drawn after every other setting of a type that shows it, and only of such a type.
  it('draws the group last', async () => {
    const { root } = await shown(stepNode('agent', { instructions: 'Answer.' }), fieldsOf(REGISTRY, 'agent'), REGISTRY)
    const body = document.getElementById(head(root, GROUP).getAttribute('aria-controls')!)!
    const controls = [...root.querySelectorAll('input, select, textarea')]

    expect(controls.slice(-2)).toEqual([...body.querySelectorAll('select')])
    unmount()
    const trigger = await shown(triggerNode('trigger.manual', {}), fieldsOf(REGISTRY, 'trigger.manual'), REGISTRY)
    expect(heads(trigger.root)).toEqual([])
  })

  // Fails without: the texts no box shows standing over the group, so that it stays the last.
  it('stands after the texts that no box shows', async () => {
    const unsent = new Map([['step gone', 'abc']])
    const form = fieldsOf(REGISTRY, 'agent')
    const { root } = await shown(stepNode('agent', {}), form, REGISTRY, undefined, undefined, [], { unsent })
    const kept = root.querySelector('[data-kept-texts]')!

    expect(words(kept)).toContain('abc')
    expect(kept.compareDocumentPosition(head(root, GROUP)) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: the closed group saying what the run does when the step fails, and that the stored version differs.
  it('says closed what a failed step does', async () => {
    const { root } = await shown(stepNode('agent', { try_again: 2 }), fieldsOf(REGISTRY, 'agent'), REGISTRY)

    expect(lineOf(root, GROUP)).toBe('Tried twice more, ends the run as failed')
    await choose(control(root, 'Then'), 'error')

    expect(lineOf(root, GROUP)).toBe('Tried twice more, then leaves by error, changed')
  })

  // Fails without: the two keys counted as drawn, so the box of the other settings shows, takes and drops them.
  it('keeps the whole-JSON box of a type with no form, without the two keys', async () => {
    const { root, changes, invalid } = await shown(stored(), [], host)

    expect(JSON.parse(box(root).value)).toEqual({ a: 1 })
    expect(heads(root).map((one) => one.title)).toEqual([GROUP])

    await type(box(root), '{ "a": 2 }')
    expect(changes.at(-1)).toEqual({ a: 2, on_failure: 'error' })

    await type(box(root), '{ "a": 2, "on_failure": "error" }')
    expect(words(root)).toContain('on_failure has a field of its own below.')
    expect(invalid.at(-1)).toEqual(['\u0000other', true])
  })

  // Fails without: a key left out only where the group draws it for the type.
  it('keeps the two keys among the other settings of a type whose group does not draw them', async () => {
    const bare = await shown(stored(), [], registry({ nodes: [{ type: 'host.reply', trigger: false, calls_model: false, form: [] }] }))

    expect(JSON.parse(box(bare.root).value)).toEqual({ a: 1, on_failure: 'error' })
    unmount()
    const { root } = await shown(stepNode('output', { on_failure: 'error' }), fieldsOf(REGISTRY, 'output'), REGISTRY)

    expect(words(root)).toContain('Also stored in this node')
    expect(words(root)).toContain('on_failure')
  })

  // Fails without: the two keys counted as the node's own, so a guard that names no fields draws them as its options.
  it('does not draw the two keys among the options of a guard that names no fields', async () => {
    const { root } = await shown(stepNode('guard', { use: 'house_rule', on_failure: 'error' }), fieldsOf(REGISTRY, 'guard'), { ...REGISTRY, guard_details: [{ name: 'house_rule', requires: [], fields: [], validates: false }] })

    expect([...root.querySelectorAll('input, textarea')].map((one) => (one as HTMLInputElement).value)).not.toContain('on_failure')
    expect(words(root)).not.toContain('on_failure')
  })

  // Fails without: the line that says the settings of a failure differ from the stored version's.
  it('says that the group changed since the stored version', async () => {
    const { root } = await shown(stepNode('agent', { instructions: 'Answer.' }), fieldsOf(REGISTRY, 'agent'), REGISTRY)

    expect(words(root)).not.toContain('Changed since version 1.')
    await choose(control(root, 'Then'), 'error')

    expect(words(root)).toContain('Changed since version 1.')
  })
})
