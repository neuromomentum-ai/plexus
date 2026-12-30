import { beforeAll, describe, expect, it } from 'vitest'
import { h, reactive, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import { nodeOfType } from '../../graph/testing'
import {
  boxes,
  choicesOf,
  choose,
  control,
  describing,
  invalidSentences,
  mountsApps,
  press,
  settle,
  type,
  words,
} from '../../testing'
import type { Field, Given } from '../../types'
import { stubLayout } from '../../values/fixture'
import ShapedField from './ShapedField.vue'
import { provideUnsent, type Unsent } from './unsent'

const VALUES: Field = { key: 'values', label: 'Values', kind: 'shaped' }
const STORIES = 'nodes.pick.stories'
const DAY = 'nodes.pick.day'
const GONE = `reads ${STORIES}, and pick gives no stories`

/** A step that gives a list and a text, then the Transform whose values are drawn. */
const graphOf = (gives: Given[] | null = null): Graph => ({
  nodes: [
    nodeOfType('start', 'trigger.manual', { trigger: true }),
    nodeOfType('pick', 'agent', {
      gives: [
        { path: 'stories', type: 'group', list: true, fields: [{ path: 'title', type: 'string' }] },
        { path: 'day', type: 'string' },
      ],
    }),
    nodeOfType('reshape', 'transform', { gives }),
  ],
  edges: [
    { from: 'start', port: 'out', to: 'pick' },
    { from: 'pick', port: 'out', to: 'reshape' },
  ],
})

const EACH = [
  { name: 'titles', from: { path: STORIES }, then: [{ take: 'title' }, { first: 10 }] },
  { name: 'headline', from: 'Top news' },
  { name: 'language', from: { value: 'lt' } },
]

beforeAll(() => {
  stubLayout()
})

const { mount, unmount } = mountsApps()

interface Drawn {
  root: HTMLElement
  sent: unknown[]
  invalid: boolean[]
}

async function drawn(
  value: unknown,
  more: { problems?: string[]; gives?: Given[]; unsent?: Unsent } = {},
): Promise<Drawn> {
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  const unsent = ref(more.unsent ?? new Map())
  const { root } = mount({
    setup: () => {
      provideUnsent(unsent)

      return () =>
        h(ShapedField, {
          field: VALUES,
          value: held.value,
          id: 'values',
          describedBy: '',
          nodeId: 'reshape',
          help: null,
          changed: null,
          graph: graphOf(more.gives),
          problems: more.problems ?? [],
          onUpdate: (next: unknown) => {
            sent.push(next)
            held.value = next
          },
          onInvalid: (is: boolean) => invalid.push(is),
        })
    },
  })
  await settle()

  return { root, sent, invalid }
}

const rows = (root: HTMLElement): HTMLElement[] => [...root.querySelectorAll<HTMLElement>('fieldset')]
const names = (root: HTMLElement): HTMLInputElement[] => rows(root).map((row) => control(row, 'Name'))
const kindIn = (row: HTMLElement): HTMLSelectElement => row.querySelector('select[aria-label="Kind"]')!
const fixedIn = (row: HTMLElement): HTMLInputElement => row.querySelector('input[aria-label="Value"]')!
const shownIn = (select: HTMLSelectElement): string => select.selectedOptions[0]!.textContent!.trim()
/** The line `Gives …` of each row; empty where it has none. */
const given = (root: HTMLElement): string[] =>
  rows(root).map((row) => words([...row.querySelectorAll('p')].find((line) => words(line).startsWith('Gives '))))

async function chooseValue(row: HTMLElement, value: string): Promise<void> {
  row.querySelector<HTMLElement>('[aria-haspopup]')!.click()
  await settle()
  ;[...document.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => words(one).startsWith(value))!.click()
  await settle()
}

describe('ShapedField', () => {
  // Fails without: a row of each kind drawn from what is stored, and stored the same when another row changes.
  it('draws a row of each kind and stores the others as they were', async () => {
    const { root, sent } = await drawn(EACH)

    expect(names(root).map((box) => box.value)).toEqual(['titles', 'headline', 'language'])
    expect(rows(root).map((row) => shownIn(kindIn(row)))).toEqual([
      'A value from an earlier step',
      'A text',
      'A fixed value',
    ])
    expect(rows(root)[0]!.querySelector('[data-path]')!.getAttribute('data-path')).toBe(STORIES)
    expect(rows(root)[0]!.querySelectorAll('select[aria-label="Action"]')).toHaveLength(2)
    expect(rows(root)[1]!.querySelector('[role=textbox]')!.textContent).toContain('Top news')
    expect(fixedIn(rows(root)[2]!).value).toBe('lt')
    expect(sent).toEqual([])

    await type(names(root)[2]!, 'speech')

    expect(sent).toEqual([[EACH[0], EACH[1], { name: 'speech', from: { value: 'lt' } }]])
  })

  // Fails without: a new row that asks for a value of an earlier step, stored once it has a name.
  it('stores a new row once it has a name', async () => {
    const { root, sent } = await drawn(undefined)

    await press(root, 'Add a value')

    expect(document.activeElement).toBe(names(root)[0])
    expect(choicesOf(kindIn(root))).toEqual(['A value from an earlier step', 'A text', 'A fixed value'])
    expect(shownIn(kindIn(root))).toBe('A value from an earlier step')
    expect(root.textContent).toContain('Choose a value')
    expect(root.textContent).not.toContain('Then')

    await chooseValue(root, 'day')

    expect(sent).toEqual([undefined])
    await type(names(root)[0]!, 'day')

    expect(sent.at(-1)).toEqual([{ name: 'day', from: { path: DAY } }])
  })

  // Fails without: the actions offered under a list and stored with it, and left out once the last is removed.
  it('stores the actions of a chosen list, and no empty list of them', async () => {
    const { root, sent } = await drawn([{ name: 'a', from: { path: DAY } }])

    expect(root.textContent).not.toContain('Then')
    await chooseValue(root, 'stories')
    await press(root, 'Add an action')

    expect(sent.at(-1)).toEqual([{ name: 'a', from: { path: STORIES }, then: [{ take: 'title' }] }])
    await press(root, 'Remove')

    expect(sent.at(-1)).toEqual([{ name: 'a', from: { path: STORIES } }])
  })

  // Fails without: stored actions of null read as none, to which one can be added.
  it('draws actions stored as null as none', async () => {
    const { root, sent } = await drawn([{ name: 'a', from: { path: STORIES }, then: null }])

    await press(root, 'Add an action')

    expect(sent).toEqual([[{ name: 'a', from: { path: STORIES }, then: [{ take: 'title' }] }]])
  })

  // Fails without: only the chosen kind stored, and what a kind held put back when it is chosen again.
  it('stores the chosen kind alone and gives back what a kind held', async () => {
    const { root, sent } = await drawn([EACH[0]])

    await choose(kindIn(root), 'text')
    await choose(kindIn(root), 'fixed')
    await choose(kindIn(root), 'path')

    expect(sent).toEqual([[{ name: 'titles', from: '' }], [{ name: 'titles', from: { value: '' } }], [EACH[0]]])
    expect(root.querySelectorAll('select[aria-label="Action"]')).toHaveLength(2)
  })

  // Fails without: an emptied fixed text stored as the empty text.
  it('keeps a fixed text that is emptied as a value', async () => {
    const { root, sent } = await drawn([EACH[2]])

    await type(fixedIn(root), '')

    expect(sent).toEqual([[{ name: 'language', from: { value: '' } }]])
    expect(root.querySelector('[role=alert]')).toBeNull()
  })

  // Fails without: a fixed number that is none said and not sent, its fault gone with the kind it was typed in.
  it('keeps the stored number while what is typed is none', async () => {
    const { root, sent, invalid } = await drawn([{ name: 'most', from: { value: 5 } }])

    await type(fixedIn(root), 'five')

    expect(invalidSentences(root)).toEqual(['This is not a number.'])
    expect(sent).toEqual([])

    await choose(kindIn(root), 'text')

    expect(invalid).toEqual([true, false])
  })

  // Fails without: the second of two rows of one name refused, and both kept through a form drawn anew.
  it('stores the first of two rows of one name, and keeps both when drawn anew', async () => {
    const unsent: Unsent = new Map()
    const { root, sent, invalid } = await drawn(EACH, { unsent })

    await type(names(root)[1]!, 'titles')

    expect(sent).toEqual([[EACH[0], EACH[2]]])
    expect(invalid).toEqual([true])
    unmount()
    document.body.innerHTML = ''
    const again = await drawn(sent[0], { unsent })

    expect(names(again.root).map((box) => box.value)).toEqual(['titles', 'titles', 'language'])
    expect(again.root.textContent).toContain('Two values are named titles.')
    expect(again.invalid).toEqual([true])
  })

  // Fails without: what a box of a row holds and cannot send found again by the row's place.
  it('keeps a text a box cannot send when drawn anew', async () => {
    const unsent: Unsent = new Map()
    const { root } = await drawn(EACH, { unsent })

    await press(root, 'Remove')
    await press(root, 'Add an action')
    await type(boxes(rows(root)[0]!).find((box) => box.type === 'number')!, '2.5')
    unmount()
    document.body.innerHTML = ''
    const stored = { name: 'titles', from: { path: STORIES }, then: [{ first: 10 }, { first: 10 }] }
    const again = await drawn([stored], { unsent })

    expect(invalidSentences(again.root)).toEqual(['This is not a whole number.'])
    expect(again.invalid).toEqual([true])
  })

  // Fails without: the texts of two rows each found again under its row's new place once a row above them is gone.
  it('leaves each text with its own row when a row above them is removed', async () => {
    const unsent: Unsent = new Map()
    const stored = ['a', 'b', 'c'].map((name, at) => ({ name, from: { value: at } }))
    const { root, sent } = await drawn(stored, { unsent })

    await type(fixedIn(rows(root)[1]!), 'one')
    await type(fixedIn(rows(root)[2]!), 'two')
    await press(root, 'Remove')
    unmount()
    document.body.innerHTML = ''
    const again = await drawn(sent.at(-1), { unsent })

    expect(rows(again.root).map((row) => fixedIn(row).value)).toEqual(['one', 'two'])
  })

  // Fails without: the fault of a removed row gone with it.
  it('holds no fault of a row that is removed', async () => {
    const { root, invalid } = await drawn([{ name: 'most', from: { value: 5 } }])

    await type(fixedIn(root), 'five')
    await press(root, 'Remove')

    expect(invalid).toEqual([true, false])
  })
})

describe('what ShapedField says of a value', () => {
  // Fails without: the sentence of a gone source under the choice, the choice marked and the actions still drawn.
  it('says that a source is gone and keeps its actions', async () => {
    const { root } = await drawn([EACH[0], EACH[1]], { problems: [GONE] })
    const choice = root.querySelector<HTMLElement>('[aria-haspopup]')!

    expect([...choice.classList]).toContain('border-fail')
    expect(describing(root, choice)).toContain('titles reads pick › stories, and pick gives no stories')
    expect(root.querySelectorAll('[role=alert]')).toHaveLength(1)
    expect(root.textContent).toContain('Then')
  })

  // Fails without: actions kept and shown when their value is taken out.
  it('keeps the actions of a value that is taken out', async () => {
    const { root, sent } = await drawn([EACH[0]])

    root.querySelector<HTMLElement>('[aria-label^="Remove pick"]')!.click()
    await settle()

    expect(sent).toEqual([[{ ...EACH[0], from: { path: '' } }]])
    expect(root.textContent).toContain('Then')
  })

  // Fails without: the row a sentence names marked at its field and described by it, and no other row that takes the same field.
  it('marks a taken field in the row the server names', async () => {
    const lacks = `values.b takes the field heading, and the items of ${STORIES} have no field heading`
    const stored = ['a', 'b'].map((name) => ({ name, from: { path: STORIES }, then: [{ take: 'heading' }] }))
    const { root } = await drawn(stored, { problems: [lacks] })

    const fields = rows(root).map((row) => row.querySelector('select[aria-label="Field"]')!)

    expect(fields.map((field) => field.getAttribute('aria-invalid'))).toEqual([null, 'true'])
    expect(fields.map((field) => describing(root, field))).toEqual(['', lacks])
  })

  // Fails without: the focus given to the choice when the last action goes and its group with it.
  it('gives the focus to the choice when the last action of a gone source is removed', async () => {
    const { root } = await drawn([{ name: 'count', from: { path: 'nodes.pick.none' }, then: [{ count: true }] }])

    await press(root, 'Remove')

    expect(root.textContent).not.toContain('Then')
    expect(document.activeElement).toBe(root.querySelector('[aria-haspopup]'))
  })

  // Fails without: a value not chosen yet drawn as a choice, its sentence under the name.
  it('draws a value not chosen yet as a choice', async () => {
    const sentence = 'values.titles has no value chosen'
    const { root } = await drawn([{ name: 'titles', from: { path: '' } }], { problems: [sentence] })

    expect(root.textContent).toContain('Choose a value')
    expect(describing(root, names(root)[0]!)).toBe(sentence)
  })

  // Fails without: a value rows cannot draw shown as stored with what the server says of it, never drawn in part.
  it('shows a stored value it cannot draw as stored', async () => {
    const wrong = 'values.a has an action out of place'
    const stored = { name: 'a', from: { path: DAY }, then: [{ count: true }, { first: 1 }] }
    const { root, sent } = await drawn([stored], { problems: [wrong, GONE] })

    expect(root.querySelector('input, select')).toBeNull()
    expect(root.textContent).toContain(wrong)
    expect(root.textContent).not.toContain(GONE)
    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
  })

  // Fails without: the type the check says a row gives, by its name, and no line where it says none.
  it('says what a value gives where the check says it', async () => {
    const named = ['titles', 'count', 'open', 'odd', 'all', 'unknown', 'error', 'titles']
    const { root } = await drawn(named.map((name) => ({ name, from: { value: 'x' } })), {
      gives: [
        { path: 'titles', type: 'string', list: true },
        { path: 'count', type: 'integer' },
        { path: 'open', type: 'boolean' },
        { path: 'odd', type: 'any' },
        { path: 'all', type: 'any', list: true },
        { path: 'error', type: 'string', added: true },
      ],
    })

    expect(given(root)).toEqual([
      'Gives a list of texts.',
      'Gives a whole number.',
      'Gives yes or no.',
      '',
      'Gives a list.',
      '',
      '',
      '',
    ])
  })
})
