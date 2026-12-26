import { EditorView } from '@codemirror/view'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, h, nextTick, reactive, ref } from 'vue'
import { ApiError } from '../../api'
import type { Graph } from '../../graph/edit'
import type { Field, Given, InputTakes, NodeCall } from '../../types'
import { stubLayout } from '../../values/fixture'
import { boxes, button, buttons, choose, control, describing, duplicateIds, mountsApps, press, settle, settleTimers, type, words } from '../../testing'
import { givingNode, link, stepNode } from '../../graph/testing'
import { useCalledForm } from './calledForm'
import GivenField from './GivenField.vue'
import { fieldsToStore, type InputField } from './inputFields'
import { inputField, MAIL_FIELDS } from './testing'
import { nodeForm } from '../testing'
import type { Unsent } from './unsent'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../../api', async (original) => ({ ...(await original<typeof import('../../api')>()), get }))

const INPUT: Field = { key: 'input', label: 'Input', kind: 'given' }

const GIVES: Given[] = [
  { path: 'text', type: 'string' },
  { path: 'structured', type: 'group' },
  { path: 'structured.count', type: 'integer' },
]
const NODE = { ...stepNode('subflow', { flow: 'customer-note' }), id: 'call' }
const GRAPH: Graph = { nodes: [givingNode('start', 'trigger.chat', [{ path: 'text', type: 'string' }], true), givingNode('sort', 'agent', GIVES), NODE], edges: [link('start', 'sort'), link('sort', 'call')] }

const ORDER = inputField('order', { type: 'integer', required: true })
const NOTE = inputField('note')
const NOTICE = inputField('notice', { type: 'group', required: true, fields: [inputField('title', { required: true }), inputField('city')] })

const takes = (fields: InputField[] | null, more: Partial<InputTakes> = {}): InputTakes => ({ version: 5, trigger: 'trigger.manual', source: null, on: [], named: [], fields: fields === null ? null : fieldsToStore(fields)!, ...more })
const EVENT = takes(null, { trigger: 'trigger.event', source: 'order-paid' })

const callOf = (taken: InputTakes | null, flow = { slug: 'customer-note', name: 'Customer note' }): NodeCall => {
  const version = taken === null ? null : { number: 5, hash: '41d0b6e2ffffffff' }

  return { node: 'call', flow, version, active: version, behind: false, takes: taken }
}

beforeAll(() => {
  stubLayout()
})

beforeEach(() => {
  get.mockReset().mockResolvedValue({ fields: [] })
})

const { mount } = mountsApps()

/** The section as the form of the node draws it: an edit becomes its value, and `held.call` is the check's answer. */
async function drawn(given: InputField[] | InputTakes | null, value?: unknown, problems: string[] = []): Promise<{ root: HTMLElement; sent: unknown[]; held: { value: unknown; call: NodeCall | undefined } }> {
  const held = reactive<{ value: unknown; call: NodeCall | undefined }>({ value, call: callOf(Array.isArray(given) ? takes(given) : given) })
  const sent: unknown[] = []
  const { root } = mount({
    setup() {
      const called = useCalledForm(() => held.call)

      return () =>
        h(GivenField, {
          field: INPUT,
          value: held.value,
          id: 'input',
          describedBy: '',
          node: NODE,
          called: called.value,
          graph: GRAPH,
          problems,
          onUpdate: (next: unknown) => {
            sent.push(next)
            held.value = next
          },
        })
    },
  })
  await settleTimers(2)

  return { root, sent, held }
}

const at = <T extends HTMLElement = HTMLElement>(id: string): T => document.getElementById(id) as T
const editorOf = (id: string): HTMLElement => document.querySelector<HTMLElement>(`[role="textbox"][aria-labelledby="${id}-label"]`)!
const writeText = async (id: string, text: string): Promise<void> => {
  const view = EditorView.findFromDOM(editorOf(id))!
  view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } })
  await settle()
}
const turn = async (id: string, side: 'fixed' | 'run'): Promise<void> => {
  at(`${id}--side-${side}`).click()
  await settle()
}
const sides = (root: HTMLElement): string[] => [...root.querySelectorAll('[role="radiogroup"]')].map((one) => `${one.getAttribute('aria-label')}: ${[...one.querySelectorAll('[role="radio"]')].map(words).join(' / ')}`)
const pick = async (id: string, row: string): Promise<void> => {
  at(id).click()
  await settle()
  ;[...document.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes(row))!.click()
  await settle()
}

describe('the section Input of a sub-flow node', () => {
  // Fails without: the section kept back until a version is known, and drawn once it is.
  it('draws nothing with no version', async () => {
    const { root, held } = await drawn(null, { note: 'a' })
    expect(words(root)).toBe('')

    held.call = callOf(takes([NOTE]))
    await settleTimers(2)
    expect(words(editorOf('input--field-note'))).toBe('a')
  })

  // Fails without: the fields in the version's order under the label, then the help that names the version and the flow.
  it('draws the fields of the version, and says which version names them', async () => {
    const { root, sent } = await drawn([ORDER, NOTE], { order: { value: 7 }, note: 'Hello' })
    const said = words(root)

    expect(control(root, 'order Whole number, required').value).toBe('7')
    expect(words(editorOf('input--field-note'))).toBe('Hello')
    expect(said.indexOf('order')).toBeLessThan(said.indexOf('note'))
    expect(describing(root, at('input')).trim()).toBe('What the called run is given: the fields version 5 of Customer note names. Each is written here, with the control of its type, or chosen from the run.')
    expect(duplicateIds(root)).toEqual([])
    expect(sent).toEqual([])
  })

  // Fails without: the switch on every field but a plain text, with a group's own words.
  it('draws the switch on every field but a plain text', async () => {
    const { root } = await drawn([ORDER, NOTE, inputField('tone', { values: ['warm', 'plain'] }), NOTICE])

    expect(sides(root)).toEqual([
      'order: A fixed value / A value from the run',
      'tone: A fixed value / A value from the run',
      'notice: Field by field / A value from the run',
    ])
  })

  // Fails without: an edit sending the entries beside it as they are stored, in their places, whatever other form they could take.
  it('sends the entries of the other fields as they are stored', async () => {
    const { root, sent } = await drawn([ORDER, NOTE, inputField('tone', { values: ['warm', 'plain'] }), inputField('subject', { required: true }), inputField('city')], { tone: 'warm', old: 'x', note: { value: 'Hello' }, subject: '' })
    expect(words(root)).not.toContain('subject is required')

    await type(control(root, 'order Whole number, required'), '7')
    await turn('input--field-tone', 'run')

    expect(sent.map((one) => JSON.stringify(one))).toEqual(['{"tone":"warm","old":"x","note":{"value":"Hello"},"subject":"","order":{"value":7}}', '{"old":"x","note":{"value":"Hello"},"subject":"","order":{"value":7}}'])
  })

  // Fails without: each edit made from the newest rows and entries, where another came before the section is drawn again.
  it('keeps every edit made before it is drawn again', async () => {
    const { root, sent } = await drawn([ORDER, NOTICE], { notice: { fields: { title: 'Roof', old: 'x' } }, gone: 'y' })
    const write = (id: string, text: string): void => EditorView.findFromDOM(editorOf(id))!.dispatch({ changes: { from: 0, insert: text } })

    at('input--field-order--side-run').click()
    write('input--field-notice--field-title', 'Flat ')
    write('input--field-notice--field-city', 'Vilnius')
    button(root, 'Remove old').click()
    button(root, 'Remove gone').click()
    await settle()

    expect(sent.at(-1)).toEqual({ notice: { fields: { title: 'Flat Roof', city: 'Vilnius' } } })
    expect(at('input--field-order--side-run').getAttribute('aria-checked')).toBe('true')
  })

  // Fails without: an edit deep in the groups written under the names of its groups.
  it('writes a field of a group inside a group at its place', async () => {
    const { sent } = await drawn(takes(null, { trigger: 'trigger.flow', source: 'tenders', named: [{ name: 'notice.buyer.city', type: 'string', list: false }] }), { fields: { fields: { notice: { fields: { title: 'Roof' } } } } })

    await writeText('input--field-fields--field-notice--field-buyer--field-city', 'Vilnius')

    expect(sent).toEqual([{ fields: { fields: { notice: { fields: { buyer: { fields: { city: 'Vilnius' } }, title: 'Roof' } } } } }])
  })

  // Fails without: a string on one side of a field of any value, and the chosen path on the other.
  it('writes a text or a value of the run for a field of any value', async () => {
    const { root, sent } = await drawn(takes(null, { trigger: 'trigger.event', source: 'order-paid', named: [{ name: 'extra', type: 'any', list: false }] }))

    await writeText('input--field-fields--field-extra', 'Hello')
    await turn('input--field-fields--field-extra', 'run')
    await pick('input--field-fields--field-extra', 'structured › count')

    expect(sent).toEqual([{ fields: { fields: { extra: 'Hello' } } }, undefined, { fields: { fields: { extra: { path: 'nodes.sort.structured.count' } } } }])
    expect(words(at(at('input--field-fields--field-extra').getAttribute('aria-labelledby')!.split(' ')[0]!))).toBe('extra any value')
    expect(duplicateIds(root)).toEqual([])
  })

  // Fails without: the other side kept while the field is turned, and the focus on the side that stands.
  it('keeps what each side holds when a field is turned and turned back', async () => {
    const { root, sent } = await drawn([ORDER], { order: { path: 'nodes.sort.structured.count' } })

    await turn('input--field-order', 'fixed')
    await type(control(root, 'order Whole number, required'), '12')
    at('input--field-order--side-fixed').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }))
    await settle()
    expect(document.activeElement).toBe(at('input--field-order--side-run'))
    await turn('input--field-order', 'fixed')

    expect(sent).toEqual([undefined, { order: { value: 12 } }, { order: { path: 'nodes.sort.structured.count' } }, { order: { value: 12 } }])
    expect(control(root, 'order Whole number, required').value).toBe('12')
  })

  // Fails without: only the side that stands in the order of Tab.
  it('puts one radio of a switch in the order of Tab', async () => {
    await drawn([ORDER])

    expect([at('input--field-order--side-fixed').tabIndex, at('input--field-order--side-run').tabIndex]).toEqual([0, -1])
  })

  // Fails without: a list of values that knows the field it is for.
  it('chooses no value of another type', async () => {
    const { sent } = await drawn([ORDER])

    await turn('input--field-order', 'run')
    await pick('input--field-order', 'text')

    expect(sent).toEqual([])
  })

  // Fails without: the setting left out once its last entry is taken out, and the field asked for again.
  it('asks again for a required field whose chosen value is removed', async () => {
    const { root, sent } = await drawn([ORDER], { order: { path: 'nodes.sort.structured.count' } })
    expect(words(root)).not.toContain('order is required')

    await press(root, 'Remove sort › structured › count')

    expect(sent).toEqual([undefined])
    expect(describing(root, at('input--field-order'))).toContain('order is required')
  })

  // Fails without: the sentence left out where the list is said to be required, and kept where it is stored as an empty one.
  it('says of a required list with no entry only that it is required', async () => {
    const items = inputField('items', { type: 'group', list: true, required: true, fields: [inputField('title')] })
    const none = 'No item. The run is given none.'

    const { root } = await drawn([items])
    expect(words(root)).toContain('items is required')
    expect(words(root)).not.toContain(none)

    const empty = await drawn([items], { items: { value: [] } })
    expect(words(empty.root)).not.toContain('items is required')
    expect(words(empty.root)).toContain(none)
  })

  // Fails without: the sentence under a text, under a control and at the top of a group, each tied to what it is of.
  it('says of a required field with no entry that it is required', async () => {
    const { root } = await drawn([ORDER, inputField('subject', { required: true }), NOTICE])

    expect(describing(root, at('input--field-order'))).toContain('order is required')
    expect(describing(root, editorOf('input--field-subject'))).toContain('subject is required')
    expect(describing(root, at('input--field-notice--row'))).toContain('notice is required')
    expect(words(root)).not.toContain('title is required')
  })

  // Fails without: a group's own required fields asked for once it gives something, and not on its other side.
  it('asks for the required fields of a group that is half filled, on the side they stand', async () => {
    const { root } = await drawn([NOTICE])

    await writeText('input--field-notice--field-city', 'Vilnius')
    expect(words(root)).toContain('title is required')
    expect(words(root)).not.toContain('notice is required')

    await turn('input--field-notice', 'run')
    expect(describing(root, at('input--field-notice'))).toContain('notice is required')
    expect(words(root)).not.toContain('title is required')
  })

  // Fails without: nothing sent and nothing asked for again while a number is on its way.
  it('sends nothing while a text is no number yet', async () => {
    const { root, sent } = await drawn([inputField('price', { type: 'number', required: true })], { price: { value: 48 } })
    const box = control(root, 'price Number, required')

    await type(box, '48.')
    expect(words(root)).not.toContain('price is required')
    await type(box, '48.5')

    expect(sent).toEqual([{ price: { value: 48.5 } }])
  })

  // Fails without: the server's sentence of a source that is gone, under the choice that reads it.
  it('says under a chosen value that its source is gone', async () => {
    const { root } = await drawn([ORDER], { order: { path: 'nodes.old.count' } }, ['reads nodes.old.count, and the graph has no node old'])

    expect(describing(root, at('input--field-order'))).toContain('order reads old › count, and the graph has no node old')
  })

  // Fails without: the one field of a flow that names none, with its note in the place of the help.
  it('draws one text for a flow that names no field', async () => {
    const { root, sent } = await drawn(takes(null))

    await writeText('input--field-text', 'Hello')

    expect(sent).toEqual([{ text: 'Hello' }])
    expect(words(at('input-help'))).toBe('Customer note names no field, so the called run is given a text.')
    expect(sides(root)).toEqual([])
  })

  // Fails without: fields the form cannot read told apart from none, with no text drawn in their place and nothing said of the entries.
  it('says so where it cannot show the fields the version names', async () => {
    const { root } = await drawn(takes(null, { fields: [{ name: 'due', type: 'date' }] }), { due: 'today' })

    expect(words(at('input-help'))).toBe('This form cannot show the fields version 5 of Customer note names.')
    expect(root.querySelector('[role="textbox"]')).toBeNull()
    expect(words(root)).toContain('due today')
    expect(words(root)).not.toContain('does not take it')
  })

  // Fails without: the entry under a name the version does not have, its sentence, and a button that takes it alone out.
  it('shows an entry the version does not take, and removes it', async () => {
    const { root, sent } = await drawn([NOTE], { note: 'Hello', urgent: { value: true } })
    expect(words(root)).toContain('urgent trueVersion 5 of Customer note does not take it.')

    await press(root, 'Remove urgent')

    expect(sent).toEqual([{ note: 'Hello' }])
    expect(document.activeElement).toBe(at('input-label'))
  })

  // Fails without: an empty text stored drawn as a name with nothing under it.
  it('shows an empty text the version does not take as two quotes', async () => {
    const { root } = await drawn([NOTE], { old: '' })

    expect(words(root)).toContain('old ""')
  })

  // Fails without: an entry of a group that none of its fields has, kept by an edit beside it and removed by its button.
  it('shows and removes an entry a group does not take', async () => {
    const { root, sent } = await drawn([NOTICE], { notice: { fields: { title: 'Roof', old: 'x' } } })

    await writeText('input--field-notice--field-title', 'Wall')
    await press(root, 'Remove old')

    expect(sent).toEqual([{ notice: { fields: { title: 'Wall', old: 'x' } } }, { notice: { fields: { title: 'Wall' } } }])
  })

  // Fails without: an `input` stored as null drawn as one with no entries, as the server reads it.
  it('draws the fields of an input stored as null', async () => {
    const { root, sent } = await drawn([NOTE], null)
    expect(words(root)).not.toContain('This field cannot show the value as it is stored.')

    await writeText('input--field-note', 'Hello')

    expect(sent).toEqual([{ note: 'Hello' }])
  })

  // Fails without: a value its control cannot hold shown as stored, and written over by the button alone.
  it('shows a value the control cannot hold as it is stored, and starts it again', async () => {
    const { root, sent } = await drawn([ORDER, NOTE], { order: { value: 'seven' } })
    expect(words(at('input--field-order'))).toContain('This field cannot show the value as it is stored.')

    await writeText('input--field-note', 'Hello')
    await press(root, 'Start again')

    expect(sent).toEqual([{ order: { value: 'seven' }, note: 'Hello' }, { note: 'Hello' }])
    expect(at('input--field-order--row').contains(document.activeElement)).toBe(true)
  })

  // Fails without: a setting that is no map of names shown as stored in the place of the whole section.
  it('shows an input that is no map as it is stored, and starts it again', async () => {
    const { root, sent } = await drawn([NOTE], 'free text')
    expect(root.querySelector('[role="textbox"]')).toBeNull()

    await press(root, 'Start again')

    expect(sent).toEqual([undefined])
    expect(editorOf('input--field-note')).not.toBeNull()
  })

  // Fails without: PHP's empty list read as an empty map.
  it('reads an empty list as no entry', async () => {
    const { root } = await drawn([NOTE], [])

    expect(editorOf('input--field-note')).not.toBeNull()
    expect(buttons(root, 'Start again')).toEqual([])
  })

  // Fails without: the entries kept when the call is of another flow, each read by that flow's field of its name.
  it('keeps the entries when another flow is chosen', async () => {
    const { root, sent, held } = await drawn([ORDER, NOTE], { order: { value: 7 }, note: 'Hello' })

    held.call = undefined
    await settle()
    expect(words(root)).toBe('')

    held.call = callOf(takes([inputField('order')]), { slug: 'refund', name: 'Refund' })
    await settleTimers(2)

    expect(words(at('input--field-order'))).toContain('This field cannot show the value as it is stored.')
    expect(words(root)).toContain('note HelloVersion 5 of Refund does not take it.')
    expect(sent).toEqual([])
  })

  // Fails without: what is held kept while the check is on its way, the side that does not stand among it.
  it('holds both sides while the call is not known', async () => {
    const { root, held } = await drawn([ORDER], { order: { value: 7 } })
    await turn('input--field-order', 'run')

    held.call = undefined
    await settle()
    held.call = callOf(takes([ORDER]))
    await settleTimers(2)
    await turn('input--field-order', 'fixed')

    expect(control(root, 'order Whole number, required').value).toBe('7')
  })

  // Fails without: a row held only while it says what is stored, so an entry removed under another flow stands again and is written back.
  it('draws nothing of an entry removed while another flow was chosen', async () => {
    const { root, sent, held } = await drawn([inputField('count', { type: 'integer' }), NOTE], { note: 'Hello' })
    held.call = callOf(EVENT, { slug: 'refund', name: 'Refund' })
    await settleTimers(2)
    await press(root, 'Remove note')

    held.call = callOf(takes([inputField('count', { type: 'integer' }), NOTE]))
    await settleTimers(2)
    expect(words(editorOf('input--field-note'))).toBe('')

    await type(control(root, 'count Whole number'), '7')
    expect(sent).toEqual([undefined, { count: { value: 7 } }])
  })

  // Fails without: an answer that says the same held as the one before, so no text loses its cursor and nothing is read again.
  it('draws and reads nothing anew for an answer that says the same', async () => {
    get.mockResolvedValue({ fields: [{ name: 'note', type: 'string', list: false }] })
    const { sent, held } = await drawn(EVENT)
    const box = editorOf('input--field-fields--field-note')
    expect(box).not.toBeNull()

    held.call = callOf({ ...EVENT })
    await settleTimers(2)

    expect(editorOf('input--field-fields--field-note')).toBe(box)
    expect(get).toHaveBeenCalledTimes(1)
    expect(sent).toEqual([])
  })

  // Fails without: the event's name shown and not asked, and its fields read from the called flow's newest kept start.
  it("draws the fields of an event from the called flow's newest kept start", async () => {
    get.mockResolvedValue({ fields: [{ name: 'note', type: 'string', list: false }] })
    const { root } = await drawn(EVENT)

    expect(get).toHaveBeenCalledWith('flows/customer-note/event-fields/order-paid')
    expect(words(root)).toContain('event Text, always order-paidRead from the newest start this flow has kept.')
    expect(boxes(root)).toEqual([])
    expect(editorOf('input--field-fields--field-note')).not.toBeNull()
  })

  // Fails without: an entry said not to be taken by a version whose fields are only inferred from the newest start kept.
  it('says of no entry that it is not taken where the fields come from the newest start kept', async () => {
    get.mockResolvedValue({ fields: [{ name: 'note', type: 'string', list: false }] })
    const { root } = await drawn(EVENT, { fields: { fields: { note: 'a', gone: 'x' } }, other: 'y' })

    expect([buttons(root, 'Remove other').length, buttons(root, 'Remove gone').length]).toEqual([1, 1])
    expect(words(root)).not.toContain('does not take it')
  })

  // Fails without: no fault said of a stored entry while the names of the event's fields are being read.
  it('says nothing of the entries while the fields of an event are read', async () => {
    get.mockReturnValue(new Promise(() => {}))
    const { root } = await drawn(EVENT, { note: 'Hello' })

    expect(words(root)).toContain('Text, always order-paid')
    expect(words(root)).not.toContain('Hello')
  })

  // Fails without: the sentence in the place of the form, and the entries still shown, with nothing said of what takes them.
  it.each([
    ['nothing names the fields of the event', () => get.mockResolvedValue({ fields: [] }), 'Nothing says which fields the event order-paid holds'],
    ['they cannot be read', () => get.mockRejectedValue(new ApiError(500, 'x')), 'The fields of the event order-paid could not be read'],
  ])('says so where %s, and shows the entries', async (_, answer, sentence) => {
    answer()
    const { root, sent } = await drawn(EVENT, { note: 'Hello' })

    expect(words(root)).toContain(sentence)
    expect(words(root)).not.toContain('does not take it')
    button(root, 'Remove note').click()
    await nextTick()
    expect(sent).toEqual([undefined])
  })

  // Fails without: a choice among named texts written as a fixed value.
  it('writes a choice as a fixed value', async () => {
    const { root, sent } = await drawn([inputField('tone', { values: ['warm', 'plain'] })])

    const select = root.querySelector('select')!
    await choose(select, [...select.options].find((one) => words(one) === 'plain')!.value)

    expect(sent).toEqual([{ tone: { value: 'plain' } }])
  })
})

describe('a text the section Input cannot send', () => {
  /** The node's form as the canvas draws it: `map` holds the texts by their boxes' keys, an edit becomes the node's setting, and another `epoch` draws the form anew. */
  async function formed(given: InputField[] | InputTakes, input: unknown, texts: [string, string][] = []) {
    const map = ref<Unsent>(new Map(texts))
    const held = reactive<{ input: unknown; call: NodeCall | undefined; epoch: number }>({ input, call: callOf(Array.isArray(given) ? takes(given) : given), epoch: 0 })
    const invalid: boolean[] = []
    const node = computed(() => ({ ...NODE, config: held.input === undefined ? {} : { input: held.input } }))
    const { root } = mount({
      render: () =>
        nodeForm(node.value, map.value, {
          graph: GRAPH,
          key: held.epoch,
          form: [INPUT],
          registry: { nodes: [{ type: 'subflow', form: [INPUT] }] },
          call: held.call,
          onChange: (config: Record<string, unknown>) => (held.input = config.input),
          onInvalid: (_: string, bad: boolean) => invalid.push(bad),
        }),
    })
    await settleTimers(2)

    return { root, map, held, invalid }
  }

  // Fails without: the fields of the called version asked for as such a text is named, or a field called gone that a kept start alone leaves out.
  it.each<[string, InputField[] | InputTakes, string, string]>([
    ['says that the version no longer has the field', [ORDER], 'total', 'This node no longer has the field "Input › total". You had typed:12xRemove'],
    ['says that no box shows it where only a kept start names the fields', EVENT, 'fields--field-total', 'The field "Input › fields › total" does not show this text now. You had typed:12xRemove'],
  ])('is listed where it has no box, and %s', async (_, given, path, sentence) => {
    get.mockResolvedValue({ fields: [{ name: 'note', type: 'string', list: false }] })
    const { root } = await formed(given, undefined, [[`call input--field-${path}`, '12x']])

    expect(root.textContent).toContain(sentence)
  })

  const LOTS = inputField('lots', { type: 'group', list: true, fields: [inputField('name'), inputField('count', { type: 'number' })] })
  const SIZES = inputField('sizes', { type: 'integer', list: true })
  const PRICED = inputField('notice', { type: 'group', fields: [inputField('title'), inputField('price', { type: 'number' })] })
  const order = (root: HTMLElement): HTMLInputElement => control(root, 'order Whole number, required')

  // Fails without: the text held under its box's key with the fault said, taken back into its box as the form is drawn anew, and let go once it reads as a number.
  it('stands in its box again and holds the save until it is a number', async () => {
    const { root, map, held, invalid } = await formed([ORDER], { order: { value: 7 } })

    await type(order(root), '12x')
    held.epoch++
    await settleTimers(2)

    expect(order(root).value).toBe('12x')
    expect(describing(root, order(root))).toContain('This is not a whole number.')
    expect([[...map.value], held.input, invalid.at(-1)]).toEqual([[['call input--field-order', '12x']], { order: { value: 7 } }, true])

    await type(order(root), '12')
    expect([[...map.value], held.input, invalid.at(-1)]).toEqual([[], { order: { value: 12 } }, false])
  })

  // Fails without: a required field said to be not given while the text typed in it is what cannot be read.
  it('is not said to be missing where its field is required', async () => {
    const { root } = await formed([ORDER], undefined, [['call input--field-order', '12x']])

    expect(words(root)).not.toContain('order is required')
  })

  // Fails without: the fault and the key passed on by the rows of a group.
  it('stands in its box again inside a group', async () => {
    const { root, map, held, invalid } = await formed([PRICED], { notice: { fields: { price: { value: 4 } } } })

    await type(control(root, 'price Number'), '4,5,')
    held.epoch++
    await settleTimers(2)

    expect(control(root, 'price Number').value).toBe('4,5,')
    expect([[...map.value], held.input, invalid.at(-1)]).toEqual([[['call input--field-notice--field-price', '4,5,']], { notice: { fields: { price: { value: 4 } } } }, true])
  })

  // Fails without: a list kept whole under its own key as rows of an item, a blank item in its place, and no key for a box inside an item.
  it.each<[string, InputField, unknown, (root: HTMLElement) => Promise<void>, unknown[], string]>([
    ['values', SIZES, [1, 2], (root) => type(boxes(root)[1]!, '2x'), ['1', '2x'], 'This is not a whole number.'],
    ['true or false', inputField('flags', { type: 'boolean', list: true }), [true, false], (root) => type(boxes(root)[1]!, 'maybe'), ['true', 'maybe'], 'flags must be a list of true or false'],
    [
      'groups',
      LOTS,
      [{ name: 'Ink', count: 3 }],
      async (root) => {
        await press(root, 'Add an item to lots')
        await press(root, 'Add an item to lots')
        await type(document.getElementById(`${root.querySelector('[id$="--field-lots--row"]')!.id.replace('--row', '')}.2.count`) as HTMLInputElement, '12x')
      },
      [{ name: 'Ink', count: 3 }, {}, { count: '12x' }],
      'This is not a number.',
    ],
  ])('keeps a list of %s whole while one of it cannot be read, and what is stored stays', async (_, field, stored, spoil, items, sentence) => {
    const { root, map, held, invalid } = await formed([field], { [field.name]: { value: stored } })
    await spoil(root)
    const shown = boxes(root).map((box) => box.value)

    held.epoch++
    await settleTimers(2)

    expect(boxes(root).map((box) => box.value)).toEqual(shown)
    expect(words(root).split(sentence)).toHaveLength(2)
    expect([...map.value].map(([key, text]) => [key, JSON.parse(text)])).toEqual([[`call input--field-${field.name}`, items.map((item) => ({ item }))]])
    expect([held.input, invalid.at(-1)]).toEqual([{ [field.name]: { value: stored } }, true])
  })

  // Fails without: the text let go of as its field is turned to the run, and held again as the box comes back with it.
  it('is let go of on the run side, and holds the save again on the fixed one', async () => {
    const { root, map, held, invalid } = await formed([ORDER], { order: { value: 7 } }, [['call input--field-order', '12x']])
    const id = order(root).id

    await turn(id, 'run')
    expect([map.value.size, held.input, invalid.at(-1)]).toEqual([0, undefined, false])

    await pick(id, 'count')
    expect(held.input).toEqual({ order: { path: 'nodes.sort.structured.count' } })

    await turn(id, 'fixed')
    expect(order(root).value).toBe('12x')
    expect([[...map.value], held.input, invalid.at(-1)]).toEqual([[['call input--field-order', '12x']], undefined, true])
  })

  // Fails without: the text carried to the box of its field as the called version has it by now, or listed where that box does not take it.
  it.each<[string, InputField[], boolean]>([
    ['has the same field', [NOTE, ORDER], true],
    ['asks for the field no more', [inputField('order', { type: 'integer' })], true],
    ['has the field as another number', [inputField('order', { type: 'number', required: true })], true],
    ['has the field as a list', [inputField('order', { type: 'integer', list: true })], false],
    ['no longer has the field', [NOTE], false],
  ])('is kept where the version called by now %s', async (_, next, inBox) => {
    const { root, map, held, invalid } = await formed([ORDER], { order: { value: 7 } })
    await type(order(root), '12x')

    held.call = callOf(takes(next))
    await settleTimers(2)

    expect(boxes(root).some((box) => box.value === '12x')).toBe(inBox)
    expect(words(root).includes('Kept text without a field')).toBe(!inBox)
    expect([[...map.value], held.input, invalid.at(-1)]).toEqual([[['call input--field-order', '12x']], { order: { value: 7 } }, inBox])
  })

  // Fails without: the text a person removes while no version is known given back by the row that held it, alone and in a group.
  it('stays removed once the version is known again', async () => {
    const { root, map, held } = await formed([ORDER, PRICED], { order: { value: 7 } })
    await type(order(root), '12x')
    await type(control(root, 'price Number'), '4x')

    held.call = undefined
    await settleTimers(2)
    await press(root, 'Remove the text typed for "Input › order"')
    await press(root, 'Remove the text typed for "Input › notice › price"')
    held.call = callOf(takes([ORDER, PRICED]))
    await settleTimers(2)

    expect([order(root).value, control(root, 'price Number').value, map.value.size]).toEqual(['7', '', 0])
  })

  // Fails without: a kept text its field takes by now sent as it is drawn.
  it('is sent where its field takes it by now', async () => {
    const { map, held, invalid } = await formed([inputField('price', { type: 'number' })], { price: { value: 1 } }, [['call input--field-price', '1,5']])

    expect([map.value.size, held.input, invalid.at(-1) ?? false]).toEqual([0, { price: { value: 1.5 } }, false])
  })

  // Fails without: a text kept for a field of another shape put into the control, where it stands for something nobody typed.
  it.each<[string, InputField, string]>([
    ['a list in a number', ORDER, '[{"item":"12x"}]'],
    ['a number in a list', SIZES, '12x'],
    ['values in a list of groups', LOTS, '[{"item":"12x"}]'],
    ['groups in a list of values', SIZES, '[{"item":{"count":"12x"}}]'],
    ['items with a field the group has no more', LOTS, '[{"item":{"weight":"12x"}}]'],
  ])('is listed with "Remove" where it is %s', async (_, field, text) => {
    const { root, map, invalid } = await formed([field], undefined, [[`call input--field-${field.name}`, text]])

    expect([boxes(root).every((box) => box.value === ''), map.value.size, invalid]).toEqual([true, 1, []])

    await press(root, `Remove the text typed for "Input › ${field.name}"`)
    expect(map.value.size).toBe(0)
  })
})

describe('the section Input of a sub-flow node that calls a flow a mail starts', () => {
  // Fails without: the key of the mailbox named beside its sentence, which for a mail is no word of its kind.
  it('names the mailbox a called flow is always given', async () => {
    const { root } = await drawn(takes(null, { trigger: 'trigger.mail', source: 'support', named: MAIL_FIELDS }))

    expect(words(root)).toContain('mailbox Text, always support')
  })
})
