import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import RowsField from './RowsField.vue'

const CONTEXT: OptionContext = { registry: null, knowledge: [], skills: [], graph: { nodes: [] } }

const ADDRESSES: Field = {
  key: 'addresses',
  label: 'Addresses',
  kind: 'rows',
  add: 'Add an address',
  fields: [
    { key: 'to', label: 'To', kind: 'text' },
    { key: 'for', label: 'Wait for', kind: 'duration', required: true },
  ],
}
const PLAIN: Field = { key: 'steps', label: 'Steps', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'text' }] }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown, field: Field = ADDRESSES, readOnly = false): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(RowsField, {
        field,
        value: held.value,
        id: 'addresses',
        describedBy: '',
        context: CONTEXT,
        readOnly,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, invalid }
}

/** The controls a label names, a row each. */
const controls = (root: HTMLElement, label: string): HTMLInputElement[] =>
  [...root.querySelectorAll('label')].filter((one) => one.textContent?.trim() === label).map((one) => document.getElementById(one.htmlFor) as HTMLInputElement)

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

const press = async (root: HTMLElement, name: string): Promise<void> => {
  ;[...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)!.click()
  await nextTick()
}

const A = { to: 'a@example.com', for: '1 hours' }
const B = { to: 'b@example.com', for: '2 days' }

describe('RowsField', () => {
  // Fails without: an item a row, each control tied to its own label, and an edit sent as the list with every other item as stored.
  it('draws an item a row and sends the list as a row changes', async () => {
    const { root, sent } = await drawn([A, B])
    const boxes = controls(root, 'To')

    expect(boxes.map((box) => box.value)).toEqual(['a@example.com', 'b@example.com'])
    expect(new Set(boxes.map((box) => box.id)).size).toBe(2)

    await type(boxes[1]!, 'c@example.com')
    expect(sent).toEqual([[A, { ...B, to: 'c@example.com' }]])
  })

  // Fails without: a row removed by its own button, said by its place, the focus on the adding button after.
  it('removes a row by its own button', async () => {
    const { root, sent } = await drawn([A, B])

    await press(root, 'Remove item 1 of Addresses')
    await nextTick()
    expect(sent).toEqual([[B]])
    expect(document.activeElement?.textContent?.trim()).toBe('Add an address')
  })

  // Fails without: a new row sent only once it holds a value.
  it('adds a row in its own words, and sends it once it holds a value', async () => {
    const { root, sent } = await drawn([A])

    await press(root, 'Add an address')
    expect(controls(root, 'To')).toHaveLength(2)
    expect(sent).toEqual([])

    await type(controls(root, 'To')[1]!, 'd@example.com')
    expect(sent).toEqual([[A, { to: 'd@example.com' }]])
  })

  // Fails without: "Add an item" where the field names no words of its own.
  it('says "Add an item" where the field names no words', async () => {
    const { root } = await drawn(undefined, PLAIN)

    await press(root, 'Add an item')
    expect(controls(root, 'To')).toHaveLength(1)
  })

  // Fails without: an empty stored item, which arrives as [], written back as stored when another row changes.
  it('writes an untouched empty item back as stored', async () => {
    const { root, sent } = await drawn([[], { to: 'x' }], PLAIN)

    await type(controls(root, 'To')[1]!, 'y')
    expect(sent).toEqual([[[], { to: 'y' }]])
  })

  // Fails without: the faults of its rows reported as one, and ended when the row at fault is removed.
  it('reports a fault of a row, and ends it when the row goes', async () => {
    const { root, invalid } = await drawn([A, { to: 'b@example.com' }])

    expect(invalid).toEqual([true])
    await press(root, 'Remove item 2 of Addresses')
    expect(invalid).toEqual([true, false])
  })

  // Fails without: a stored value that is no list of objects shown as stored, never drawn as rows.
  it.each([['x'], [['a']], [{ to: 'a' }]])('shows %j as stored, and empties it when started with rows', async (value) => {
    const { root, sent } = await drawn(value, PLAIN)

    expect(root.querySelector('input')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual(value)
    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
    expect(root.querySelector('pre')).toBeNull()
  })

  // Fails without: read-only rows saying in words what they show as stored, with nothing to press, their own value too.
  it.each<[unknown, Field, string]>([
    [[{ to: 'a', more: { deep: true } }], { ...PLAIN, fields: [...PLAIN.fields!, { key: 'more', label: 'More', kind: 'group', fields: [] }] }, '{"deep":true}'],
    ['x', PLAIN, 'x'],
  ])('reads %j that they cannot draw in words when read only', async (value, field, words) => {
    const { root } = await drawn(value, field, true)

    expect(root.querySelector('button, input, select')).toBeNull()
    expect(root.textContent).toContain(words)
  })

  // Fails without: read-only rows with no items saying so, not their label alone.
  it('says an empty list when read only with no items', async () => {
    const { root } = await drawn([], PLAIN, true)

    expect(root.textContent).toContain('An empty list.')
  })

  // Fails without: the rows read only drawn as words.
  it('reads its rows in words when it is read only', async () => {
    const { root } = await drawn([A, B], ADDRESSES, true)

    expect(root.querySelector('input, select, button')).toBeNull()
    expect(root.textContent).toContain('a@example.com')
    expect(root.textContent).toContain('2 days')
  })
})

describe('RowsField, given back a copy', () => {
  // Fails without: what the rows sent known by its content, so a copy given back does not draw the rows anew under the person typing.
  it('keeps the box typed in when the form gives back a copy of what it sent', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const held = reactive<{ value: unknown }>({ value: [{ to: 'a' }] })
    app = createApp({
      render: () =>
        h(RowsField, {
          field: PLAIN,
          value: held.value,
          id: 'steps',
          describedBy: '',
          context: CONTEXT,
          onUpdate: (next: unknown) => {
            held.value = structuredClone(next)
          },
        }),
    })
    app.mount(root)
    await nextTick()

    const box = controls(root, 'To')[0]!
    await type(box, 'ab')
    await nextTick()

    expect(controls(root, 'To')[0]).toBe(box)
  })
})

describe('RowsField, with a field keyed as its own parts', () => {
  // Fails without: an inner field's id built apart from the ids the rows and its fields build for their own parts.
  it('ties each field to its own label, and no two elements share an id', async () => {
    const field: Field = { key: 'items', label: 'Items', kind: 'rows', fields: [{ key: 'label', label: 'Its label', kind: 'text' }, { key: 'for', label: 'Wait for', kind: 'duration' }, { key: 'for-unit', label: 'Its unit', kind: 'text' }] }
    const { root } = await drawn([{ label: 'a', for: '2 hours', 'for-unit': 'b' }], field)

    expect(controls(root, 'Its label').map((box) => box.value)).toEqual(['a'])
    expect(controls(root, 'Its unit').map((box) => box.value)).toEqual(['b'])
    const ids = [...root.querySelectorAll('[id]')].map((element) => element.id)
    expect(ids.filter((id, at) => ids.indexOf(id) !== at)).toEqual([])
  })
})

describe('RowsField, drawn anew from outside', () => {
  // Fails without: the faults of rows that are gone taken out of the set when the rows are drawn anew, so a stale one does not hold a save.
  it('ends a fault whose row is gone when its rows are given from outside', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const held = reactive<{ value: unknown }>({ value: [A, { to: 'b@example.com' }] })
    const invalid: boolean[] = []
    app = createApp({
      render: () => h(RowsField, { field: ADDRESSES, value: held.value, id: 'addresses', describedBy: '', context: CONTEXT, onInvalid: (is: boolean) => invalid.push(is) }),
    })
    app.mount(root)
    await nextTick()
    expect(invalid).toEqual([true])

    held.value = [A]
    await nextTick()
    await nextTick()

    expect(invalid).toEqual([true, false])
  })
})
