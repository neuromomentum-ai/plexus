import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import {
  boxes,
  button,
  choicesOf,
  choose,
  control,
  describing,
  invalidSentences,
  mountsApps,
  press,
  settle,
  type,
} from '../../testing'
import type { Offered } from '../../values/offered'
import type { Action } from '../../values/shaped'
import ShapedActions from './ShapedActions.vue'

const { mount } = mountsApps()

const TAKE = 'Take one field of each item'
const FIRST = 'Keep the first'
const JOIN = 'Join into one text'
const COUNT = 'Count the items'
const NO_FIELDS = 'The items of this list have no known fields, so a field cannot be chosen.'

const listOf = (type: string, fields?: string[]): Offered => ({
  path: 'input.stories',
  words: 'stories',
  type,
  list: true,
  ...(fields === undefined ? {} : { fields: fields.map((path) => ({ path, type: 'string' })) }),
})

const STORIES = listOf('group', ['title', 'author.name'])

interface Drawn {
  root: HTMLElement
  sent: Action[][]
  invalid: boolean[]
}

async function drawn(
  then: Action[],
  source: Offered | null = STORIES,
  problems: string[] = [],
  at = 'values.a',
): Promise<Drawn> {
  const sent: Action[][] = []
  const invalid: boolean[] = []
  const { root } = mount({
    render: () =>
      h(ShapedActions, {
        id: 'then',
        at,
        then,
        source,
        problems,
        problemsId: 'said',
        onUpdate: (next: Action[]) => sent.push(next),
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  await settle()

  return { root, sent, invalid }
}

const selects = (root: HTMLElement, name: string): HTMLSelectElement[] => [
  ...root.querySelectorAll<HTMLSelectElement>(`select[aria-label="${name}"]`),
]
const kinds = (root: HTMLElement): HTMLSelectElement[] => selects(root, 'Action')
const field = (root: HTMLElement): HTMLSelectElement => selects(root, 'Field')[0]!
/** Whether each choice of a field is marked as refused. */
const marked = (root: HTMLElement): (string | null)[] =>
  selects(root, 'Field').map((select) => select.getAttribute('aria-invalid'))
/** The element each choice of a field is described by. */
const describedBy = (root: HTMLElement): (string | null)[] =>
  selects(root, 'Field').map((select) => select.getAttribute('aria-describedby'))
/** What the server says of a field the items do not have. */
const lacks = (name: string): string =>
  `values.a takes the field ${name}, and the items of input.stories have no field ${name}`
const shownIn = (select: HTMLSelectElement): string => select.selectedOptions[0]!.textContent!.trim()
/** The choices of an action that cannot be chosen. */
const off = (select: HTMLSelectElement): string[] =>
  [...select.options].filter((option) => option.disabled).map((option) => option.textContent!.trim())
const withOf = (root: HTMLElement): HTMLSelectElement => control(root, 'With')
const own = (root: HTMLElement): HTMLInputElement | null => root.querySelector('input[aria-label="Your text"]')

describe('ShapedActions', () => {
  // Fails without: each stored action drawn as its choice with its own control.
  it('draws each action with its control', async () => {
    const { root, sent } = await drawn([{ take: 'author.name' }, { first: 10 }, { join: ', ' }])

    expect(kinds(root).map(shownIn)).toEqual([TAKE, FIRST, JOIN])
    expect(shownIn(field(root))).toBe('author › name')
    expect(boxes(root).map((box) => box.value)).toEqual(['10'])
    expect(shownIn(withOf(root))).toBe('a comma')
    expect(sent).toEqual([])
  })

  // Fails without: a turned choice storing what the new action starts with.
  it('gives a turned action what it starts with', async () => {
    const { root, sent } = await drawn([{ first: 3 }])

    for (const kind of ['take', 'join', 'count', 'first']) {
      await choose(kinds(root)[0]!, kind)
    }

    expect(sent).toEqual([[{ take: 'title' }], [{ join: '\n' }], [{ count: true }], [{ first: 10 }]])
  })

  // Fails without: the chosen field, number and join sent.
  it('sends what is chosen in a control', async () => {
    const { root, sent } = await drawn([{ take: 'title' }, { first: 10 }, { join: '\n' }])

    await choose(field(root), 'author.name')
    await type(boxes(root)[0]!, '3')
    await choose(withOf(root), 'a space')

    expect(sent.at(-1)).toEqual([{ take: 'author.name' }, { first: 3 }, { join: ' ' }])
  })

  // Fails without: a number that is not whole refused, and the fault taken back with the action it stands in.
  it('sends no number that is not whole, and holds no fault of an action that is gone', async () => {
    const { root, sent, invalid } = await drawn([{ first: 10 }])

    await type(boxes(root)[0]!, '2.5')

    expect(invalidSentences(root)).toEqual(['This is not a whole number.'])
    expect(sent).toEqual([])

    await choose(kinds(root)[0]!, 'count')

    expect(invalid).toEqual([true, false])
  })

  // Fails without: a text of your own started empty, sent as typed and still shown as one while it is one of the three.
  it('takes a text of your own, the empty one too', async () => {
    const { root, sent } = await drawn([{ join: '\n' }])

    expect(own(root)).toBeNull()
    await choose(withOf(root), 'a text of your own')
    await type(own(root)!, ' ')
    await type(own(root)!, ' - ')

    expect(own(root)!.value).toBe(' - ')
    expect(sent).toEqual([[{ join: '' }], [{ join: ' ' }], [{ join: ' - ' }]])
  })

  // Fails without: a field taken once in a chain, and what ends a chain offered in its last place alone.
  it('offers a field once, and Join and Count only last', async () => {
    const { root } = await drawn([{ take: 'title' }, { first: 10 }])

    expect(kinds(root).map(choicesOf)).toEqual([
      [TAKE, FIRST],
      [FIRST, JOIN, COUNT],
    ])
  })

  // Fails without: an action added after the last, and none after what ends the chain.
  it('adds an action, and none after Count the items', async () => {
    const { root, sent } = await drawn([])

    await press(root, 'Add an action')
    await press(root, 'Add an action')

    expect(sent).toEqual([[{ take: 'title' }], [{ take: 'title' }, { first: 10 }]])
    expect(document.activeElement).toBe(kinds(root)[1])

    await choose(kinds(root)[1]!, 'count')

    expect(button(root, 'Add an action')).toBeUndefined()
  })

  // Fails without: each Remove named by its action, so that two of them are told apart, the text of a join's own too.
  it('names each Remove by the words of its action', async () => {
    const { root } = await drawn([{ take: 'title' }, { first: 10 }, { join: '' }])
    const removes = [...root.querySelectorAll('button')].filter((one) => one.textContent!.trim() === 'Remove')

    expect(removes.map((one) => one.getAttribute('aria-label'))).toEqual([
      `Remove ${TAKE}: title`,
      `Remove ${FIRST}: 10`,
      `Remove ${JOIN}: ""`,
    ])
  })

  // Fails without: the action taken out, and the focus kept in the chain also where nothing can be added.
  it('removes an action and keeps the focus in the chain', async () => {
    const { root, sent } = await drawn([{ first: 10 }, { count: true }])

    await press(root, 'Remove')

    expect(sent).toEqual([[{ count: true }]])
    expect(document.activeElement).toBe(kinds(root)[0])

    await press(root, 'Remove')

    expect(document.activeElement).toBe(button(root, 'Add an action'))
  })
})

describe('the fields ShapedActions offers', () => {
  // Fails without: a stored field the offered ones lack kept as an option, and marked by no judgement of the form's own.
  it('keeps a stored field that is not offered, unmarked while the server says nothing of it', async () => {
    const { root } = await drawn([{ take: 'heading' }])

    expect(choicesOf(field(root))).toEqual(['title', 'author › name', 'heading'])
    expect(shownIn(field(root))).toBe('heading')
    expect(marked(root)).toEqual([null])
    expect([...field(root).classList]).not.toContain('border-fail')
  })

  // Fails without: the field the server's sentence names marked and still chosen, the mark gone with another field.
  it('marks a field the server says the items do not have', async () => {
    const { root } = await drawn([{ take: 'heading' }], STORIES, [lacks('heading')])

    expect(shownIn(field(root))).toBe('heading')
    expect(marked(root)).toEqual(['true'])
    expect([...field(root).classList]).toContain('border-fail')

    await choose(field(root), 'title')

    expect(marked(root)).toEqual([null])
    expect(off(kinds(root)[0]!)).toEqual([])
  })

  // Fails without: the refused field alone described by the server's sentences.
  it('points a refused field at the sentences that refuse it', async () => {
    const { root } = await drawn([{ take: 'title' }, { take: 'heading' }], STORIES, [lacks('heading')])

    expect(describedBy(root)).toEqual([null, 'said'])
  })

  // Fails without: the whole name of the field read from the sentence, not the beginning of a longer one.
  it('marks the field a sentence names and not one its name begins with', async () => {
    const { root } = await drawn([{ take: 'title' }, { take: 'title.short' }], STORIES, [lacks('title.short')])

    expect(marked(root)).toEqual([null, 'true'])
  })

  // Fails without: the sentence matched from its start, not anywhere in it, where a row's own name holds the words.
  it('marks no field by words that a name in the sentence holds', async () => {
    const at = 'values.a takes the field title, and the items of'
    const problem = `${at} is not a name of a letter or _ and then letters, digits or _`
    const { root } = await drawn([{ take: 'title' }], STORIES, [problem], at)

    expect(marked(root)).toEqual([null])
  })

  // Fails without: a field that is itself a list, so not offered, marked where the server names it.
  it('marks a listed field that is itself a list where the server names it', async () => {
    const source = listOf('group', ['title'])
    const tags = { path: 'tags', type: 'string', list: true } as const
    const { root } = await drawn([{ take: 'tags' }], { ...source, fields: [...source.fields!, tags] }, [lacks('tags')])

    expect(choicesOf(field(root))).toEqual(['title', 'tags'])
    expect(marked(root)).toEqual(['true'])
  })

  // Fails without: taking a field off with no line while nothing says what the source is, a stored one kept unmarked.
  it('turns no action to a field while the source is not known, and says nothing', async () => {
    const { root, sent } = await drawn([{ first: 10 }], null)

    expect(off(kinds(root)[0]!)).toEqual([TAKE])
    await choose(kinds(root)[0]!, 'take')
    expect(sent).toEqual([])
    expect(root.textContent).not.toContain(NO_FIELDS)

    const stored = (await drawn([{ take: 'title' }], null)).root

    expect(off(kinds(stored)[0]!)).toEqual([])
    expect(choicesOf(field(stored))).toEqual(['title'])
    expect(field(stored).getAttribute('aria-invalid')).toBeNull()
    expect(stored.textContent).not.toContain(NO_FIELDS)
  })

  // Fails without: the line said once, under the first action that lists the field, and read with its choice.
  it('says once that the items have no known fields', async () => {
    const { root } = await drawn([{ first: 10 }, { first: 5 }], listOf('string'))

    expect(kinds(root).map(off)).toEqual([[TAKE], [TAKE]])
    expect(kinds(root).map((select) => describing(root, select))).toEqual([NO_FIELDS, ''])
    expect(root.textContent!.split(NO_FIELDS)).toHaveLength(2)
  })

  // Fails without: a stored field kept over a list of plain values, unmarked, under the line that no field is known.
  it('keeps a stored field over a list with no known fields', async () => {
    const { root } = await drawn([{ take: 'title' }], listOf('string'))

    expect(choicesOf(field(root))).toEqual(['title'])
    expect(marked(root)).toEqual([null])
    expect(describing(root, kinds(root)[0]!)).toBe(NO_FIELDS)
  })

  // Fails without: the action added over a list with no known fields being one that can be done.
  it('adds Keep the first where no field is known', async () => {
    const { root, sent } = await drawn([], listOf('any'))

    await press(root, 'Add an action')

    expect(sent).toEqual([[{ first: 10 }]])
  })
})
