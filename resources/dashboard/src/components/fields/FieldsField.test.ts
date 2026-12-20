import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field } from '../../types'
import FieldsField from './FieldsField.vue'

const INPUT: Field = { key: 'input', label: 'Input', kind: 'fields', help: 'What a run of this flow is given, as named fields.' }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** The field as a node's form holds it: what it emits becomes the value it is given. */
async function shown(value: unknown, chat = false): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[]; held: { value: unknown } }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(FieldsField, {
        field: INPUT,
        value: held.value,
        id: 'input',
        describedBy: '',
        nodeId: 'start',
        help: INPUT.help!,
        changed: null,
        chat,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, invalid, held }
}

const buttons = (root: ParentNode, name: string): HTMLButtonElement[] =>
  [...root.querySelectorAll('button')].filter((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)
const button = (root: ParentNode, name: string): HTMLButtonElement => buttons(root, name)[0]!
const labelled = (root: HTMLElement, label: string): HTMLInputElement[] =>
  [...root.querySelectorAll('label')].filter((one) => one.textContent?.trim() === label).map((one) => root.querySelector<HTMLInputElement>(`[id="${one.htmlFor}"]`)!)

async function press(root: ParentNode, name: string): Promise<void> {
  button(root, name).click()
  await nextTick()
  await nextTick()
}

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

async function choose(select: HTMLSelectElement, value: string): Promise<void> {
  select.value = value
  select.dispatchEvent(new Event('change'))
  await nextTick()
}

describe('FieldsField', () => {
  // Fails without: "Add a field" writing nothing, or a field of another kind than the board's new one.
  it('adds a field and sends a list of one', async () => {
    const { root, sent } = await shown(undefined)

    expect(root.textContent).toContain('No field named. A run started in this dashboard is given a text, and nothing is checked.')

    await press(root, 'Add a field')

    expect(sent).toEqual([[{ name: '', type: 'string' }]])
    expect(root.querySelector('legend')!.textContent).toBe('New field')
    expect(document.activeElement).toBe(labelled(root, 'Name')[0])
    expect(root.textContent).toContain('The forms ask for the fields in this order.')
  })

  // Fails without: an empty list written when the last field goes, so a version nobody meant to change is another.
  it('sends nothing when the last field is removed', async () => {
    const { root, sent } = await shown([{ name: 'order', type: 'integer' }])

    await press(root, 'Remove order')

    expect(sent).toEqual([undefined])
  })

  // Fails without: the order of the fields, which is the order of the forms' boxes, fixed as typed.
  it('moves the second field up', async () => {
    const { root, sent } = await shown([{ name: 'order', type: 'integer' }, { name: 'tone', type: 'string' }])

    expect(button(root, 'Move up order').getAttribute('aria-disabled')).toBe('true')
    await press(root, 'Move up tone')

    expect(sent).toEqual([[{ name: 'tone', type: 'string' }, { name: 'order', type: 'integer' }]])
    expect(document.activeElement).toBe(button(root, 'Move up tone'))
  })

  // Fails without: a group drawn with "One of", or a group offered inside a group, so a list could go deeper than one level.
  it('draws a group with its own fields, no values, and no group among the types inside', async () => {
    const { root, sent } = await shown([{ name: 'notice', type: 'string' }])

    expect(labelled(root, 'Type')[0]!.querySelectorAll('option')).toHaveLength(10)
    await choose(root.querySelector('select')!, 'group')

    expect(root.textContent).not.toContain('One of')
    expect(root.textContent).toContain('Its fields')
    await press(root, 'Add a field to notice')

    const inner = root.querySelectorAll('select')[1]!
    expect([...inner.querySelectorAll('option')].map((option) => option.textContent)).not.toContain('Group of fields')
    expect([...inner.querySelectorAll('option')].map((option) => option.textContent)).not.toContain('List of groups')
    await type(labelled(root, 'Name')[1]!, 'title')
    await choose(root.querySelector('select')!, 'group[]')

    expect(sent.at(-1)).toEqual([{ name: 'notice', type: 'group', list: true, fields: [{ name: 'title', type: 'string' }] }])
    expect(button(root, 'Add a field to notice')).toBeDefined()
  })

  // Fails without: a group's own rows sending their name, Required, move and remove into the group's fields.
  it("edits, moves and removes the fields inside a group by their own controls", async () => {
    const { root, sent } = await shown([{ name: 'notice', type: 'group', fields: [{ name: 'title', type: 'string' }, { name: 'value', type: 'number' }] }])

    await type(labelled(root, 'Name')[2]!, 'amount')
    expect(sent.at(-1)).toEqual([{ name: 'notice', type: 'group', fields: [{ name: 'title', type: 'string' }, { name: 'amount', type: 'number' }] }])

    labelled(root, 'Required')[2]!.click()
    await nextTick()
    expect(button(root, 'Move down notice.amount').getAttribute('aria-disabled')).toBe('true')
    await press(root, 'Move up notice.amount')
    expect(sent.at(-1)).toEqual([{ name: 'notice', type: 'group', fields: [{ name: 'amount', type: 'number', required: true }, { name: 'title', type: 'string' }] }])
    expect(document.activeElement).toBe(button(root, 'Move up notice.amount'))

    await press(root, 'Remove notice.title')
    expect(sent.at(-1)).toEqual([{ name: 'notice', type: 'group', fields: [{ name: 'amount', type: 'number', required: true }] }])
    expect(document.activeElement).toBe(button(root, 'Add a field to notice'))
  })

  // Fails without: the text a chat trigger always has drawn as a field that can be changed, moved or removed.
  it('draws a chat trigger\'s text first, with nothing to press in it', async () => {
    const { root } = await shown([{ name: 'ready', type: 'boolean' }], true)
    const fixed = [...root.querySelectorAll('p')].find((one) => one.textContent?.includes('It is always the first field here'))!

    expect(fixed.textContent!.replace(/\s+/g, ' ').trim()).toBe('text Text, required. It is always the first field here and cannot be changed or removed: a turn with no text is not run.')
    expect(fixed.querySelector('button, input, select')).toBeNull()
    expect([buttons(root, 'Remove text'), buttons(root, 'Move up text')]).toEqual([[], []])
    expect(root.textContent!.indexOf('It is always the first field here')).toBeLessThan(root.textContent!.indexOf('ready'))
  })

  // Fails without: two fields of one name let through to the save, unsaid.
  it('says two fields of one name and reports the field invalid', async () => {
    const { root, invalid } = await shown([{ name: 'tone', type: 'string' }, { name: 'mood', type: 'string' }])

    await type(labelled(root, 'Name')[1]!, 'tone')

    expect(invalid).toEqual([true])
    expect(root.querySelector('[role=alert]')!.textContent).toContain('Two fields are named tone.')
  })

  // Fails without: an undone value reported invalid by whether its rows have a problem, not always as valid.
  it('reports an undone value with two fields of one name invalid, and a fitting one valid again', async () => {
    const { invalid, held } = await shown([{ name: 'tone', type: 'string' }])

    held.value = [{ name: 'tone', type: 'string' }, { name: 'tone', type: 'string' }]
    await nextTick()
    expect(invalid).toEqual([true])
    held.value = [{ name: 'mood', type: 'string' }]
    await nextTick()
    expect(invalid).toEqual([true, false])
  })

  // Fails without: a setting rows cannot draw typed over in place of shown as stored and emptied on a press.
  it('shows a setting rows cannot draw as stored and empties it on "Start with rows"', async () => {
    const { root, sent } = await shown('x')

    expect(root.querySelector('input, select, textarea')).toBeNull()
    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')
    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
    expect(button(root, 'Add a field')).toBeDefined()
  })
})
