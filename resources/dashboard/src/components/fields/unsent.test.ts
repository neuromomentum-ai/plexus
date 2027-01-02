import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, reactive, ref, shallowRef, type Component, type Ref } from 'vue'
import { inputFrom, stateFrom } from '../../runInputForm'
import { button, choose, control, mountsApps, press, settle, type, typeNoNumber } from '../../testing'
import type { Field } from '../../types'
import { portedNode } from '../../graph/testing'
import { nodeForm } from '../testing'
import AddressRows from '../AddressRows.vue'
import InputForm from '../InputForm.vue'
import ClassesField from './ClassesField.vue'
import ComparedRows from './ComparedRows.vue'
import ComparedValue from './ComparedValue.vue'
import CasesField from './CasesField.vue'
import ConditionsField from './ConditionsField.vue'
import DataField from './DataField.vue'
import DurationField from './DurationField.vue'
import FieldsField from './FieldsField.vue'
import JsonField from './JsonField.vue'
import NumberField from './NumberField.vue'
import OptionRows from './OptionRows.vue'
import RowsField from './RowsField.vue'
import SchemaField from './SchemaField.vue'
import { inputField } from './testing'
import { heldFrom, heldText, moveNode, provideUnsent, renamedTexts, type Unsent } from './unsent'

const { mount, unmount } = mountsApps()

/** Mounts what `draw` draws as a form that holds its boxes' texts in `map`. */
function form(map: Ref<Unsent>, draw: () => unknown): HTMLElement {
  return mount(
    defineComponent({
      setup() {
        provideUnsent(map)

        return () => draw()
      },
    }),
  ).root
}

/** What a person sees of a form: what each control holds and every word drawn. */
const seen = (root: HTMLElement): unknown => ({
  controls: [...root.querySelectorAll<HTMLInputElement>('input, textarea, select')].map((one) => one.value),
  words: root.textContent!.replace(/\s+/g, ' '),
})

const field = (kind: string, more: Partial<Field> = {}): Field => ({ key: 'k', label: 'Label', kind, ...more }) as Field
const base = { id: 'x', describedBy: '', nodeId: 'n', help: null, changed: null }
const box = (root: ParentNode, at = 0): HTMLInputElement => root.querySelectorAll<HTMLInputElement>('input, textarea')[at]!

const typedInto = (root: ParentNode, at: number): HTMLInputElement => root.querySelectorAll<HTMLInputElement>('input[type="text"]')[at]!

interface Holder {
  component: Component
  props: Record<string, unknown>
  /** The prop the box's `update` gives the model. */
  model: 'value' | 'values' | 'rows'
  spoil: (root: HTMLElement) => Promise<void>
}

const kinds: { value: 'string' | 'number'; label: string }[] = [{ value: 'string', label: 'Text' }, { value: 'number', label: 'Number' }]

const holders: Record<string, Holder> = {
  NumberField: { component: NumberField, props: { field: field('number'), value: 1, id: 'x', describedBy: '', max: 5 }, model: 'value', spoil: (root) => type(box(root), '9') },
  JsonField: { component: JsonField, props: { field: field('json'), value: { a: 1 }, ...base }, model: 'value', spoil: (root) => type(box(root), '{"a":') },
  ComparedValue: {
    component: ComparedValue,
    props: { id: 'x', label: 'Value', value: 'a', kinds, fixed: null },
    model: 'value',
    spoil: async (root) => {
      const kind = root.querySelector<HTMLSelectElement>('select')!
      kind.value = 'number'
      kind.dispatchEvent(new Event('change'))
      await settle()
    },
  },
  DurationField: { component: DurationField, props: { field: field('duration'), value: '2 hours', id: 'x', describedBy: '' }, model: 'value', spoil: (root) => type(box(root), '1.5') },
  DataField: {
    component: DataField,
    props: { field: field('values'), value: { a: 'one' }, ...base, graph: { nodes: [], edges: [] }, problems: [] },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add a value')
      await type(root.querySelectorAll<HTMLInputElement>('input[type="text"]')[1]!, 'a')
    },
  },
  SchemaField: {
    component: SchemaField,
    props: { field: field('schema'), value: undefined, ...base },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add a field')
      root.querySelector<HTMLInputElement>('input[type="checkbox"]')!.click()
      await settle()
    },
  },
  FieldsField: {
    component: FieldsField,
    props: { field: field('fields'), value: undefined, ...base, chat: false },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add a field')
      root.querySelector<HTMLInputElement>('input[type="checkbox"]')!.click()
      await settle()
    },
  },
  ClassesField: {
    component: ClassesField,
    props: { field: field('classes'), value: undefined, id: 'x', describedBy: '', help: null, stops: [], route: null, taken: [] },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add a class')
      await type(box(root), 'Bad Name')
    },
  },
  OptionRows: {
    component: OptionRows,
    props: { rows: [], requires: [], validates: true, whose: 'check', id: 'x', taken: [] },
    model: 'rows',
    spoil: async (root) => {
      await press(root, 'Add an option')
      await choose(root.querySelector('select')!, 'Number')
    },
  },
  AddressRows: {
    component: AddressRows,
    props: { id: 'x', label: 'To', value: 'a@b.lt', readOnly: false },
    model: 'value',
    spoil: (root) => type(box(root), 'nobody'),
  },
  ComparedRows: {
    component: ComparedRows,
    props: { id: 'x', label: 'Value', values: ['a'], kinds, fixed: null },
    model: 'values',
    spoil: async (root) => {
      await press(root, 'Add a value')
      await choose([...root.querySelectorAll<HTMLSelectElement>('select')].at(-1)!, 'number')
    },
  },
  RowsField: {
    component: RowsField,
    props: { field: field('rows', { fields: [field('duration', { key: 'd', label: 'Wait' })] }), value: undefined, id: 'x', describedBy: '', context: { registry: null, knowledge: [], skills: [], graph: { nodes: [] } } },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add an item')
      await type(box(root), '1.5')
    },
  },
  CasesField: {
    component: CasesField,
    props: { field: field('cases'), value: undefined, ...base, graph: { nodes: [], edges: [] }, problems: [] },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add a case')
      await type(box(root), 'yes')
    },
  },
  ConditionsField: {
    component: ConditionsField,
    props: { field: field('conditions'), value: undefined, ...base, trigger: 'trigger.event', on: [], source: null, problems: [] },
    model: 'value',
    spoil: async (root) => {
      await press(root, 'Add a condition')
      await type(box(root), 'total')
    },
  },
}

describe('a box hands the page what it cannot send', () => {
  for (const [name, holder] of Object.entries(holders)) {
    // Fails without: the box calling hold, or starting from what was held, so its text is gone with the form.
    it(`${name} shows its text again in a form drawn anew, with its sentence and said invalid`, async () => {
      const map = ref<Unsent>(new Map())
      const model = reactive({ ...holder.props })
      const said: boolean[] = []
      const draw = () => h(holder.component, { ...model, onUpdate: (next: unknown) => ((model as Record<string, unknown>)[holder.model] = next), onInvalid: (invalid: boolean) => said.push(invalid) })

      let root = form(map, draw)
      await holder.spoil(root)
      const before = seen(root)
      expect(said.at(-1)).toBe(true)
      unmount()

      said.length = 0
      root = form(map, draw)
      await settle()
      expect(seen(root)).toEqual(before)
      expect(said.at(-1)).toBe(true)
    })
  }

  // Fails without: an entry left in the map once the text can be sent, or once the box reads the model again.
  it('takes the entry away when the text can be sent, and when the model is read again', async () => {
    const map = ref<Unsent>(new Map())
    const model = reactive({ value: 1 as unknown })
    const root = form(map, () => h(NumberField, { field: field('number'), value: model.value, id: 'x', describedBy: '', max: 5 }))

    await type(box(root), '9')
    expect([...map.value]).toEqual([['x', '9']])
    await type(box(root), '3')
    expect(map.value.size).toBe(0)
    await type(box(root), '9')
    model.value = 2
    await settle()
    expect(map.value.size).toBe(0)
  })

  // Fails without: a box taken away inside a form that stays keeping its entry, so a save waits for a box nobody sees.
  it('takes the entry of a box taken away inside a form that stays', async () => {
    const map = ref<Unsent>(new Map())
    const drawn = ref(true)
    const root = form(map, () => (drawn.value ? h(NumberField, { field: field('number'), value: 1, id: 'x', describedBy: '', max: 5 }) : h('p')))

    await type(box(root), '9')
    drawn.value = false
    await nextTick()
    expect(map.value.size).toBe(0)
  })

  // Fails without: a box of the former form writing to, or removing from, the map the page put in its place.
  it('leaves a map put in its place alone', async () => {
    const map = shallowRef<Unsent>(reactive(new Map()))
    const drawn = ref(true)
    const root = form(map, () => (drawn.value ? h(NumberField, { field: field('number'), value: 1, id: 'x', describedBy: '', max: 5 }) : h('p')))

    await type(box(root), '9')
    map.value = reactive(new Map([['x', 'from elsewhere']]))
    await type(box(root), '8')
    await type(box(root), '3')
    drawn.value = false
    await nextTick()
    expect([...map.value]).toEqual([['x', 'from elsewhere']])
  })

  // Fails without: two boxes that change places in one tick removing each other's entry.
  it('has each entry follow its box as two boxes change places, both ways', async () => {
    const map = ref<Unsent>(new Map())
    const order = ref(['a', 'b'])
    const root = form(map, () => order.value.map((name, at) => h(NumberField, { key: name, field: field('number'), value: 1, id: `row-${at}`, describedBy: '', max: 5 })))

    await type(box(root, 0), '7')
    await type(box(root, 1), '9')
    order.value = ['b', 'a']
    await settle()
    expect(Object.fromEntries(map.value)).toEqual({ 'row-0': '9', 'row-1': '7' })
    order.value = ['a', 'b']
    await settle()
    expect(Object.fromEntries(map.value)).toEqual({ 'row-0': '7', 'row-1': '9' })
  })

  // Fails without: a row's box keyed by the row's counter, which starts at 0 again in a form drawn anew.
  it('keys a number in a row by its place, also after a row above it is removed', async () => {
    const map = ref<Unsent>(new Map())
    const model = reactive({ value: [{ n: 1 }, { n: 2 }, { n: 3 }] as unknown })
    const rows = field('rows', { fields: [field('number', { key: 'n', label: 'N' })] })
    const context = { registry: null, knowledge: [], skills: [], graph: { nodes: [] } }
    const draw = () => h(RowsField, { field: rows, value: model.value, id: 'x', describedBy: '', context, onUpdate: (next: unknown) => (model.value = next) })

    let root = form(map, draw)
    await typeNoNumber(box(root, 2))
    button(root, 'Remove item 1 of Label').click()
    await settle()
    expect([...map.value.keys()]).toContain('x--row-1--field-n')
    unmount()

    root = form(map, draw)
    await settle()
    expect(box(root, 0).getAttribute('aria-invalid')).toBeNull()
    expect(box(root, 1).getAttribute('aria-invalid')).toBe('true')
    expect(root.textContent).toContain('This is not a number.')
  })

  // Fails without: the rows' ids read once, so a holder that is given another id lets a row's counter into the key.
  it('keys a box in a row by its place also after the holder of the row is given another id', async () => {
    const map = ref<Unsent>(new Map())
    const id = ref('x')
    const rows = field('rows', { fields: [field('number', { key: 'n', label: 'N' })] })
    const context = { registry: null, knowledge: [], skills: [], graph: { nodes: [] } }
    const model = reactive({ value: [{ n: 1 }, { n: 2 }] as unknown })
    const root = form(map, () => h(RowsField, { field: rows, value: model.value, id: id.value, describedBy: '', context, onUpdate: (next: unknown) => (model.value = next) }))

    button(root, 'Remove item 1 of Label').click()
    await settle()
    id.value = 'y'
    await settle()
    await typeNoNumber(box(root, 0))
    expect([...map.value.keys()].sort()).toEqual(['y', 'y--row-0--field-n'])
  })

  // Fails without: a box nobody typed in holding an entry, so a node that was only looked at keeps a save off.
  it('holds nothing for a box at fault that nobody typed or chose in', async () => {
    const map = ref<Unsent>(new Map())

    form(map, () => [
      h(DurationField, { field: field('duration', { required: true }), value: undefined, id: 'wait', describedBy: '' }),
      h(ComparedValue, { id: 'compared', label: 'Value', value: undefined, kinds, fixed: null }),
    ])
    await settle()
    expect([...map.value]).toEqual([])
  })

  // Fails without: the node form holding its boxes by its own ids, so a node chosen again shows the stored setting.
  it('shows a node its text again after another node was chosen', async () => {
    const map = ref<Unsent>(new Map())
    const chosen = ref('a')
    const invalid: [string, boolean][] = []
    const node = (id: string) => ({ ...portedNode(id, 't', []), config: { extra: { a: 1 } } })
    const { root } = mount({ render: () => nodeForm(node(chosen.value), map.value, { form: [field('json', { key: 'extra' })], onInvalid: (key: string, bad: boolean) => invalid.push([key, bad]) }) })

    await type(box(root), '{"a":')
    expect([...map.value.keys()]).toEqual(['a extra'])
    chosen.value = 'b'
    await settle()
    expect(box(root).value).not.toBe('{"a":')
    invalid.length = 0
    chosen.value = 'a'
    await settle()
    expect(box(root).value).toBe('{"a":')
    expect(invalid).toEqual([['extra', true]])
  })

  // Fails without: a guard's option held by its place; the text would be shown in another option once the guard describes one before it.
  it('holds the text of a guard\'s option by its key', async () => {
    const map = ref<Unsent>(new Map())
    const describes = ref(['most'])
    const registry = () => ({ nodes: [], guards: ['limit'], guard_details: [{ name: 'limit', requires: [], validates: false, fields: describes.value.map((key) => field('number', { key, label: key })) }] })
    const draw = () => nodeForm({ ...portedNode('a', 'guard', []), config: { use: 'limit' } }, map.value, { form: [field('toggle', { key: 'on' })], registry: registry() })

    let { root } = mount({ render: draw })
    const numbers = () => [...root.querySelectorAll<HTMLInputElement>('input[type="number"]')]
    await typeNoNumber(numbers()[0]!)
    expect([...map.value.keys()]).toEqual(['a most'])
    unmount()

    describes.value = ['least', 'most']
    root = mount({ render: draw }).root
    await settle()
    expect(numbers().map((one) => one.getAttribute('aria-invalid'))).toEqual([null, 'true'])
  })

  // Fails without: a named setting of the model held by its place; the text would be shown in another setting once one is named before it.
  it('holds the text of a setting of the model by its key', async () => {
    const map = ref<Unsent>(new Map())
    const names = ref(['top_k'])
    const registry = () => ({ nodes: [], models: ['m'], model_settings: names.value.map((key) => ({ key, label: key, kind: 'number', path: [key], models: ['m'], max: 5 })) })
    const draw = () => nodeForm({ ...portedNode('a', 'agent', []), config: { model: 'm' } }, map.value, { form: [field('choice', { key: 'model', options: 'models' })], registry: registry() })

    let { root } = mount({ render: draw })
    const numbers = () => [...root.querySelectorAll<HTMLInputElement>('input[type="number"]')]
    await type(numbers()[0]!, '9')
    unmount()

    names.value = ['seed', 'top_k']
    root = mount({ render: draw }).root
    await settle()
    expect(numbers().map((one) => one.value)).toEqual(['', '9'])
  })

  // Fails without: a box written for a moment under the key of a setting drawn before it as another model is chosen, over the text kept for that setting.
  it('leaves the text of a setting that is not drawn as it is, until a model with that setting is chosen', async () => {
    const map = ref<Unsent>(new Map([['a model-settings--setting-seed', '12'], ['a model-settings--setting-top_k', '9']]))
    const node = reactive({ ...portedNode('a', 'agent', []), config: { model: 'm' } as Record<string, unknown> })
    const setting = (key: string, models: string[]) => ({ key, label: key, kind: 'number', path: [key], models, max: 5 })
    const more = { form: [field('choice', { key: 'model', options: 'models' })], registry: { nodes: [], models: ['m', 'n'], model_settings: [setting('seed', ['n']), setting('top_k', ['m', 'n'])] }, onChange: (config: Record<string, unknown>) => (node.config = config) }
    const { root } = mount({ render: () => nodeForm(node, map.value, more) })
    await settle()
    expect(root.textContent).toContain('Kept text without a field')

    await choose(root.querySelector('select')!, 'n')
    await settle()
    expect([...root.querySelectorAll<HTMLInputElement>('input[type="number"]')].map((one) => one.value)).toEqual(['12', '9'])
    expect(Object.fromEntries(map.value)).toEqual({ 'a model-settings--setting-seed': '12', 'a model-settings--setting-top_k': '9' })
  })

  // Fails without: a field inside a group held by its place, so its text is shown in the field that stands there now.
  it('holds the text of a field of a group by its key', async () => {
    const map = ref<Unsent>(new Map())
    const names = ref(['most'])
    const draw = () => nodeForm({ ...portedNode('a', 't', []), config: {} }, map.value, { form: [field('group', { key: 'limits', fields: names.value.map((key) => field('number', { key, label: key })) })] })

    let { root } = mount({ render: draw })
    await typeNoNumber(box(root))
    unmount()

    names.value = ['least', 'most']
    root = mount({ render: draw }).root
    await settle()
    expect([box(root, 0), box(root, 1)].map((one) => one.getAttribute('aria-invalid'))).toEqual([null, 'true'])
  })

  // Fails without: a text whose field the application describes no more listed apart, or one with a box drawn, now or later, listed too.
  it('lists the text of a field that is gone until the field is drawn again', async () => {
    const map = ref<Unsent>(new Map([['a most', '["0","hour"]'], ['a extra', '{"e":'], ['b extra', '{"b":']]))
    const described = ref<Field[]>([field('toggle', { key: 'other' })])
    const config = { use: 'limit' }
    const { root } = mount({ render: () => nodeForm({ ...portedNode('a', 'guard', []), config }, map.value, { form: [field('json', { key: 'extra' })], registry: { nodes: [], guards: ['limit'], guard_details: [{ name: 'limit', requires: [], validates: false, fields: described.value }] } }) })
    await settle()
    expect(root.textContent).toContain('This node no longer has the field "most". You had typed:0 hourRemove')
    expect(root.textContent).not.toContain('"extra"')
    expect(root.textContent).not.toContain('"b":')

    described.value = [field('duration', { key: 'most' })]
    await settle()
    expect(root.textContent).not.toContain('Kept text without a field')
    expect(map.value.size).toBe(3)
  })

  // Fails without: the text of a list listed too, though its rows are drawn from it, once the field of a row that held the text is gone.
  it('lists the text of a field gone from the rows of a list, and not the list drawn', async () => {
    const map = ref<Unsent>(new Map())
    const fields = ref([field('text', { key: 'name', label: 'Name' }), field('number', { key: 'price', label: 'Price' })])
    const draw = () => nodeForm({ ...portedNode('a', 't', []), config: {} }, map.value, { form: [field('rows', { key: 'steps', label: 'Steps', fields: fields.value })] })
    const first = mount({ render: draw }).root
    await press(first, 'Add an item')
    await typeNoNumber(box(first, 1))
    expect([...map.value.keys()]).toEqual(expect.arrayContaining(['a steps', 'a steps--row-0--field-price']))
    unmount()

    fields.value = fields.value.slice(0, 1)
    const { root } = mount({ render: draw })
    await settle()
    expect([...root.querySelectorAll('[aria-label^="Remove the text typed for"]')].map((one) => one.getAttribute('aria-label'))).toEqual(['Remove the text typed for "steps › item 1 › price"'])
    expect([...map.value.keys()]).toEqual(['a steps--row-0--field-price'])
  })

  // Fails without: "Remove" taking the one text alone, the focus on the button of the text that is left, and the removal said by a line that was there before it.
  it('removes one of two texts and leaves the other, with the focus on its button', async () => {
    const map = ref<Unsent>(new Map([['a first', '{"f":'], ['a second', '{"s":']]))
    const { root } = mount({ render: () => nodeForm(portedNode('a', 't', []), map.value, { form: [field('json', { key: 'extra' })] }) })
    await settle()
    const said = root.querySelector('[role="status"]')!
    expect(said.textContent).toBe('')

    root.querySelector<HTMLElement>('[aria-label=\'Remove the text typed for "first"\']')!.click()
    await settle()
    expect([...map.value]).toEqual([['a second', '{"s":']])
    expect(document.activeElement?.getAttribute('aria-label')).toBe('Remove the text typed for "second"')
    expect(said.textContent).toBe('The text typed for "first" is removed.')
  })

  // Fails without: two texts of one name with one "Remove" between them, and the removal of the second said by the sentence that already stands there.
  it('tells two texts of one name apart, and says each removal', async () => {
    const map = ref<Unsent>(new Map([['a guard-options--options', heldText([{ key: 0, name: 'most', kind: 'Number', added: true }])], ['a guard-options--options--option-0-value', '1'], ['a most', '2'], ['a wait', '3']]))
    const { root } = mount({ render: () => nodeForm(portedNode('a', 't', []), map.value, { form: [field('json', { key: 'extra' })] }) })
    await settle()
    const removals = () => [...root.querySelectorAll('[aria-label^="Remove the text typed for"]')].map((one) => one.getAttribute('aria-label')!.replace('Remove the text typed for ', ''))
    expect(removals()).toEqual(['"options"', '"most" (1 of 2)', '"most" (2 of 2)', '"wait"'])

    const said: string[] = []
    for (const name of ['"most" (1 of 2)', '"most"']) {
      root.querySelector<HTMLElement>(`[aria-label='Remove the text typed for ${name}']`)!.click()
      await settle()
      said.push(root.querySelector('[role="status"]')!.textContent!)
    }
    expect(said).toEqual(['The text typed for "most" (1 of 2) is removed.', 'The text typed for "most" is removed.'])
    expect(removals()).toEqual(['"options"', '"wait"'])
  })

  for (const kind of ['number', 'json', 'duration', 'schema', 'fields', 'cases', 'conditions', 'rows', 'classes', 'values'] as const) {
    // Fails without: the list waiting for what a box says of itself once it is drawn, so a text is said to have no field above its own box.
    it(`says of no text of a drawn ${kind} field that its field is gone`, async () => {
      const map = ref<Unsent>(new Map())
      const holder = holders[{ number: 'DurationField', json: 'JsonField', duration: 'DurationField', schema: 'SchemaField', fields: 'FieldsField', cases: 'CasesField', conditions: 'ConditionsField', rows: 'RowsField', classes: 'ClassesField', values: 'DataField' }[kind]]!
      const node = reactive({ ...portedNode('a', 't', []), config: { k: holder.props.value } as Record<string, unknown> })
      const more = { form: [{ ...(holder.props.field as Field), key: 'k', kind }], onChange: (config: Record<string, unknown>) => (node.config = config) }
      const words: string[] = []
      const draw = () => nodeForm(node, map.value, more)

      const { root } = mount({ render: draw })
      await (kind === 'number' ? typeNoNumber(box(root)) : holder.spoil(root))
      expect(map.value.size).toBeGreaterThan(0)
      unmount()

      const again = mount({ render: draw }).root
      const watching = new MutationObserver(() => words.push(again.textContent!))
      watching.observe(again, { childList: true, subtree: true })
      words.push(again.textContent!)
      await settle()
      watching.disconnect()
      expect(words.join()).not.toContain('Kept text')
    })
  }

  // Fails without: a kept number that its field takes by now shown in its box and sent; the box showed the stored one, and the text was gone.
  it('sends a kept number that its field takes by now', async () => {
    const map = ref<Unsent>(new Map([['x', '9']]))
    const sent: unknown[] = []
    const root = form(map, () => h(NumberField, { field: field('number'), value: 1, id: 'x', describedBy: '', max: 10, onUpdate: (value: unknown) => sent.push(value) }))
    await settle()

    expect(box(root).value).toBe('9')
    expect(sent).toEqual([9])
    expect(map.value.size).toBe(0)
  })

  // Fails without: a renamed node's texts left under its old id, or a removed node's left to stand for a node that is gone.
  it('gives the entries of a node to its new id, and takes away those of a removed one', () => {
    const map: Unsent = new Map([['a k', '1'], ['ab k', '2'], ['b k', '3']])

    moveNode(map, 'a', 'c')
    moveNode(map, 'b', null)
    expect(Object.fromEntries(map)).toEqual({ 'ab k': '2', 'c k': '1' })
  })

  // Fails without: a kept text following a rename as its setting does, or a value that is compared, and not read, left as it is.
  it.each<[string, Field, string, unknown, unknown]>([
    ['the data', field('values', { key: 'data' }), 'data', [{ name: 'a', text: '{{ nodes.agent.text }} and {{ nodes.agents.text }}' }], [{ name: 'a', text: '{{ nodes.writer.text }} and {{ nodes.agents.text }}' }]],
    ['the data broken by a line in a placeholder', field('values', { key: 'data' }), 'data', [{ name: 'a', text: '{{\n  nodes.agent.text }}' }], [{ name: 'a', text: '{{\n  nodes.writer.text }}' }]],
    ['an answer whose kept key is broken so', field('schema', { key: 'schema' }), 'schema', [[{ name: 'a', type: 'string' }], { title: '{{\nnodes.agent.text }}' }, false], [[{ name: 'a', type: 'string' }], { title: '{{\nnodes.writer.text }}' }, false]],
    ["a guard's options broken so", field('text'), 'guard-options--options', [{ name: 'a', value: '{{\nnodes.agent.text }}' }], [{ name: 'a', value: '{{\nnodes.writer.text }}' }]],
    ['the cases', field('cases', { key: 'cases' }), 'cases', [{ path: 'nodes.agent.text', value: '{{ nodes.agent.text }}' }], [{ path: 'nodes.writer.text', value: '{{ nodes.agent.text }}' }]],
    ['what a case compares with', field('cases', { key: 'cases' }), 'cases-0-value', ['text', '{{ nodes.agent.text }}', '', true], ['text', '{{ nodes.agent.text }}', '', true]],
    ['the values a case compares with', field('cases', { key: 'cases' }), 'cases-0-values', [{ first: '{{ nodes.agent.text }}', held: null }], [{ first: '{{ nodes.agent.text }}', held: null }]],
    ['the conditions', field('conditions', { key: 'when' }), 'when', [{ path: 'a', value: '{{ nodes.agent.text }}' }], [{ path: 'a', value: '{{ nodes.agent.text }}' }]],
    [
      'the rows',
      field('rows', { key: 'steps', fields: [field('node', { key: 'after' }), field('text', { key: 'say' })] }),
      'steps',
      [{ item: { after: 'agent', say: 'agent {{ nodes.agent.text }}' }, start: { after: 'agent' }, added: false }, { item: { after: 'other' }, added: true }],
      [{ item: { after: 'writer', say: 'agent {{ nodes.writer.text }}' }, start: { after: 'writer' }, added: false }, { item: { after: 'other' }, added: true }],
    ],
  ])('rereads %s as a node is renamed', (_, one, path, before, after) => {
    const map: Unsent = new Map([[`output ${path}`, heldText(before)]])
    const now = renamedTexts(map, 'agent', 'writer', [{ id: 'writer', type: 'agent', config: {} }, { id: 'output', type: 'output', config: {} }], (type) => (type === 'output' ? [one] : []))

    expect([...now.keys()]).toEqual([`output ${path}`])
    expect(JSON.parse(now.get(`output ${path}`)!)).toEqual(after)
  })

  // Fails without: a JSON text reread by its placeholders as it was typed, whether it parses or not, or the renamed node's own texts moved and reread at once.
  it('rereads a JSON text, also one of the renamed node, and leaves the map as it is where nothing changes', () => {
    const nodes = [{ id: 'writer', type: 'agent', config: {} }]
    const map: Unsent = new Map([['agent extra', '{"a": "{{ nodes.agent.text }}",'], ['agent others', '[ {"b": "{{nodes.agent}}"} ]']])

    expect(Object.fromEntries(renamedTexts(map, 'agent', 'writer', nodes, () => [field('json', { key: 'extra' })]))).toEqual({
      'writer extra': '{"a": "{{ nodes.writer.text }}",',
      'writer others': '[ {"b": "{{nodes.writer}}"} ]',
    })
    expect(renamedTexts(map, 'other', 'third', nodes, () => [])).toBe(map)
  })

  // Fails without: a held string read back unchecked, so a string that is no such list breaks the box.
  it('reads a held list back only when it is one', () => {
    const numbers = (held: unknown): held is number[] => Array.isArray(held) && held.every((one) => typeof one === 'number')

    expect(heldFrom(heldText([1, 2]), numbers)).toEqual([1, 2])
    expect(heldFrom('not json', numbers)).toBeNull()
    expect(heldFrom('{"a":1}', numbers)).toBeNull()
    expect(heldFrom(undefined, numbers)).toBeNull()
  })
})

/** For each box that keeps rows: what adds a row, typing and choosing nothing in it. */
const added: [string, string, Record<string, unknown>?][] = [
  ['CasesField', 'Add a case'],
  ['ConditionsField', 'Add a condition'],
  ['FieldsField', 'Add a field'],
  ['SchemaField', 'Add a field'],
  ['SchemaField', 'Add a field', { value: { type: 'object', properties: { a: { type: 'string' } } } }],
  ['ClassesField', 'Add a class'],
  ['OptionRows', 'Add an option'],
  ['AddressRows', 'Add an address'],
  ['ComparedRows', 'Add a value'],
  ['RowsField', 'Add an item', { field: field('rows', { fields: [field('duration', { key: 'd', label: 'Wait', required: true })] }) }],
]

describe('a row added and left empty', () => {
  for (const [name, add, more] of added) {
    // Fails without: the check that a row still is as a new one starts, so a node left with such a row keeps a save off.
    it(`is held by ${name} not at all, though the box is at fault`, async () => {
      const holder = holders[name]!
      const map = ref<Unsent>(new Map())
      const model = reactive({ ...holder.props, ...more })
      const said: boolean[] = []
      const root = form(map, () => h(holder.component, { ...model, onUpdate: (next: unknown) => ((model as Record<string, unknown>)[holder.model] = next), onInvalid: (invalid: boolean) => said.push(invalid) }))

      await press(root, add)
      expect(said.at(-1)).toBe(true)
      expect([...map.value]).toEqual([])
    })
  }

  // Fails without: the comparison of the rows with the value, so a name typed beside an empty row is dropped.
  it('is held with its list where something typed beside it is not in the model', async () => {
    const map = ref<Unsent>(new Map())
    const model = reactive({ value: undefined as unknown })
    const draw = () => h(SchemaField, { field: field('schema'), value: model.value, ...base, onUpdate: (next: unknown) => (model.value = next) })
    let root = form(map, draw)

    await press(root, 'Add a field')
    await press(root, 'Add a field')
    await type(typedInto(root, 0), 'first')
    const before = seen(root)
    unmount()
    root = form(map, draw)
    await settle()
    expect(seen(root)).toEqual(before)
  })

  // Fails without: the text compared with the one the box was drawn with, so the value a person emptied is shown again.
  it('is not what a stored value emptied by a person is', async () => {
    const map = ref<Unsent>(new Map())
    const model = reactive({ values: [5] as unknown })
    const draw = () => h(ComparedRows, { id: 'x', label: 'Value', values: model.values as number[], kinds, fixed: 'number', onUpdate: (next: unknown) => (model.values = next) })
    let root = form(map, draw)

    await type(box(root), '')
    unmount()
    root = form(map, draw)
    await settle()
    expect(box(root).value).toBe('')
    expect(box(root).getAttribute('aria-invalid')).toBe('true')
  })
})

const components = import.meta.glob<string>('../**/*.vue', { query: '?raw', import: 'default', eager: true })

/** Emit `invalid` for a child's box and hold no text of their own. */
const PASSES_ON = ['ArgumentsField', 'CaseFields', 'FieldOf', 'GivenField', 'GivenRows', 'GroupField', 'GuardOptions', 'JudgeModel', 'ModelSettings', 'NodeForm', 'OtherSettings', 'OutputParts', 'ShapedActions', 'StepField', 'TypedArguments']
/** Work their `invalid` out from the model, which the page holds. */
const FROM_THE_MODEL = ['CheckOptions', 'HeldRows', 'JudgeRules', 'StepRows']
/** Lists what the page's map holds, where a text is kept already. */
const FROM_THE_MAP = ['KeptTexts']

describe('every component that says invalid', () => {
  const name = (path: string): string => path.split('/').at(-1)!.replace('.vue', '')
  const says = Object.entries(components).filter(([, source]) => /invalid: \[/.test(source))
  const holds = (source: string): boolean => /useUnsent\(|useKeyedRows\(/.test(source)

  // Fails without: a new box that says invalid and keeps its text to itself, which is lost when its form goes.
  it('holds its text, passes a child on or works it out from the model', () => {
    const unsorted = says.filter(([path, source]) => !holds(source) && ![...PASSES_ON, ...FROM_THE_MODEL, ...FROM_THE_MAP].includes(name(path)))

    expect(unsorted.map(([path]) => name(path))).toEqual([])
  })

  // Fails without: a name left in a list after its component is gone or began to hold, which hides the next one.
  it('has no name in a list that no such component bears', () => {
    const passing = says.filter(([, source]) => !holds(source)).map(([path]) => name(path))

    expect([...PASSES_ON, ...FROM_THE_MODEL, ...FROM_THE_MAP].filter((one) => !passing.includes(one))).toEqual([])
  })
})

describe('the form of what a run is given', () => {
  // Fails without: the controls of "Run now", a schedule and a case left with no key: they send a text as typed, which the server refuses.
  it('keeps no text and says nothing of one', async () => {
    const fields = [inputField('order', { type: 'integer' }), inputField('sizes', { type: 'integer', list: true })]
    const map = ref<Unsent>(new Map())
    const model = ref(stateFrom(fields, { sizes: [1] }))
    const root = form(map, () => h(InputForm, { id: 'x', fields, modelValue: model.value, problems: {}, 'onUpdate:modelValue': (next: typeof model.value) => (model.value = next) }))

    await type(control(root, 'order Whole number'), '12x')
    await type(root.querySelector<HTMLInputElement>('[aria-label="sizes, value 1"]')!, '1x')

    expect(inputFrom(fields, model.value)).toEqual({ order: '12x', sizes: ['1x'] })
    expect([map.value.size, root.querySelector('[aria-invalid="true"]')]).toEqual([0, null])
  })
})
