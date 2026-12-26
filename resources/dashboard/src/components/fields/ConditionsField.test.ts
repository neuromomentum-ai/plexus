import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import type { FlowSource, PanelSource, RegisteredSource } from '../../startFields'
import type { TypedName } from '../../types'
import ConditionsField from './ConditionsField.vue'
import { button, choose, invalidSentences, mountsApps, press, type, words } from '../../testing'
import { COMPARE_SENTENCES, ORDER, type Step, WHEN, compareOf, fieldsetAt, fieldsets, valueAdded, valueRowOf } from './testing'
import { borderOf } from './style'

const RECORD: RegisteredSource = { kind: 'record', name: 'order', named: ORDER, on: ['created', 'updated'] }

const PAID = { field: 'status', equals: 'paid' }
const CHANGED = { field: 'total', changed: true }

const { mount, unmount } = mountsApps()

interface Drawn {
  root: HTMLElement
  sent: unknown[]
  invalid: boolean[]
}

async function drawn(
  value: unknown,
  more: { trigger?: string; on?: string[]; source?: PanelSource | null; kept?: TypedName[]; problems?: string[]; readOnly?: boolean } = {},
): Promise<Drawn> {
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  const { root } = mount({
    render: () =>
      h(ConditionsField, {
        field: WHEN,
        value: held.value,
        id: 'when',
        describedBy: '',
        help: WHEN.help!,
        trigger: more.trigger ?? 'trigger.record',
        on: more.on ?? RECORD.on,
        source: more.source === undefined ? RECORD : more.source,
        kept: more.kept ?? [],
        problems: more.problems ?? [],
        readOnly: more.readOnly,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  await nextTick()

  return { root, sent, invalid }
}

const fieldOf = (within: ParentNode): HTMLSelectElement | HTMLInputElement => {
  const label = [...within.querySelectorAll('label')].find((one) => one.textContent?.trim() === 'Field')!

  return document.getElementById(label.htmlFor) as HTMLSelectElement | HTMLInputElement
}
/** The sentences a row tells at once. */
const problemsIn = (row: ParentNode): string[] => [...row.querySelectorAll('p[role="alert"] > span')].map(words)
const valueOf = (within: ParentNode): HTMLInputElement | null => within.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')
const kindOf = (within: ParentNode): HTMLSelectElement | null => within.querySelector<HTMLSelectElement>('select[aria-label="Kind of the compared value"]')

describe('ConditionsField', () => {
  // Fails without: the stored conditions drawn as rows, each named by its field, with nothing sent while it is only opened.
  it('draws the stored conditions as rows and sends nothing when it is opened', async () => {
    const { root, sent, invalid } = await drawn([PAID, CHANGED])

    expect(fieldsets(root).map((row) => row.querySelector('legend')!.textContent!.trim())).toEqual(['status', 'total'])
    expect(fieldOf(fieldsets(root)[0]!).value).toBe('status')
    expect(valueOf(fieldsets(root)[0]!)!.value).toBe('paid')
    expect(compareOf(fieldsets(root)[1]!).value).toBe('changed')
    expect(valueOf(fieldsets(root)[1]!)).toBeNull()
    expect(sent).toEqual([])
    expect(invalid).toEqual([])
  })

  // Fails without: the record's registered fields offered, each with its type in words.
  it("offers the record's fields with their types", async () => {
    const { root } = await drawn(undefined)

    await press(root, 'Add a condition')

    expect([...(fieldOf(root) as HTMLSelectElement).options].map((option) => option.text)).toEqual(['Choose', 'id (Whole number)', 'status (Text)', 'total (Any value)'])
  })

  // Fails without: a field's type fixing the kind it is compared with, a typed number stored as a number.
  it('stores a number typed for a whole number field as a number', async () => {
    const { root, sent } = await drawn(undefined)

    await press(root, 'Add a condition')
    await choose(fieldOf(root) as HTMLSelectElement, 'id')
    expect(kindOf(root)).toBeNull()
    await type(valueOf(root)!, '7')

    expect(sent.at(-1)).toEqual([{ field: 'id', equals: 7 }])
  })

  // Fails without: a new row's way of comparing, chosen before its field, leaving its value to be drawn for the field's type.
  it('draws the value for the field chosen after the way of comparing', async () => {
    const { root, sent } = await drawn(undefined)

    await press(root, 'Add a condition')
    await choose(compareOf(root), 'not_equals')
    await choose(fieldOf(root) as HTMLSelectElement, 'id')
    expect(kindOf(root)).toBeNull()
    await type(valueOf(root)!, '7')

    expect(sent.at(-1)).toEqual([{ field: 'id', not_equals: 7 }])
  })

  // Fails without: the choice of the kind for a field of any type, with "Nothing" stored as null.
  it('lets a field of any value be compared with Nothing', async () => {
    const { root, sent } = await drawn(undefined)

    await press(root, 'Add a condition')
    await choose(fieldOf(root) as HTMLSelectElement, 'total')
    expect([...kindOf(root)!.options].map((option) => option.text)).toEqual(['Text', 'Number', 'Yes or no', 'Nothing'])
    await choose(kindOf(root)!, 'null')

    expect(sent.at(-1)).toEqual([{ field: 'total', equals: null }])
  })

  // Fails without: a yes or no nobody chose opening at "Choose", said and invalid until a value is picked.
  it('opens a switched yes or no at Choose, said and invalid until picked', async () => {
    const { root, invalid } = await drawn([{ field: 'total', equals: 'x' }])

    await choose(kindOf(root)!, 'boolean')
    const choice = root.querySelector<HTMLSelectElement>('select[aria-label="What it is compared with"]')!
    expect(choice.value).toBe('')
    expect(root.textContent).toContain('Choose yes or no.')
    expect(document.getElementById(choice.getAttribute('aria-describedby')!)!.getAttribute('role')).toBe('alert')
    expect(invalid).toEqual([true])

    await choose(choice, 'Yes')

    expect(invalid).toEqual([true, false])
  })

  // Fails without: the note under a row whose value's kind can never equal its field's type, for one value and for is one of.
  it('says where a stored value can never equal its field, and sends nothing', async () => {
    const { root, sent } = await drawn([{ field: 'id', equals: '7' }, { field: 'status', in: ['paid', 5, null] }, { field: 'total', equals: 'x' }, PAID])

    expect(fieldsets(root)[0]!.textContent).toContain('id is a whole number, and is never equal to a text.')
    expect(fieldsets(root)[1]!.textContent).toContain('status is a text, and is never equal to a number.')
    expect(fieldsets(root)[1]!.textContent).not.toContain('never equal to a text')
    expect(fieldsets(root)[2]!.textContent).not.toContain('never equal')
    expect(fieldsets(root)[3]!.textContent).not.toContain('never equal')
    expect(sent).toEqual([])
  })

  const NO_TEXT: RegisteredSource = {
    ...RECORD,
    named: [
      { name: 'tags', type: 'string', list: true },
      { name: 'total', type: 'number', list: false },
      { name: 'paid', type: 'boolean', list: false },
    ],
  }

  // Fails without: the note under a text word on a list, which the row offers the word for.
  it('says that contains never holds for a list of texts', async () => {
    const { root, sent } = await drawn([{ field: 'tags', contains: 'vip' }], { source: NO_TEXT })

    expect(words(root)).toContain('tags is a list of texts, so this condition never holds.')
    expect(sent).toEqual([])
  })

  // Fails without: the note under a stored text word whose field is a number or a yes or no now.
  it('says that a stored text word never holds once its field is a number or a yes or no', async () => {
    const { root } = await drawn([{ field: 'total', not_contains: '1' }, { field: 'paid', not_contains: 'yes' }], { source: NO_TEXT })

    expect(words(fieldsets(root)[0]!)).toContain('total is a number, so this condition never holds.')
    expect(words(fieldsets(root)[1]!)).toContain('paid is yes or no, so this condition never holds.')
  })

  // Fails without: the note kept off a text, a field of any type, one nothing names and a box with no value.
  it('draws no such note for a text, an unknown type or an empty box', async () => {
    const known = await drawn([{ field: 'status', contains: 'paid' }, { field: 'total', contains: '1' }, { field: 'gone', contains: 'x' }])

    expect(words(known.root)).not.toContain('never holds')

    const list = await drawn([{ field: 'tags', contains: 'vip' }], { source: NO_TEXT })
    await type(valueOf(list.root)!, '')

    expect(words(list.root)).not.toContain('never holds')
  })

  // Fails without: "changed" offered only where the record's events list updated, as the server takes it.
  it('offers changed only to a record listening to updated', async () => {
    const { root } = await drawn([PAID], { on: ['created'] })

    expect([...compareOf(root).options].map((option) => option.text)).toEqual(['is', 'is not', 'is one of', 'contains', 'does not contain'])
  })

  // Fails without: "is one of" drawn as a row a value, at most 50.
  it('draws is one of as a row a value', async () => {
    const { root, sent } = await drawn([PAID])

    await choose(compareOf(root), 'in')

    expect([...root.querySelectorAll<HTMLInputElement>('[data-row] input')].map((box) => box.value)).toEqual(['paid'])
    expect(sent.at(-1)).toEqual([{ field: 'status', in: ['paid'] }])
  })

  // Fails without: Add a condition turned off at ten, as the server takes no more.
  it('turns Add a condition off at ten', async () => {
    const { root, sent } = await drawn(Array.from({ length: 10 }, () => PAID))
    const add = [...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Add a condition')!

    expect(add.getAttribute('aria-disabled')).toBe('true')
    await press(root, 'Add a condition')
    expect(fieldsets(root)).toHaveLength(10)
    expect(sent).toEqual([])
  })

  // Fails without: an event's fields offered from its registration, else from its newest kept start, else typed.
  it("offers an event's named fields, else the kept ones, else a box for the name", async () => {
    const holds: RegisteredSource = { kind: 'event', name: 'paid', named: [{ name: 'amount', type: 'number', list: false }], on: [] }
    const bare: RegisteredSource = { ...holds, named: [] }
    const options = (root: HTMLElement): string[] => [...(fieldOf(root) as HTMLSelectElement).options].map((option) => option.value)

    let { root } = await drawn([{ field: 'amount', equals: 5 }], { trigger: 'trigger.event', on: [], source: holds })
    expect(options(root)).toEqual(['amount'])
    unmount()

    ;({ root } = await drawn([{ field: 'who', equals: 'x' }], { trigger: 'trigger.event', on: [], source: bare, kept: [{ name: 'who', type: 'string', list: false }] }))
    expect(options(root)).toEqual(['who'])
    unmount()

    const typed = await drawn([{ field: 'who', equals: 'x' }], { trigger: 'trigger.event', on: [], source: bare })
    const box = fieldOf(typed.root) as HTMLInputElement
    expect(box.tagName).toBe('INPUT')
    expect(box.value).toBe('who')
    await type(box, 'whom')
    expect(typed.sent.at(-1)).toEqual([{ field: 'whom', equals: 'x' }])
  })

  // Fails without: the typed field's box held to the 64 characters the server takes.
  it('holds a typed field to 64 characters', async () => {
    const { root } = await drawn([{ field: 'who', equals: 'x' }], { trigger: 'trigger.event', on: [], source: { kind: 'event', name: 'paid', named: [], on: [] } })

    expect((fieldOf(root) as HTMLInputElement).maxLength).toBe(64)
  })

  // Fails without: a server's sentence of condition n under row n, without its number and ended by a full stop, condition 10 not under row 1, a stored field kept.
  it('says each problem under the condition it names', async () => {
    const { root } = await drawn([{ field: 'x', equals: 'a' }, PAID], { problems: ['condition 1: "x" is not among the record\'s registered fields', 'condition 10 needs a field'] })

    expect(problemsIn(fieldsets(root)[0]!)).toEqual(['"x" is not among the record\'s registered fields.'])
    expect(fieldOf(fieldsets(root)[0]!).value).toBe('x')
    expect(root.textContent).not.toContain('needs a field')
  })

  // Fails without: a condition whose value was never given, a text too, written with no way of comparing, which the server refuses aloud.
  it('writes a condition whose value was never given with no way of comparing', async () => {
    const { root, sent } = await drawn([PAID])

    await press(root, 'Add a condition')
    const added = fieldsets(root)[1]!
    await choose(fieldOf(added) as HTMLSelectElement, 'status')
    expect(sent.at(-1)).toEqual([PAID, { field: 'status' }])

    await choose(fieldOf(added) as HTMLSelectElement, 'id')
    expect(sent).not.toContainEqual([PAID, { field: 'id', equals: '' }])
    expect(sent.at(-1)).toEqual([PAID, { field: 'id' }])
  })

  // Fails without: a stored condition with no way of comparing drawn as a row of no value, not as stored, and written whole once given one.
  it('draws a stored condition with no way of comparing as a row, sends nothing, and writes it whole once a value is typed', async () => {
    const { root, sent } = await drawn([{ field: 'id' }, PAID], { problems: ['condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains'] })

    expect(fieldOf(fieldsets(root)[0]!).value).toBe('id')
    expect(valueOf(fieldsets(root)[0]!)!.value).toBe('')
    expect(problemsIn(fieldsets(root)[0]!)).toContain('The condition needs exactly one of changed, equals, not_equals, in, contains and not_contains.')
    expect(fieldsets(root)[0]!.textContent).not.toContain('never equal')
    expect(sent).toEqual([])

    await type(valueOf(fieldsets(root)[0]!)!, '7')

    expect(sent.at(-1)).toEqual([{ field: 'id', equals: 7 }, PAID])
  })

  // Fails without: the last condition removed taking the key out, never writing an empty list the server refuses.
  it('sends nothing for no condition once the last is removed', async () => {
    const { root, sent } = await drawn([PAID])

    await press(fieldsets(root)[0]!, 'Remove')

    expect(sent).toEqual([undefined])
  })

  // Fails without: a text word drawn as one text box with no choice of the value's kind, also for a field of no known type.
  it.each(['status', 'total'])('draws one text box for a text word on %s', async (name) => {
    const { root } = await drawn([{ field: name, contains: 'paid' }])

    expect(compareOf(root).value).toBe('contains')
    expect(valueOf(root)!.value).toBe('paid')
    expect(kindOf(root)).toBeNull()
  })

  // Fails without: the choice of the value's kind still drawn under "is" for a field of no known type.
  it('keeps the choice of the kind under "is" for a field of no known type', async () => {
    const { root } = await drawn([{ field: 'total', contains: 'paid' }])

    await choose(compareOf(root), 'equals')

    expect(kindOf(root)!.value).toBe('string')
  })

  // Fails without: the list of ways in its order, and the two words left out for a whole number field.
  it('offers the two words between "is one of" and "changed", and none for a number', async () => {
    const { root } = await drawn([PAID, { field: 'id', equals: 7 }])

    expect([...compareOf(fieldsets(root)[0]!).options].map((option) => option.text)).toEqual(['is', 'is not', 'is one of', 'contains', 'does not contain', 'changed'])
    expect([...compareOf(fieldsets(root)[1]!).options].map((option) => option.text)).toEqual(['is', 'is not', 'is one of', 'changed'])
  })

  // Fails without: a stored word its field is not offered kept in the row's own list.
  it('keeps a stored word that the field is not offered', async () => {
    const { root } = await drawn([{ field: 'id', contains: '7' }])

    expect(compareOf(root).value).toBe('contains')
    expect(root.textContent).not.toContain('never equal')
  })

  // Fails without: the server's sentence of a bad text said by its row, for an empty text and for one too long.
  it.each([['empty', ''], ['too long', 'a'.repeat(256)]])('says the error of a text word whose text is %s', async (_, text) => {
    const { root } = await drawn([{ field: 'status', contains: text }], { problems: ['condition 1: contains must be a text of 1 to 255 characters'] })

    expect(valueOf(root)!.value).toBe(text)
    expect(problemsIn(fieldsets(root)[0]!)).toEqual(['contains must be a text of 1 to 255 characters.'])
  })

  // Fails without: an emptied box of a text word marked as a box in error is, and one of "is" left unmarked.
  it('marks the emptied box of a text word, and not that of "is"', async () => {
    const { root } = await drawn([{ field: 'status', contains: 'paid' }, PAID])

    await type(valueOf(fieldsets(root)[0]!)!, '')
    await type(valueOf(fieldsets(root)[1]!)!, '')

    expect(valueOf(fieldsets(root)[0]!)!.getAttribute('aria-invalid')).toBe('true')
    expect(valueOf(fieldsets(root)[0]!)!.className).toContain(borderOf(true))
    expect(valueOf(fieldsets(root)[1]!)!.getAttribute('aria-invalid')).toBeNull()
  })

  // Fails without: the stored version's conditions drawn as words with nothing to press.
  it('draws each condition as words with no control when read only', async () => {
    const { root } = await drawn([PAID, CHANGED, { field: 'id', in: [1, 2] }, { field: 'total', not_equals: null }], { readOnly: true })

    expect(root.querySelector('input, select, textarea, button')).toBeNull()
    expect([...root.querySelectorAll('li')].map((one) => one.textContent!.replace(/\s+/g, ' ').trim())).toEqual([
      'status is paid (Text)',
      'total changed',
      'id is one of 1 (Number), 2 (Number)',
      'total is not Nothing',
    ])
  })

  // Fails without: a stored value rows cannot draw shown as stored, whose button takes the key out.
  it('shows what rows cannot draw as stored, and starts again with rows', async () => {
    const { root, sent } = await drawn([{ field: 'status', equals: 'paid', note: 'x' }])

    expect(root.querySelector('input, select')).toBeNull()
    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')

    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
    expect(root.textContent).toContain('Add a condition')
  })
})

describe('ConditionsField of a flow trigger', () => {
  const LONG = 'a'.repeat(65)
  const FLOW: FlowSource = {
    kind: 'flow',
    name: 'order-follow-up',
    named: [
      { name: 'order', type: 'group', list: false },
      { name: 'order.id', type: 'integer', list: false },
      { name: 'category', type: 'string', list: false },
      { name: 'gone', type: 'any', list: false },
      { name: LONG, type: 'string', list: false },
    ],
    on: ['done'],
    reading: false,
  }
  const flow = (value: unknown, source: FlowSource | null, problems: string[] = []) => drawn(value, { trigger: 'trigger.flow', on: ['done'], source, problems })
  const adds = (root: HTMLElement): HTMLButtonElement => button(root, 'Add a condition')
  const labels = (select: HTMLElement): string[] => [...(select as HTMLSelectElement).options].map((option) => option.text)

  // Fails without: the ticked fields alone offered, neither a group nor a path longer than the server compares, and no "changed".
  it('offers the ticked fields that can be compared, and draws the value for their type', async () => {
    const { root, sent } = await flow(undefined, FLOW)

    await press(root, 'Add a condition')
    expect(labels(fieldOf(root))).toEqual(['Choose', 'order.id (Whole number)', 'category (Text)', 'gone (Any value)'])
    expect(labels(compareOf(root))).toEqual(['is', 'is not', 'is one of', 'contains', 'does not contain'])

    await choose(fieldOf(root), 'gone')
    expect(kindOf(root)).not.toBeNull()
    await choose(fieldOf(root), 'order.id')
    expect(kindOf(root)).toBeNull()
    await type(valueOf(root)!, '7')

    expect(sent.at(-1)).toEqual([{ field: 'order.id', equals: 7 }])
  })

  // Fails without: no box to type a path in and no row to add where nothing can be compared, the stored rows still drawn.
  it.each<[string, FlowSource | null]>([
    ['no field is ticked', { ...FLOW, named: [] }],
    ['only a group is ticked', { ...FLOW, named: [{ name: 'order', type: 'group', list: false }] }],
    ['no flow is chosen', null],
  ])('adds no condition while %s, and keeps the stored ones', async (_, source) => {
    const { root, sent } = await flow([PAID], source)

    expect(adds(root).getAttribute('aria-disabled')).toBe('true')
    await press(root, 'Add a condition')
    expect(fieldsets(root)).toHaveLength(1)
    expect(sent).toEqual([])
    expect(labels(fieldOf(root))).toEqual(['status'])
  })

  // Fails without: a type said of a field only once it is read.
  it('names no type while the flow is read', async () => {
    const { root } = await flow([PAID], { ...FLOW, named: [{ name: 'status', type: 'any', list: false }], reading: true })

    expect(labels(fieldOf(root))).toEqual(['status'])
  })

  // Fails without: a field that is no longer ticked kept in its row, under the sentence that says so.
  it("says an unticked field's problem at its row", async () => {
    const { root } = await flow([{ field: 'category', equals: 'complaint' }, PAID], FLOW, ['condition 2: "status" is not among the fields that may go'])

    expect(fieldsets(root).map(problemsIn)).toEqual([[], ['"status" is not among the fields that may go.']])
    expect(fieldOf(fieldsets(root)[1]!).value).toBe('status')
  })
})

/** A step of a route: what a person does to the row at `at`, the last by default. */

const added =
  (field: string): Step =>
  async (root) => {
    await press(root, 'Add a condition')
    await choose(fieldOf(fieldsetAt(root, -1)) as HTMLSelectElement, field)
  }
const field =
  (name: string, at = -1): Step =>
  (root) =>
    choose(fieldOf(fieldsetAt(root, at)) as HTMLSelectElement, name)
const kind =
  (value: string, at = -1): Step =>
  (root) =>
    choose(kindOf(fieldsetAt(root, at))!, value)
const typed =
  (text: string, at = -1): Step =>
  (root) =>
    type(valueOf(fieldsetAt(root, at))!, text)
const chosen =
  (value: string, at = -1): Step =>
  (root) =>
    choose(fieldsetAt(root, at).querySelector<HTMLSelectElement>('select[aria-label="What it is compared with"]')!, value)
const is =
  (value: string, at = -1): Step =>
  (root) =>
    choose(compareOf(fieldsetAt(root, at)), value)
const removed =
  (at: number): Step =>
  (root) =>
    press(fieldsetAt(root, at), 'Remove')
const valueKind =
  (value: string): Step =>
  (root) =>
    choose(valueRowOf(fieldsetAt(root, -1)).querySelector<HTMLSelectElement>('select[id$="-kind"]')!, value)
const valueTyped =
  (text: string, at = -1): Step =>
  (root) =>
    type(valueRowOf(fieldsetAt(root, -1), at).querySelector<HTMLInputElement>('input')!, text)

/** Fields of two text fields, so a field chosen again may keep its kind. */
const MORE: RegisteredSource = { ...RECORD, named: [...ORDER, { name: 'state', type: 'string', list: false }] }

/**
 * A route to a condition's compared value: where it starts, what is done, and then the setting sent last ('nothing'
 * where none was), the one sentence shown, and the last `invalid` reported (all of them where a list is given).
 */
interface Route {
  name: string
  start?: unknown
  source?: RegisteredSource
  steps: Step[]
  sent: unknown
  sentence: string | null
  invalid: boolean | boolean[]
  /** How many settings were sent in all, where a step must send none. */
  sends?: number
  /** What the compared box holds at the end. */
  box?: string
  /** That no setting sent at any step held an empty text, as "is" or in "is one of". */
  clean?: true
}

const TEXT = COMPARE_SENTENCES[0]!
const NUMBER = COMPARE_SENTENCES[1]!
const CHOOSE = COMPARE_SENTENCES[2]!

const ROUTES: Route[] = [
  { name: '1 a new row, nothing more', steps: [added('status')], sent: [{ field: 'status' }], sentence: TEXT, invalid: true },
  { name: '2 a new row, "a" typed', steps: [added('status'), typed('a')], sent: [{ field: 'status', equals: 'a' }], sentence: null, invalid: false },
  { name: '2 a new row, "a" typed and deleted', steps: [added('status'), typed('a'), typed('')], sent: [{ field: 'status', equals: '' }], sentence: null, invalid: false },
  { name: '3 a new row, Number, nothing typed', steps: [added('total'), kind('number')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: true, sends: 2 },
  { name: '4 a new row, Number then Text', steps: [added('total'), kind('number'), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, sends: 2 },
  { name: '5 a new row, Nothing', steps: [added('total'), kind('null')], sent: [{ field: 'total', equals: null }], sentence: null, invalid: false },
  { name: '5 a new row, Nothing then Text', steps: [added('total'), kind('null'), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  { name: '6 a new row, Yes', steps: [added('total'), kind('boolean'), chosen('Yes')], sent: [{ field: 'total', equals: true }], sentence: null, invalid: false },
  { name: '6 a new row, Yes then Text', steps: [added('total'), kind('boolean'), chosen('Yes'), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  { name: '7 a new row, Number, "x" typed and deleted, Text', steps: [added('total'), kind('number'), typed('x'), typed(''), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, clean: true },
  { name: '8 a new row, Number, 7', steps: [added('total'), kind('number'), typed('7')], sent: [{ field: 'total', equals: 7 }], sentence: null, invalid: false, clean: true },
  { name: '8 a new row, Number, 7, emptied', steps: [added('total'), kind('number'), typed('7'), typed('')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: true, clean: true },
  { name: '8 a new row, Number, 7, emptied, Text', steps: [added('total'), kind('number'), typed('7'), typed(''), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, clean: true },
  { name: '9 a new row, Number, 7, emptied, Yes or no', steps: [added('total'), kind('number'), typed('7'), typed(''), kind('boolean')], sent: [{ field: 'total' }], sentence: CHOOSE, invalid: true, clean: true },
  { name: '9 a new row, Number, 7, emptied, Yes or no, Text', steps: [added('total'), kind('number'), typed('7'), typed(''), kind('boolean'), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, clean: true },
  { name: '10 a new row, is one of, a value added', steps: [added('total'), is('in'), valueAdded], sent: [{ field: 'total', in: [] }], sentence: TEXT, invalid: true, clean: true },
  { name: '10 a new row, is one of, a value added, is', steps: [added('total'), is('in'), valueAdded, is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, clean: true },
  { name: '11 a new row, is one of, "a" added', steps: [added('total'), is('in'), valueAdded, valueTyped('a')], sent: [{ field: 'total', in: ['a'] }], sentence: null, invalid: false },
  { name: '11 a new row, is one of, "a" added, is', steps: [added('total'), is('in'), valueAdded, valueTyped('a'), is('equals')], sent: [{ field: 'total', equals: 'a' }], sentence: null, invalid: false },
  { name: '12 a new row, is one of, a value of Number with no number, is', steps: [added('total'), is('in'), valueAdded, valueKind('number'), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, clean: true },
  { name: '13 a new row, Number, 5, Text', steps: [added('total'), kind('number'), typed('5'), kind('string')], sent: [{ field: 'total', equals: '5' }], sentence: null, invalid: false },
  { name: '14 a new row, "abc", Number', steps: [added('total'), typed('abc'), kind('number')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: true },
  { name: '14 a new row, "abc", Number, Text', steps: [added('total'), typed('abc'), kind('number'), kind('string')], sent: [{ field: 'total', equals: 'abc' }], sentence: null, invalid: false },
  { name: '15 a stored "", opened and left', start: [{ field: 'total', equals: '' }], steps: [], sent: 'nothing', sentence: null, invalid: [] },
  { name: '16 a stored "", Number', start: [{ field: 'total', equals: '' }], steps: [kind('number')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: true },
  { name: '16 a stored "", Number, Text', start: [{ field: 'total', equals: '' }], steps: [kind('number'), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  { name: '17 a stored yes, Text', start: [{ field: 'total', equals: true }], steps: [kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  { name: '17 a stored yes, Number', start: [{ field: 'total', equals: true }], steps: [kind('number')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: true },
  { name: '18 a stored 5, Text', start: [{ field: 'total', equals: 5 }], steps: [kind('string')], sent: [{ field: 'total', equals: '5' }], sentence: null, invalid: [] },
  { name: '18 a stored Nothing, Text', start: [{ field: 'total', equals: null }], steps: [kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  { name: '19 a stored half-made row, opened and left', start: [{ field: 'status' }], steps: [], sent: 'nothing', sentence: TEXT, invalid: [true] },
  { name: '19 a stored half-made row beside a whole one, the whole one edited', start: [{ field: 'status' }, PAID], steps: [typed('unpaid', 1)], sent: [{ field: 'status' }, { field: 'status', equals: 'unpaid' }], sentence: TEXT, invalid: [true], sends: 1 },
  { name: '20 "a" given, a field of the same kind chosen', source: MORE, steps: [added('status'), typed('a'), field('state')], sent: [{ field: 'state', equals: 'a' }], sentence: null, invalid: false },
  { name: '20 "a" given, a field of another fixed kind chosen', source: MORE, steps: [added('status'), typed('a'), field('id')], sent: [{ field: 'id', equals: 'a' }], sentence: null, invalid: false },
  { name: '20 "a" given, a field of no fixed kind chosen', source: MORE, steps: [added('status'), typed('a'), field('total')], sent: [{ field: 'total', equals: 'a' }], sentence: null, invalid: false },
  { name: '20 a half-made row never touched, another field chosen', source: MORE, steps: [added('status'), field('id')], sent: [{ field: 'id' }], sentence: NUMBER, invalid: true },
  { name: '20 a half-made row touched, another field chosen', source: MORE, steps: [added('total'), kind('null'), kind('string'), field('status')], sent: [{ field: 'status' }], sentence: TEXT, invalid: true },
  { name: '21 "a" given, is not, is', steps: [added('status'), typed('a'), is('not_equals'), is('equals')], sent: [{ field: 'status', equals: 'a' }], sentence: null, invalid: false },
  { name: '21 a half-made row, is not, is', steps: [added('status'), is('not_equals'), is('equals')], sent: [{ field: 'status' }], sentence: TEXT, invalid: true },
  // Fails without: a value carried into a text word only where it is a text, and the row drawn again as one text box.
  { name: 'a text word: "a" given, contains', steps: [added('total'), typed('a'), is('contains')], sent: [{ field: 'total', contains: 'a' }], sentence: null, invalid: false },
  { name: 'a text word: Number, 7, contains', steps: [added('total'), kind('number'), typed('7'), is('contains')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true, clean: true },
  { name: 'a text word: Nothing, does not contain', steps: [added('total'), kind('null'), is('not_contains')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  { name: 'a text word: Number with no number, contains, "a"', steps: [added('total'), kind('number'), is('contains'), typed('a')], sent: [{ field: 'total', contains: 'a' }], sentence: null, invalid: false },
  { name: 'a text word: is one of "a", contains', steps: [added('total'), is('in'), valueAdded, valueTyped('a'), is('contains')], sent: [{ field: 'total', contains: 'a' }], sentence: null, invalid: false },
  { name: 'a text word: a stored "a", does not contain', start: [{ field: 'total', contains: 'a' }], steps: [is('not_contains')], sent: [{ field: 'total', not_contains: 'a' }], sentence: null, invalid: [] },
  // Fails without: a row whose new field is not offered its text word going to "is", a typed text kept.
  { name: 'a number chosen for a fresh "contains" row', steps: [added('status'), is('contains'), field('id')], sent: [{ field: 'id' }], sentence: NUMBER, invalid: true },
  { name: 'a number chosen for a "contains" row with a text', steps: [added('status'), typed('a'), is('contains'), field('id')], sent: [{ field: 'id', equals: 'a' }], sentence: null, invalid: false },
  // Fails without: the value of "is one of" carried into "is" where its field was chosen after the way of comparing.
  { name: 'is one of chosen before the field, "a" added, is', steps: [(root) => press(root, 'Add a condition'), is('in'), field('total'), valueAdded, valueTyped('a'), is('equals')], sent: [{ field: 'total', equals: 'a' }], sentence: null, invalid: false },
  { name: '22 a half-made row and a whole one, the half-made one removed', start: [{ field: 'status' }, PAID], steps: [removed(0)], sent: [PAID], sentence: null, invalid: [true, false] },
  // Fails without: compared() drawing "is" new and of no value when it leaves "changed".
  { name: 'r1 a new row, changed, is', steps: [added('total'), is('changed'), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: compared() carrying nothing out of "changed", whatever value the row held before it.
  { name: 'r1 "a" given, changed, is', steps: [added('total'), typed('a'), is('changed'), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: compared() drawing "is" of no value from a stored "changed".
  { name: 'r1 a stored changed, is', start: [CHANGED], steps: [is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: "is one of" drawn from "changed" with no value row, written as in: [].
  { name: 'r1 a stored changed, is one of', start: [CHANGED], steps: [is('in')], sent: [{ field: 'total', in: [] }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" refusing an empty text as its first value.
  { name: 'r2 a stored in ["", "a"], is', start: [{ field: 'total', in: ['', 'a'] }], steps: [is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: the carry of "is one of" giving its first value, a text.
  { name: 'r2 a stored in ["a", "b"], is', start: [{ field: 'total', in: ['a', 'b'] }], steps: [is('equals')], sent: [{ field: 'total', equals: 'a' }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" giving its first value, a number.
  { name: 'r2 a stored in [5], is', start: [{ field: 'total', in: [5] }], steps: [is('equals')], sent: [{ field: 'total', equals: 5 }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" giving a null as a value, not as none.
  { name: 'r2 a stored in [null], is', start: [{ field: 'total', in: [null] }], steps: [is('equals')], sent: [{ field: 'total', equals: null }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" refusing a typed and deleted first value, the empty text.
  { name: 'r3 is one of, a value typed and deleted, is', steps: [added('total'), is('in'), valueAdded, valueTyped('a'), valueTyped(''), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: a value row switched to Nothing holding null, carried to "is".
  { name: 'r3 is one of, a value of Nothing, is', steps: [added('total'), is('in'), valueAdded, valueKind('null'), is('equals')], sent: [{ field: 'total', equals: null }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" to "is not" as to "is".
  { name: 'r4 is one of "a", is not', steps: [added('total'), is('in'), valueAdded, valueTyped('a'), is('not_equals')], sent: [{ field: 'total', not_equals: 'a' }], sentence: null, invalid: false },
  // Fails without: "is" to "is one of" carrying no value from a half-made row.
  { name: 'r5 a half-made row, is one of', steps: [added('total'), is('in')], sent: [{ field: 'total', in: [] }], sentence: null, invalid: false },
  // Fails without: "is" to "is one of" carrying no value from a row an emptied number left of no value.
  { name: 'r5 a number emptied, is one of', steps: [added('total'), kind('number'), typed('7'), typed(''), is('in')], sent: [{ field: 'total', in: [] }], sentence: null, invalid: false },
  // Fails without: a switch to Number reading the stored text, which is no number.
  { name: 'r6 a stored "paid", Number', start: [{ field: 'total', equals: 'paid' }], steps: [kind('number')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: true },
  // Fails without: a switch to Text carrying the text the box holds, not empty.
  { name: 'r6 a stored "paid", Number, Text', start: [{ field: 'total', equals: 'paid' }], steps: [kind('number'), kind('string')], sent: [{ field: 'total', equals: 'paid' }], sentence: null, invalid: false },
  // Fails without: a switch to Yes or no opening at Choose, holding none.
  { name: 'r6 a stored "paid", Yes or no', start: [{ field: 'total', equals: 'paid' }], steps: [kind('boolean')], sent: [{ field: 'total' }], sentence: CHOOSE, invalid: true },
  // Fails without: a switch to Nothing writing null.
  { name: 'r6 a stored "paid", Nothing', start: [{ field: 'total', equals: 'paid' }], steps: [kind('null')], sent: [{ field: 'total', equals: null }], sentence: null, invalid: false },
  // Fails without: "is not" to "is" keeping the value, a stored text drawn as given.
  { name: 'r6 a stored not "paid", is', start: [{ field: 'total', not_equals: 'paid' }], steps: [is('equals')], sent: [{ field: 'total', equals: 'paid' }], sentence: null, invalid: false },
  // Fails without: the text box keeping a stored number's text through Yes or no, carried into Text.
  { name: 'r7 a stored 5, Yes or no, Text', start: [{ field: 'total', equals: 5 }], steps: [kind('boolean'), kind('string')], sent: [{ field: 'total', equals: '5' }], sentence: null, invalid: false },
  // Fails without: a stored number emptied by typing leaving its row of no value.
  { name: 'r7 a stored 5 emptied', start: [{ field: 'total', equals: 5 }], steps: [typed('')], sent: [{ field: 'total' }], sentence: NUMBER, invalid: [true] },
  // Fails without: a number typed after the box was emptied making the row whole again.
  { name: 'r7 a stored 5 emptied, 6', start: [{ field: 'total', equals: 5 }], steps: [typed(''), typed('6')], sent: [{ field: 'total', equals: 6 }], sentence: null, invalid: [true, false] },
  // Fails without: a switch to Text carrying no empty text out of an emptied number box.
  { name: 'r7 a stored 5 emptied, Text', start: [{ field: 'total', equals: 5 }], steps: [typed(''), kind('string')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: noValue() writing nothing for a row already of no value.
  { name: 'r8 a stored half-made row, Number', start: [{ field: 'total' }], steps: [kind('number')], sent: 'nothing', sentence: NUMBER, invalid: [true] },
  // Fails without: a switch to Nothing giving a half-made row the value null.
  { name: 'r8 a stored half-made row, Nothing', start: [{ field: 'total' }], steps: [kind('null')], sent: [{ field: 'total', equals: null }], sentence: null, invalid: false },
  // Fails without: "is" to "is one of" carrying no value from a stored half-made row.
  { name: 'r8 a stored half-made row, is one of', start: [{ field: 'total' }], steps: [is('in')], sent: [{ field: 'total', in: [] }], sentence: null, invalid: false },
  // Fails without: an emptied number box giving none, so another field is written with no way of comparing.
  { name: 'r9 a number emptied, another field chosen', steps: [added('total'), kind('number'), typed('7'), typed(''), field('id')], sent: [{ field: 'id' }], box: '', sentence: NUMBER, invalid: true },
  // Fails without: chosen() keeping a touched row's control, of no value, under a field of another fixed kind.
  { name: 'r9 a number emptied, a text field chosen', steps: [added('total'), kind('number'), typed('7'), typed(''), field('status')], sent: [{ field: 'status' }], box: '', sentence: NUMBER, invalid: true },
  // Fails without: "is" to "is not" keeping a row of no value so, with its control.
  { name: 'r9 a number emptied, is not', steps: [added('total'), kind('number'), typed('7'), typed(''), is('not_equals')], sent: [{ field: 'total' }], box: '', sentence: NUMBER, invalid: true },
  // Fails without: "is not" and back to "is" writing no number the box no longer holds.
  { name: 'r9 a number emptied, is not, is', steps: [added('total'), kind('number'), typed('7'), typed(''), is('not_equals'), is('equals')], sent: [{ field: 'total' }], box: '', sentence: NUMBER, invalid: true },
  // Fails without: a number typed into an emptied box written as that number.
  { name: 'r9 a number emptied, 8', steps: [added('total'), kind('number'), typed('7'), typed(''), typed('8')], sent: [{ field: 'total', equals: 8 }], sentence: null, invalid: false },
  // Fails without: a number box typed into what is no number giving none.
  { name: 'r9 a number, then "7x"', steps: [added('total'), kind('number'), typed('7'), typed('7x')], sent: [{ field: 'total' }], box: '7x', sentence: NUMBER, invalid: true },
  // Fails without: a number half typed, "7.", holding no value until its fraction is typed.
  { name: 'r9 a number, then "7."', steps: [added('total'), kind('number'), typed('7'), typed('7.')], sent: [{ field: 'total' }], box: '7.', sentence: NUMBER, invalid: true },
  // Fails without: the fraction typed making the row whole again.
  { name: 'r9 a number, then "7.", then "7.5"', steps: [added('total'), kind('number'), typed('7'), typed('7.'), typed('7.5')], sent: [{ field: 'total', equals: 7.5 }], sentence: null, invalid: false },
  // Fails without: a number of "is one of" emptied by typing sent no more, the others kept.
  { name: 'r9 a stored in [7, 9], the 9 emptied', start: [{ field: 'total', in: [7, 9] }], steps: [valueTyped('')], sent: [{ field: 'total', in: [7] }], sentence: NUMBER, invalid: [true] },
  // Fails without: the one number of "is one of" emptied by typing leaving a list of no value.
  { name: 'r9 a stored in [7], emptied', start: [{ field: 'total', in: [7] }], steps: [valueTyped('')], sent: [{ field: 'total', in: [] }], sentence: NUMBER, invalid: [true] },
  // Fails without: an emptied one number leaving "is one of" no value to carry to "is".
  { name: 'r9 a stored in [7], emptied, is', start: [{ field: 'total', in: [7] }], steps: [valueTyped(''), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: the carry of "is one of" looking at bad, so a value after an emptied first number is not carried to "is".
  { name: 'r9 a stored in [7, 9], the 7 emptied, is', start: [{ field: 'total', in: [7, 9] }], steps: [valueTyped('', 0), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: conditionsToStore writing a row of no value as such when another row is edited, its last 5 not written.
  { name: 'r9 a stored 5 emptied beside a whole one, the whole one edited', start: [{ field: 'total', equals: 5 }, PAID], steps: [typed('', 0), typed('unpaid', 1)], sent: [{ field: 'total' }, { field: 'status', equals: 'unpaid' }], sentence: NUMBER, invalid: [true] },
  // Fails without: a row of no value written as such when the row beside it is removed.
  { name: 'r9 a stored 5 emptied beside a whole one, the whole one removed', start: [{ field: 'total', equals: 5 }, PAID], steps: [typed('', 0), removed(1)], sent: [{ field: 'total' }], sentence: NUMBER, invalid: [true] },
  // Fails without: compared() drawing "is" new and of no value after an emptied number left for "changed".
  { name: 'r9 a number emptied, changed, is', steps: [added('total'), kind('number'), typed('7'), typed(''), is('changed'), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: a switch to Nothing giving a row an emptied number left of no value the value null.
  { name: 'r9 a number emptied, Nothing', steps: [added('total'), kind('number'), typed('7'), typed(''), kind('null')], sent: [{ field: 'total', equals: null }], sentence: null, invalid: false },
  // Fails without: noValue() writing nothing for a row already of no value as more that is no number is typed.
  { name: 'r9 a number, then "7x", then "7xy"', steps: [added('total'), kind('number'), typed('7'), typed('7x'), typed('7xy')], sent: [{ field: 'total' }], box: '7xy', sentence: NUMBER, invalid: true, sends: 4 },
  // Fails without: "is one of" and back to "is" carrying no number the box no longer held.
  { name: 'r9 a number emptied, is one of, is', steps: [added('total'), kind('number'), typed('7'), typed(''), is('in'), is('equals')], sent: [{ field: 'total' }], sentence: TEXT, invalid: true },
  // Fails without: the flags following their rows when the whole row is removed.
  { name: 'r10 a stored half-made row beside a whole one, the whole one removed', start: [{ field: 'status' }, PAID], steps: [removed(1)], sent: [{ field: 'status' }], sentence: TEXT, invalid: [true] },
  // Fails without: chosen() drawing an untouched "is one of" again with no value, its untyped value gone.
  { name: 'r11 is one of, a value never typed, another field chosen', steps: [added('total'), is('in'), valueAdded, field('status')], sent: [{ field: 'status', in: [] }], sentence: null, invalid: false },
]

describe('ConditionsField: every route to a compared value', () => {
  // Fails without: one predicate in ComparedValue for whether its text box holds a value, and "is one of" carrying only a given value.
  it.each(ROUTES)('$name', async (route) => {
    const { root, sent, invalid } = await drawn(route.start, { source: route.source })

    for (const step of route.steps) {
      await step(root)
    }

    expect(route.sent === 'nothing' ? sent : sent.at(-1)).toEqual(route.sent === 'nothing' ? [] : route.sent)
    expect(COMPARE_SENTENCES.filter((sentence) => root.textContent!.includes(sentence))).toEqual(route.sentence === null ? [] : [route.sentence])
    const marked = invalidSentences(root)
    expect(marked).toEqual(route.sentence === null ? [] : [route.sentence])
    expect(Array.isArray(route.invalid) ? invalid : (invalid.at(-1) ?? false)).toEqual(route.invalid)
    if (route.sends !== undefined) {
      expect(sent).toHaveLength(route.sends)
    }
    if (route.box !== undefined) {
      expect(root.querySelectorAll<HTMLInputElement>('input[aria-label="What it is compared with"]')[0]!.value).toBe(route.box)
    }
    if (route.clean === true) {
      expect(sent.filter((setting) => (setting as Record<string, unknown>[]).some((one) => one.equals === '' || (Array.isArray(one.in) && one.in.includes(''))))).toEqual([])
    }
  })
})
