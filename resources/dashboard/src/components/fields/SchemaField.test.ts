import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, reactive, ref, type Ref } from 'vue'
import type { Field } from '../../types'
import SchemaField from './SchemaField.vue'
import { button, buttons, choose, labelled, mountsApps, press, type } from '../../testing'
import type { Step } from './testing'
import { provideUnsent, type Unsent } from './unsent'

const OUTPUT: Field = { key: 'output', label: 'Structured answer', kind: 'schema', help: 'What the model must answer, as named fields. A condition and a text after this node can read each of them.' }

const SEEDED = { type: 'object', properties: { kind: { type: 'string', enum: ['answer', 'decline'] }, text: { type: 'string' } }, required: ['kind', 'text'] }
const KEPT = { type: 'object', additionalProperties: false, properties: { kind: { type: 'string' }, fit: { type: 'integer', minimum: 0 } }, required: ['kind'] }

const { mount, unmount } = mountsApps()

/** The field as a node's form holds it: what it emits becomes the value it is given, what it cannot send stays in `unsent`. */
async function shown(value: unknown, unsent: Ref<Unsent> = ref(new Map())): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[]; held: { value: unknown } }> {
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  const { root } = mount(
    defineComponent({
      setup() {
        provideUnsent(unsent)

        return () =>
          h(SchemaField, {
            field: OUTPUT,
            value: held.value,
            id: 'output',
            describedBy: 'output-help',
            nodeId: 'answer',
            help: OUTPUT.help!,
            changed: null,
            onUpdate: (next: unknown) => {
              sent.push(next)
              held.value = next
            },
            onInvalid: (is: boolean) => invalid.push(is),
          })
      },
    }),
  )
  await nextTick()

  return { root, sent, invalid, held }
}

const valueBoxes = (root: HTMLElement): HTMLInputElement[] => [...root.querySelectorAll<HTMLInputElement>('[role="group"][aria-label="One of"] input')]

/** Opens Paste a schema, types `schema` into its box as JSON, and presses `act`. */
async function paste(root: HTMLElement, schema: unknown, act = 'Read it into the list'): Promise<void> {
  await press(root, 'Paste a schema')
  const dialog = root.querySelector('dialog')!

  await type(dialog.querySelector('textarea')!, JSON.stringify(schema))
  await press(dialog, act)
}

/** No state of the field offers JSON to type. */
function noJson(root: HTMLElement): void {
  expect(buttons(root, 'Edit as JSON')).toEqual([])
  expect([...root.querySelectorAll('textarea')].filter((area) => !labelled(root, 'What it is').includes(area as never))).toEqual([])
}

describe('SchemaField', () => {
  // Fails without: the field sending nothing until an edit, so a node opened and saved as it is keeps its hash.
  it.each([
    ['the seeded answer', SEEDED],
    ['an answer with keys the rows do not draw', KEPT],
    ['an answer with required empty', { type: 'object', properties: { b: { type: 'string' }, a: { type: 'string' } }, required: [] }],
    ['an answer with what a field is and one with none', { type: 'object', properties: { kind: { type: 'string', description: 'Its kind.' }, text: { type: 'string' } }, required: ['kind', 'text'] }],
    ['an answer the rows cannot draw', { type: 'object', properties: { when: { anyOf: [{ type: 'string' }] } } }],
    ['no answer', undefined],
  ])('sends nothing at mount for %s', async (_name, value) => {
    const { sent, invalid } = await shown(value)

    expect(sent).toEqual([])
    expect(invalid).toEqual([])
  })

  // Fails without: an edit sent as schemaOf() writes the rows, the keys they do not draw kept.
  it('sends the answer the rows stand for once a field is edited', async () => {
    const { root, sent } = await shown(KEPT)

    await type(labelled(root, 'Name')[0]!, 'tone')

    expect(sent).toEqual([{ additionalProperties: false, type: 'object', properties: { tone: { type: 'string' }, fit: { minimum: 0, type: 'integer' } }, required: ['tone'] }])
  })

  // Fails without: what the rows do not tell apart held beside them through an edit and sent as it was stored.
  it('keeps an empty required, an empty description and a repeated value through an edit of another field', async () => {
    const stored = { type: 'object', properties: { fit: { type: 'integer', description: '', enum: [1, 1] }, tone: { type: 'string' } }, required: [] }
    const { root, sent } = await shown(stored)

    await type(labelled(root, 'Name')[1]!, 'voice')

    expect(sent).toStrictEqual([{ type: 'object', properties: { fit: { type: 'integer', description: '', enum: [1, 1] }, voice: { type: 'string' } }, required: [] }])
  })

  // Fails without: a schema read in written as any edit is, not as a stored one.
  it('writes a schema read in without the empty shapes it was pasted with', async () => {
    const { root, sent } = await shown(SEEDED)

    await paste(root, { type: 'object', properties: { fit: { type: 'integer', description: '', enum: [1, 1] } }, required: [] })

    expect(sent).toStrictEqual([{ type: 'object', properties: { fit: { type: 'integer', enum: [1] } } }])
  })

  // Fails without: the empty required of the stored answer let go for the rows of a schema read in that were left at fault.
  it('writes a schema read in, left at fault and returned to, without the empty required of the stored answer', async () => {
    const stored = { type: 'object', properties: { tone: { type: 'string' } }, required: [] }
    const unsent = ref<Unsent>(new Map())
    const left = await shown(stored, unsent)
    await paste(left.root, { type: 'object', properties: { fit: { type: 'object', properties: {} } } })
    expect(left.sent).toEqual([])
    unmount()

    const { root, sent } = await shown(stored, unsent)
    await choose(labelled<HTMLSelectElement>(root, 'Type')[0]!, 'string')

    expect(sent).toStrictEqual([{ type: 'object', properties: { fit: { type: 'string' } } }])
  })

  // Fails without: the empty required of the stored answer held with its rows that were left at fault.
  it('keeps the empty required of the stored answer through an edit left at fault and returned to', async () => {
    const stored = { type: 'object', properties: { tone: { type: 'string' } }, required: [] }
    const unsent = ref<Unsent>(new Map())
    await type(labelled((await shown(stored, unsent)).root, 'Name')[0]!, '')
    unmount()

    const { root, sent } = await shown(stored, unsent)
    await type(labelled(root, 'Name')[0]!, 'voice')

    expect(sent).toStrictEqual([{ type: 'object', properties: { voice: { type: 'string' } }, required: [] }])
  })

  // Fails without: the rows of the first level drawn with the help under the label, Add a field and the order's sentence.
  it('draws the help, the rows, Add a field and the order', async () => {
    const { root } = await shown(SEEDED)
    const help = root.querySelector('[id="output-help"]')!

    expect(help.textContent).toBe(OUTPUT.help)
    expect(root.textContent!.indexOf('Structured answer')).toBeLessThan(root.textContent!.indexOf(OUTPUT.help!))
    expect([...root.querySelectorAll('legend')].map((one) => one.textContent!.trim())).toEqual(['kind', 'text'])
    expect(button(root, 'Add a field')).toBeDefined()
    expect(root.textContent).toContain('The model is asked for the required fields in this order; the others follow by name.')
    noJson(root)
  })

  // Fails without: the line said of no answer told apart from that of an answer stored with no field.
  it.each([
    ['no answer', undefined, 'No structured answer: the model answers in text.'],
    ['an answer stored with no field', { type: 'object', properties: [] }, 'No field yet.'],
  ])('says of %s what it is', async (_name, value, line) => {
    const { root } = await shown(value)

    expect(root.textContent).toContain(line)
    expect(root.textContent).not.toContain('The model is asked for')
  })

  // Fails without: a stored answer the rows cannot draw shown as stored with its reason, never sent, never as JSON.
  it('shows an answer the rows cannot draw as stored, with its reason', async () => {
    const { root, sent } = await shown({ type: 'object', properties: { when: { anyOf: [{ type: 'string' }, { type: 'null' }] } } })

    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored. The property when holds anyOf.')
    expect(root.querySelector('pre')?.textContent).toContain('"anyOf"')
    expect(root.querySelectorAll('fieldset')).toHaveLength(0)
    expect(sent).toEqual([])
    noJson(root)
  })

  // Fails without: "Start with rows" emptying the answer in one edit and putting the focus on Add a field.
  it('starts with rows: the answer emptied, the focus on Add a field', async () => {
    const { root, sent } = await shown({ type: 'object', properties: { when: { oneOf: [] } } })

    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
    expect(root.textContent).toContain('No structured answer: the model answers in text.')
    expect(document.activeElement).toBe(button(root, 'Add a field'))
    noJson(root)
  })

  // Fails without: a key the rows do not draw listed under its path and taken out by its button.
  it('lists the keys the rows do not draw and removes one by its path', async () => {
    const { root, sent } = await shown(KEPT)

    expect(root.textContent).toContain('Also stored in this answer')
    expect(root.textContent).toContain('Keys of the schema the list does not draw. They are kept as they are.')
    await press(root, 'Remove fit › minimum')

    expect(sent).toEqual([{ additionalProperties: false, type: 'object', properties: { kind: { type: 'string' }, fit: { type: 'integer' } }, required: ['kind'] }])
    expect(buttons(root, 'Remove fit › minimum')).toEqual([])
    expect(button(root, 'Remove additionalProperties')).toBeDefined()
  })

  // Fails without: the list saying, while one field is left, that its keys go with it; and only then.
  it.each([
    ['one field and a key listed', { type: 'object', additionalProperties: false, properties: { kind: { type: 'string' } }, required: ['kind'] }, true],
    ['two fields and a key listed', KEPT, false],
    ['one field and no key', { type: 'object', properties: { kind: { type: 'string' } }, required: ['kind'] }, false],
  ])('says the keys are removed with the last field with %s', async (_name, value, said) => {
    const { root } = await shown(value)

    expect(root.textContent!.includes('They are removed with the last field.')).toBe(said)
  })

  // Fails without: the kept keys taken out with the last field, not kept for a field added after.
  it('takes the kept keys out with the last field', async () => {
    const { root, sent } = await shown({ type: 'object', additionalProperties: false, properties: { kind: { type: 'string' } }, required: ['kind'] })

    await press(root, 'Remove kind')
    expect(root.textContent).not.toContain('Also stored in this answer')

    await press(root, 'Add a field')
    await type(labelled(root, 'Name')[0]!, 'tone')
    expect(sent).toEqual([undefined, { type: 'object', properties: { tone: { type: 'string' } }, required: ['tone'] }])
  })

  // Fails without: the focus where each edit of the first level leaves it.
  it('puts the focus where each edit of the first level leaves it', async () => {
    const { root, sent } = await shown(SEEDED)

    await press(root, 'Move down kind')
    expect((sent.at(-1) as { required: string[] }).required).toEqual(['text', 'kind'])
    expect(document.activeElement).toBe(button(root, 'Move down kind'))

    await press(root, 'Add a field')
    expect(document.activeElement).toBe(labelled(root, 'Name')[2])

    await press(root, 'Remove this field')
    expect(document.activeElement).toBe(button(root, 'Add a field'))

    const box = labelled(root, 'Required')[0]!
    box.checked = false
    box.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()
    expect(document.activeElement).toBe(labelled(root, 'Required')[1])
  })

  // Fails without: a schema read put in the place of the rows and of the kept keys, sent as one edit, the focus back on its button.
  it('puts a schema read in the place of the rows and the kept keys, and sends it once', async () => {
    const { root, sent } = await shown(KEPT)
    const schema = { type: 'object', properties: { tone: { type: 'string' }, why: { type: 'string' } }, required: ['tone', 'why'] }

    await paste(root, schema)

    expect(sent).toEqual([schema])
    expect([...root.querySelectorAll('legend')].map((one) => one.textContent!.trim())).toEqual(['tone', 'why'])
    expect(root.textContent).not.toContain('Also stored in this answer')
    expect(document.activeElement).toBe(button(root, 'Paste a schema'))
    noJson(root)
  })

  // Fails without: the keys of a schema read that the rows do not draw kept beside them.
  it('lists the additionalProperties and a minimum of a schema read under Also stored', async () => {
    const { root } = await shown(SEEDED)

    await paste(root, { type: 'object', additionalProperties: false, properties: { fit: { type: 'integer', minimum: 0 } }, required: ['fit'] })

    expect(button(root, 'Remove additionalProperties')).toBeDefined()
    expect(button(root, 'Remove fit › minimum')).toBeDefined()
  })

  // Fails without: Cancel of the dialog leaving the rows, the kept keys and the value as they were.
  it('changes nothing on Cancel', async () => {
    const { root, sent } = await shown(KEPT)

    await paste(root, SEEDED, 'Cancel')

    expect(sent).toEqual([])
    expect(root.querySelector('dialog')!.open).toBe(false)
    expect([...root.querySelectorAll('legend')].map((one) => one.textContent!.trim())).toEqual(['kind', 'fit'])
    expect(button(root, 'Remove fit › minimum')).toBeDefined()
    expect(document.activeElement).toBe(button(root, 'Paste a schema'))
  })
})

const added: Step = (root) => press(root, 'Add a field')
const named =
  (text: string, at = 0): Step =>
  (root) =>
    type(labelled(root, 'Name')[at]!, text)
const typed =
  (value: string, at = 0): Step =>
  (root) =>
    choose(labelled<HTMLSelectElement>(root, 'Type')[at]!, value)
const valuesOpened: Step = (root) => press(root, 'Add values fit')
const valueAdded: Step = (root) => press(root, 'Add a value to kind')
const valueTyped =
  (text: string): Step =>
  (root) =>
    type(valueBoxes(root).at(-1)!, text)
const removed =
  (name: string): Step =>
  (root) =>
    press(root, `Remove ${name}`)
const pasted =
  (schema: unknown): Step =>
  (root) =>
    paste(root, schema)

const SENTENCES = ['A field needs a name.', 'Two fields are named kind.', 'kind is a group and needs a field.', 'This is not a number.', 'This is not a whole number.']
const FIT = (type: string) => ({ type: 'object', properties: { fit: { type } }, required: ['fit'] })
const GROUP = { type: 'object', properties: { en: { type: 'object', properties: { title: { type: 'string' } }, required: ['title'] } }, required: ['en'] }

interface Route {
  name: string
  start: unknown
  steps: Step[]
  /** The last value sent, or nothing sent at all. */
  sent: unknown
  sentence: string | null
  invalid: boolean
}

const ROUTES: Route[] = [
  // Fails without: a field with no name holding the answer back.
  { name: 'a field added and left', start: undefined, steps: [added], sent: 'nothing', sentence: 'A field needs a name.', invalid: true },
  // Fails without: the answer sent once the new field has a name.
  { name: 'a name typed', start: undefined, steps: [added, named('kind')], sent: { type: 'object', properties: { kind: { type: 'string' } }, required: ['kind'] }, sentence: null, invalid: false },
  // Fails without: a name emptied by typing holding the answer back.
  { name: 'a name deleted by typing', start: SEEDED, steps: [named('')], sent: 'nothing', sentence: 'A field needs a name.', invalid: true },
  // Fails without: two fields of one name at one level holding the answer back.
  { name: 'a name twice at one level', start: SEEDED, steps: [named('kind', 1)], sent: 'nothing', sentence: 'Two fields are named kind.', invalid: true },
  // Fails without: names told apart by level, so a group may hold a field of its own name.
  {
    name: 'the same name at two levels',
    start: GROUP,
    steps: [named('en', 1)],
    sent: { type: 'object', properties: { en: { type: 'object', properties: { en: { type: 'string' } }, required: ['en'] } }, required: ['en'] },
    sentence: null,
    invalid: false,
  },
  // Fails without: a group with no field holding the answer back.
  { name: 'a group with no field', start: SEEDED, steps: [typed('group')], sent: 'nothing', sentence: 'kind is a group and needs a field.', invalid: true },
  // Fails without: an empty row of a number's One of holding the answer back.
  { name: 'a number with a row of One of left empty', start: FIT('number'), steps: [valuesOpened], sent: 'nothing', sentence: 'This is not a number.', invalid: true },
  // Fails without: a text in a number's One of holding the answer back.
  { name: 'a number with abc in One of', start: FIT('number'), steps: [valuesOpened, valueTyped('abc')], sent: 'nothing', sentence: 'This is not a number.', invalid: true },
  // Fails without: a fraction in a whole number's One of holding the answer back, said as no whole number.
  { name: 'a whole number with 1.5 in One of', start: FIT('integer'), steps: [valuesOpened, valueTyped('1.5')], sent: 'nothing', sentence: 'This is not a whole number.', invalid: true },
  // Fails without: Add values on a text opening its fold without sending the answer again.
  { name: 'a text with Add values pressed and nothing typed', start: { required: ['fit'], properties: { fit: { type: 'string' } }, type: 'object' }, steps: [valuesOpened], sent: 'nothing', sentence: null, invalid: false },
  // Fails without: a number's One of written with each number once, as a text's values are.
  {
    name: 'a number with 1 and 1.0 in One of',
    start: FIT('number'),
    steps: [valuesOpened, valueTyped('1'), (root) => press(root, 'Add a value to fit'), valueTyped('1.0')],
    sent: { type: 'object', properties: { fit: { type: 'number', enum: [1] } }, required: ['fit'] },
    sentence: null,
    invalid: false,
  },
  // Fails without: a number's One of written as numbers.
  { name: 'a whole number with 3 in One of', start: FIT('integer'), steps: [valuesOpened, valueTyped('3')], sent: { type: 'object', properties: { fit: { type: 'integer', enum: [3] } }, required: ['fit'] }, sentence: null, invalid: false },
  // Fails without: the values of a text that are no numbers dropped with a change to a number.
  { name: 'a text with values made a number', start: SEEDED, steps: [typed('number')], sent: { type: 'object', properties: { kind: { type: 'number' }, text: { type: 'string' } }, required: ['kind', 'text'] }, sentence: null, invalid: false },
  // Fails without: the rows of One of drawn again from the values at a change of type, so no empty row stays unsaid.
  {
    name: 'a text with values and an empty row made a number',
    start: { type: 'object', properties: { kind: { type: 'string', enum: ['1', '2'] } }, required: ['kind'] },
    steps: [valueAdded, typed('number')],
    sent: { type: 'object', properties: { kind: { type: 'number', enum: [1, 2] } }, required: ['kind'] },
    sentence: null,
    invalid: false,
  },
  // Fails without: an opened One of with no value folded at a change of type, so no fault is said of a row that is not held.
  { name: 'a text with Add values pressed made a number', start: FIT('string'), steps: [valuesOpened, typed('number')], sent: FIT('number'), sentence: null, invalid: false },
  // Fails without: the same fold for a number whose empty value the change of type drops.
  { name: 'a number with a row of One of left empty made a whole number', start: FIT('number'), steps: [valuesOpened, typed('integer')], sent: FIT('integer'), sentence: null, invalid: false },
  // Fails without: a group's fields kept as the fields of each item when it is made a list of groups.
  {
    name: 'a group made a list of groups',
    start: GROUP,
    steps: [typed('group[]')],
    sent: { type: 'object', properties: { en: { type: 'array', items: { type: 'object', properties: { title: { type: 'string' } }, required: ['title'] } } }, required: ['en'] },
    sentence: null,
    invalid: false,
  },
  // Fails without: the last field removed taking the answer out, the keys kept beside it with it.
  { name: 'the last field removed', start: { type: 'object', additionalProperties: false, properties: { kind: { type: 'string' } }, required: ['kind'] }, steps: [removed('kind')], sent: undefined, sentence: null, invalid: false },
  // Fails without: a schema read with a group of no field taken by the rows and held back, as one typed so.
  { name: 'a schema pasted with a group of no field', start: SEEDED, steps: [pasted({ type: 'object', properties: { kind: { type: 'object', properties: {} } }, required: ['kind'] })], sent: 'nothing', sentence: 'kind is a group and needs a field.', invalid: true },
]

describe('SchemaField: every route to a field', () => {
  // Fails without: faults() read over the rows drawn, at every level, before anything is sent.
  it.each(ROUTES)('$name', async (route) => {
    const { root, sent, invalid } = await shown(route.start)

    for (const step of route.steps) {
      await step(root)
    }

    expect(route.sent === 'nothing' ? sent : sent.slice(-1)).toEqual(route.sent === 'nothing' ? [] : [route.sent])
    expect(SENTENCES.filter((sentence) => root.textContent!.includes(sentence))).toEqual(route.sentence === null ? [] : [route.sentence])
    expect(invalid.at(-1) ?? false).toBe(route.invalid)
    noJson(root)
  })
})
