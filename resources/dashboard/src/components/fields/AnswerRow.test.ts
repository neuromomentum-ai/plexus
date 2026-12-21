import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, shallowReactive, type App } from 'vue'
import newsFile from '../../../../../tests/fixtures/forms/news-answer.json?raw'
import { faults, listed, newField, type AnswerField } from './answer'
import AnswerRow, { rowsOf, type Row } from './AnswerRow.vue'

const news = JSON.parse(newsFile) as { schema: unknown }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const fieldOf = (made: Partial<AnswerField>): AnswerField => ({ ...newField(), ...made })
const rowOf = (made: Partial<AnswerField>): Row => rowsOf([fieldOf(made)])[0]!

/** A row as a level of the answer holds it: what it sends becomes the field it is given, its faults read again from it. */
async function shown(field: Row, level = 1, more: { first?: boolean; last?: boolean; disabled?: boolean } = {}): Promise<{ root: HTMLElement; sent: Row[]; moves: number[]; removed: number }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = shallowReactive({ field })
  const sent: Row[] = []
  const moves: number[] = []
  const result = { root, sent, moves, removed: 0 }
  app = createApp({
    render: () =>
      h(AnswerRow, {
        field: held.field,
        id: 'output',
        level,
        path: [],
        first: more.first ?? true,
        last: more.last ?? true,
        faults: faults([held.field]),
        disabled: more.disabled,
        onUpdate: (next: Row) => {
          sent.push(next)
          held.field = next
        },
        onMove: (by: number) => moves.push(by),
        onRemove: () => (result.removed += 1),
      }),
  })
  app.mount(root)
  await nextTick()

  return result
}

const buttons = (root: ParentNode, name: string): HTMLButtonElement[] =>
  [...root.querySelectorAll('button')].filter((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)
const button = (root: ParentNode, name: string): HTMLButtonElement => buttons(root, name)[0]!
const labelled = <T extends HTMLElement = HTMLInputElement>(root: HTMLElement, label: string): T[] =>
  [...root.querySelectorAll('label')].filter((one) => one.textContent?.trim() === label).map((one) => root.querySelector<T>(`[id="${one.htmlFor}"]`)!)
const legends = (root: HTMLElement): string[] => [...root.querySelectorAll('legend')].map((one) => one.textContent!.trim())
const optionsOf = (select: HTMLSelectElement): string[] => [...select.options].map((one) => one.textContent!.trim())

async function type(box: HTMLInputElement | HTMLTextAreaElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

async function press(root: ParentNode, name: string): Promise<void> {
  button(root, name).click()
  await nextTick()
  await nextTick()
}

describe('AnswerRow', () => {
  // Fails without: a text's row drawing its name, type, Required, What it is, One of as rows with its note, and its buttons.
  it('draws a text with its name, type, what it is and One of', async () => {
    const { root } = await shown(rowOf({ name: 'kind', what: 'Which of the three.', values: ['answer', 'decline'] }))

    expect(legends(root)).toEqual(['kind'])
    expect(labelled(root, 'Name')[0]!.value).toBe('kind')
    expect(labelled<HTMLSelectElement>(root, 'Type')[0]!.value).toBe('string')
    expect(labelled(root, 'Required')[0]!.checked).toBe(true)
    expect(labelled<HTMLTextAreaElement>(root, 'What it is')[0]!.value).toBe('Which of the three.')
    expect([...root.querySelectorAll<HTMLInputElement>('[role="group"][aria-label="One of"] input')].map((box) => box.value)).toEqual(['answer', 'decline'])
    expect(root.textContent).toContain('With none, any text.')
    expect([...root.querySelectorAll('button')].map((one) => one.getAttribute('aria-label') ?? one.textContent!.trim())).toEqual(['Remove answer from kind', 'Remove decline from kind', 'Add a value to kind', 'Move up kind', 'Move down kind', 'Remove kind'])
  })

  // Fails without: the legend of a field with no name, and the order buttons on a required field alone.
  it('says New field of one with no name, and has no order buttons where it is not required', async () => {
    const { root } = await shown(rowOf({ required: false }))

    expect(legends(root)).toEqual(['New field'])
    expect(buttons(root, 'Move up this field')).toEqual([])
    expect(button(root, 'Remove this field')).toBeDefined()
  })

  // Fails without: the order buttons said off at the ends of the required.
  it('turns Move up off on the first and Move down on the last', async () => {
    const { root } = await shown(rowOf({ name: 'kind' }), 1, { first: true, last: false })

    expect(button(root, 'Move up kind').getAttribute('aria-disabled')).toBe('true')
    expect(button(root, 'Move down kind').getAttribute('aria-disabled')).toBeNull()
  })

  // Fails without: One of on a number and a whole number with their notes, and none on a type that holds no values.
  it.each([
    ['number', 'With none, any number.'],
    ['integer', 'With none, any whole number.'],
  ] as const)('draws One of on a %s with its note', async (kind, note) => {
    const { root } = await shown(rowOf({ name: 'fit', type: kind, values: ['1'] }))

    expect(root.querySelector('[role="group"][aria-label="One of"]')).not.toBeNull()
    expect(root.textContent).toContain(note)
  })

  // Fails without: One of left out of a type that holds no values.
  it.each(['boolean', 'string[]', 'number[]', 'integer[]', 'boolean[]'] as const)('draws no One of on %s', async (kind) => {
    const { root } = await shown(rowOf({ name: 'x', type: kind }))

    expect(legends(root)).toEqual(['x'])
    expect(root.querySelector('[role="group"][aria-label="One of"]')).toBeNull()
    expect(root.textContent).not.toContain('With none')
  })

  // Fails without: a row of a number's One of that is no number said under its box, the right sentence for each type.
  it.each([
    ['number', 'abc', 'This is not a number.'],
    ['integer', '1.5', 'This is not a whole number.'],
  ] as const)('says under a row of a %s that %s is not one', async (kind, text, sentence) => {
    const { root } = await shown(rowOf({ name: 'fit', type: kind, values: ['1', text] }))
    const bad = root.querySelectorAll<HTMLInputElement>('[role="group"][aria-label="One of"] input')[1]!

    expect(bad.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(bad.getAttribute('aria-describedby')!)?.textContent?.trim()).toBe(sentence)
    expect(root.textContent?.split(sentence)).toHaveLength(2)
  })

  // Fails without: an empty row of a number's One of sent as typed, so the answer can wait on it.
  it('sends an empty row of a number', async () => {
    const { root, sent } = await shown(rowOf({ name: 'fit', type: 'integer', values: ['1'] }))

    await press(root, 'Add a value to fit')

    expect(sent.at(-1)!.values).toEqual(['1', ''])
    expect(root.textContent).toContain('This is not a whole number.')
  })

  // Fails without: the types a level offers, neither kind of group on the third, with what a group holds said beside it.
  it('offers both kinds of group on the second level and neither on the third', async () => {
    const second = await shown(rowOf({ name: 'x', type: 'boolean' }), 2)
    const offered = optionsOf(labelled<HTMLSelectElement>(second.root, 'Type')[0]!)

    expect(offered).toEqual(['Text', 'Number', 'Whole number', 'Yes or no', 'List of texts', 'List of numbers', 'List of whole numbers', 'List of yes or no', 'Group of fields (fields of its own)', "List of groups (items that each hold the group's fields)"])
    app!.unmount()
    app = null

    const third = await shown(rowOf({ name: 'x' }), 3)

    expect(optionsOf(labelled<HTMLSelectElement>(third.root, 'Type')[0]!)).toEqual(offered.slice(0, 8))
  })

  // Fails without: the chosen group said in the box by its type's words alone.
  it('says the chosen group by its words alone', async () => {
    const { root } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title' })] }))
    const select = labelled<HTMLSelectElement>(root, 'Type')[0]!

    expect(select.selectedOptions[0]!.textContent!.trim()).toBe('Group of fields')
  })

  // Fails without: a group's fields drawn as rows of the next level under Its fields, with a button that adds one to it.
  it('draws a group with its fields under Its fields, and a list of groups under The fields of each item', async () => {
    const { root } = await shown(rowOf({ name: 'items', type: 'group[]', fields: [fieldOf({ name: 'link' }), fieldOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title' })] })] }))

    expect(legends(root)).toEqual(['items', 'link', 'en', 'title'])
    expect(root.textContent).toContain('The fields of each item')
    expect(root.textContent).toContain('Its fields')
    expect(buttons(root, 'Add a field to items')).toHaveLength(1)
    expect(buttons(root, 'Add a field to en')).toHaveLength(1)
    expect(button(root, 'Remove items › en › title')).toBeDefined()
    expect(optionsOf(labelled<HTMLSelectElement>(root, 'Type')[3]!)).toHaveLength(8)
  })

  // Fails without: each edit of the row sent as the field it makes.
  it('sends the name, the type, what it is and Required as typed', async () => {
    const { root, sent } = await shown(rowOf({ name: 'kind', what: 'Its kind.', values: ['a'] }))

    await type(labelled(root, 'Name')[0]!, 'tone')
    expect(sent.at(-1)!.name).toBe('tone')

    await type(labelled<HTMLTextAreaElement>(root, 'What it is')[0]!, 'Its tone.')
    expect(sent.at(-1)!.what).toBe('Its tone.')

    const box = labelled(root, 'Required')[0]!
    box.checked = false
    box.dispatchEvent(new Event('change'))
    await nextTick()
    expect(sent.at(-1)!.required).toBe(false)

    const select = labelled<HTMLSelectElement>(root, 'Type')[0]!
    select.value = 'boolean'
    select.dispatchEvent(new Event('change'))
    await nextTick()
    expect(sent.at(-1)).toMatchObject({ type: 'boolean', values: [], name: 'tone', what: 'Its tone.', key: sent[0]!.key })
  })

  // Fails without: "What it is" as high as its lines.
  it('grows What it is with its lines', async () => {
    const { root } = await shown(rowOf({ name: 'kind', what: 'One.\nTwo.\nThree.' }))

    expect(labelled<HTMLTextAreaElement>(root, 'What it is')[0]!.rows).toBe(3)
  })

  // Fails without: Move and Remove said to the level that holds the row.
  it('asks its level to move it and to remove it', async () => {
    const held = await shown(rowOf({ name: 'kind' }), 1, { first: false, last: false })

    button(held.root, 'Move up kind').click()
    button(held.root, 'Move down kind').click()
    button(held.root, 'Remove kind').click()
    await nextTick()

    expect(held.moves).toEqual([-1, 1])
    expect(held.removed).toBe(1)
  })

  // Fails without: a field added to a group after its required fields, with focus on its name.
  it('adds a field to a group after its required ones and puts the focus on its name', async () => {
    const { root, sent } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title' }), fieldOf({ name: 'note', required: false })] }))

    await press(root, 'Add a field to en')

    expect(sent.at(-1)!.fields.map((one) => one.name)).toEqual(['title', '', 'note'])
    expect(document.activeElement).toBe(labelled(root, 'Name')[2])
  })

  // Fails without: a field of a group made optional going among the others by name, the focus kept on its box.
  it('moves a field of a group among the others once it is not required', async () => {
    const { root, sent } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title' }), fieldOf({ name: 'text' }), fieldOf({ name: 'a', required: false })] }))
    const box = labelled(root, 'Required')[1]!

    box.focus()
    box.checked = false
    box.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()

    expect(sent.at(-1)!.fields.map((one) => [one.name, one.required])).toEqual([['text', true], ['a', false], ['title', false]])
    expect(document.activeElement).toBe(labelled(root, 'Required')[3])
  })

  // Fails without: a field of a group moved among the required, the focus following its button.
  it('moves a field of a group and keeps the focus on its button', async () => {
    const { root, sent } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title' }), fieldOf({ name: 'text' })] }))

    await press(root, 'Move down en › title')

    expect(sent.at(-1)!.fields.map((one) => one.name)).toEqual(['text', 'title'])
    expect(document.activeElement).toBe(button(root, 'Move down en › title'))
  })

  // Fails without: a field of a group removed, the focus going to the button that adds one to the group.
  it('removes a field of a group and puts the focus on its adding button', async () => {
    const { root, sent } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title' }), fieldOf({ name: 'text' })] }))

    await press(root, 'Remove en › title')

    expect(sent.at(-1)!.fields.map((one) => one.name)).toEqual(['text'])
    expect(document.activeElement).toBe(button(root, 'Add a field to en'))
  })

  // Fails without: a row's faults said in it, the name box marked where the name is at fault.
  it('says the faults of a field in its row', async () => {
    const { root } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: '' }), fieldOf({ name: 'g', type: 'group' })] }))
    const [group, unnamed, inner] = labelled(root, 'Name')

    expect(group!.getAttribute('aria-invalid')).toBeNull()
    expect(unnamed!.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(unnamed!.getAttribute('aria-describedby')!)?.textContent?.trim()).toBe('A field needs a name.')
    expect(inner!.getAttribute('aria-invalid')).toBeNull()
    expect(document.getElementById(button(root, 'Add a field to g').getAttribute('aria-describedby')!)?.textContent?.trim()).toBe('g is a group and needs a field.')
  })

  // Fails without: an empty What it is and an empty One of folded behind their buttons at the row's foot.
  it.each([
    ['a text', 'string', ['Add what it is kind', 'Add values kind', 'Move up kind', 'Move down kind', 'Remove kind']],
    ['a whole number', 'integer', ['Add what it is kind', 'Add values kind', 'Move up kind', 'Move down kind', 'Remove kind']],
    ['yes or no', 'boolean', ['Add what it is kind', 'Move up kind', 'Move down kind', 'Remove kind']],
    ['a list of texts', 'string[]', ['Add what it is kind', 'Move up kind', 'Move down kind', 'Remove kind']],
  ] as const)('folds an empty What it is and One of of %s', async (_name, kind, named) => {
    const { root } = await shown(rowOf({ name: 'kind', type: kind }))

    expect(legends(root)).toEqual(['kind'])
    expect(labelled(root, 'What it is')).toEqual([])
    expect(root.querySelector('[role="group"][aria-label="One of"]')).toBeNull()
    expect([...root.querySelectorAll('button')].map((one) => one.getAttribute('aria-label') ?? one.textContent!.trim())).toEqual(named)
    expect(buttons(root, 'Add values kind').map((one) => one.textContent!.trim())).toEqual(named.length === 5 ? ['Add values'] : [])
  })

  // Fails without: What it is opened by its button with the focus in it, sending nothing, and left open once emptied.
  it('opens What it is with the focus in it, and keeps it open when it is emptied', async () => {
    const { root, sent } = await shown(rowOf({ name: 'kind' }))

    await press(root, 'Add what it is kind')
    const area = labelled<HTMLTextAreaElement>(root, 'What it is')[0]!

    expect(document.activeElement).toBe(area)
    expect(sent).toEqual([])
    expect(buttons(root, 'Add what it is kind')).toEqual([])

    await type(area, 'A kind.')
    await type(labelled<HTMLTextAreaElement>(root, 'What it is')[0]!, '')
    expect(sent.at(-1)!.what).toBe('')
    expect(labelled(root, 'What it is')).toHaveLength(1)
  })

  // Fails without: One of opened by its button with a first box, the focus in it, and left open once its value goes.
  it('opens One of with the focus on its first value, and keeps it open when the value goes', async () => {
    const { root, sent } = await shown(rowOf({ name: 'kind' }))

    await press(root, 'Add values kind')
    const box = root.querySelector<HTMLInputElement>('[role="group"][aria-label="One of"] input')!

    expect(document.activeElement).toBe(box)
    expect(sent).toEqual([])
    expect(buttons(root, 'Add values kind')).toEqual([])

    await type(box, 'answer')
    await press(root, 'Remove answer from kind')
    expect(root.querySelector('[role="group"][aria-label="One of"]')).not.toBeNull()
    expect(document.activeElement).toBe(button(root, 'Add a value to kind'))
  })

  // Fails without: Add what it is and Add values on a line of their own, above the line of Move up, Move down and Remove.
  it('draws the folded buttons on a line of their own above the Move line', async () => {
    const { root } = await shown(rowOf({ name: 'kind', type: 'integer', required: true }))
    const what = button(root, 'Add what it is kind')
    const values = button(root, 'Add values kind')
    const up = button(root, 'Move up kind')

    expect(values.parentElement).toBe(what.parentElement)
    expect(what.parentElement).not.toBe(up.parentElement)
    expect(what.parentElement!.nextElementSibling).toBe(up.parentElement)
    expect(button(root, 'Remove kind').parentElement).toBe(up.parentElement)
  })

  // Fails without: an empty line drawn above the Move line when neither Add what it is nor Add values is shown.
  it('draws no folded line when it holds no button', async () => {
    const { root } = await shown(rowOf({ name: 'count', type: 'boolean', what: 'How many.' }))

    expect(root.querySelectorAll('.flex-wrap')).toHaveLength(1)
    expect(buttons(root, 'Add what it is count')).toEqual([])
  })

  // Fails without: every button of a nested row named by the field's path, so the news answer has no two of one name.
  it('names every button of a nested row by its path', async () => {
    const answer = listed(news.schema) as { fields: AnswerField[] }
    const { root } = await shown(rowsOf(answer.fields)[0]!)
    const named = [...root.querySelectorAll('button')].map((one) => one.getAttribute('aria-label') ?? one.textContent!.trim())

    expect(named).toContain('Add what it is items › en › title')
    expect(named).toContain('Add values items › lt › text')
    expect(new Set(named).size).toBe(named.length)
  })

  // Fails without: every control of a row off while it may not be edited.
  it('turns every control off while disabled', async () => {
    const { root } = await shown(rowOf({ name: 'en', type: 'group', fields: [fieldOf({ name: 'title', values: ['a'] })] }), 1, { disabled: true })

    expect(root.querySelectorAll('input, select, textarea, button').length).toBeGreaterThan(10)
    expect([...root.querySelectorAll<HTMLInputElement | HTMLButtonElement>('input, select, textarea, button')].filter((control) => !control.disabled && control.getAttribute('aria-disabled') !== 'true')).toEqual([])
  })
})
