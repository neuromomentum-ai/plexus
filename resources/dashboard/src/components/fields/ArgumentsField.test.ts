import { EditorView } from '@codemirror/view'
import { beforeAll, describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import type { Graph } from '../../graph/edit'
import type { ToolArgument } from '../../tools/types'
import type { Field, Registry } from '../../types'
import { stubLayout } from '../../values/fixture'
import ArgumentsField from './ArgumentsField.vue'
import { choose, control, mountsApps, press, settle, type, words } from '../../testing'
import { givingNode, nodeOfType } from '../../graph/testing'

const ARGUMENTS: Field = { key: 'arguments', label: 'Arguments', kind: 'arguments', help: 'The arguments the tool takes, as the tool names them. Each is filled by its type.' }

/** A chat trigger, then the tool node `fetch` whose arguments are drawn. */
const GRAPH: Graph = {
  nodes: [givingNode('start', 'trigger.chat', [{ path: 'text', type: 'string' }, { path: 'amount', type: 'integer' }, { path: 'names', type: 'string', list: true }], true), nodeOfType('fetch', 'tool', { gives: null })],
  edges: [{ from: 'start', port: 'out', to: 'fetch' }],
}

const registry = (named: ToolArgument[] | null): Registry => ({
  nodes: [],
  tools: ['read_feed'],
  guards: [],
  histories: [],
  sources: [],
  models: [],
  default_model: null,
  skills: [],
  tool_details: [{ name: 'read_feed', description: 'Reads feeds.', brought_by: [], arguments: named, limits: null }],
})

const FEEDS: ToolArgument[] = [{ name: 'feeds', description: 'The names of the feeds to read, separated by commas.', type: 'string', required: true }]

beforeAll(() => {
  stubLayout()
})

const { mount } = mountsApps()

/** An argument of each type a tool can name. */
const ALL: ToolArgument[] = [
  { name: 'customer', description: 'Whose orders are looked for.', type: 'string', required: true },
  { name: 'status', description: null, type: 'string', required: false, one_of: ['open', 'paid'] },
  { name: 'limit', description: 'How many at most.', type: 'integer', required: false },
  { name: 'gift', description: 'Only gifts.', type: 'boolean', required: false },
  { name: 'tags', description: null, type: 'string', required: false, list: true },
  { name: 'placed', description: 'When it was placed.', type: 'group', required: false, fields: [{ name: 'from', description: 'The first day.', type: 'string', required: true }, { name: 'days', description: null, type: 'integer', required: false }] },
  { name: 'tree', description: 'A tree of names.', type: 'any', required: false, from_run: true },
]
const FILLED = { customer: 'Jonas {{ input.text }}', status: 'paid', limit: ' 5', gift: 'yes', tags: { value: ['a', 'b'] }, placed: { fields: { from: '2026-01-01' } }, tree: '{{ last }}' }

async function drawn(value: unknown, more: { named?: ToolArgument[] | null; tool?: string | null; readOnly?: boolean; problems?: string[] } = {}): Promise<{ root: HTMLElement; sent: unknown[]; held: { value: unknown; named: ToolArgument[] | null } }> {
  const held = reactive<{ value: unknown; named: ToolArgument[] | null }>({ value, named: more.named === undefined ? FEEDS : more.named })
  const sent: unknown[] = []
  const { root } = mount({
    render: () =>
      h(ArgumentsField, {
        field: ARGUMENTS,
        value: held.value,
        id: 'arguments',
        describedBy: '',
        nodeId: 'fetch',
        changed: null,
        graph: GRAPH,
        registry: registry(held.named),
        problems: more.problems ?? [],
        tool: more.tool === undefined ? 'read_feed' : more.tool,
        readOnly: more.readOnly,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
      }),
  })
  await nextTick()

  return { root, sent, held }
}

const labels = (root: HTMLElement): string[] => [...root.querySelectorAll('[role=textbox]')].map((box) => document.getElementById(box.getAttribute('aria-labelledby')!)!.textContent!.trim())
const viewOf = (root: HTMLElement, at: number): EditorView => EditorView.findFromDOM(root.querySelectorAll<HTMLElement>('.cm-editor')[at]!)!
const typeAll = async (root: HTMLElement, at: number, text: string): Promise<void> => {
  const view = viewOf(root, at)
  view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } })
  await nextTick()
}

describe('ArgumentsField', () => {
  // Fails without: an editor for each argument the tool names, labelled by its name with the tool's words of it as its help.
  it('draws an editor for each argument the tool names, with its description, and the help names the tool', async () => {
    const { root, sent } = await drawn({ feeds: '{{ input.text }}' })

    expect(labels(root)).toEqual(['feeds'])
    expect(root.textContent).toContain('The names of the feeds to read, separated by commas.')
    expect(root.querySelector('#arguments-help')!.textContent!.trim()).toBe('The arguments read_feed takes, as the tool names them.')
    expect(sent).toEqual([])
  })

  // Fails without: what is written for an argument, a text, said in words beside its name.
  it("says beside each argument's name that it is a text", async () => {
    const { root } = await drawn({ feeds: 'tech' })
    const label = document.getElementById(root.querySelector('[role=textbox]')!.getAttribute('aria-labelledby')!)!

    expect(label.parentElement!.textContent!.replace(/\s+/g, ' ').trim()).toBe('feeds Text, required')
  })

  // Fails without: a stored argument the tool does not name drawn as an editor of its own, its fault under it, and removed by its button.
  it('says of a stored argument the tool does not name under its editor, and its button removes it', async () => {
    const { root, sent } = await drawn({ extra: 'x', feeds: '{{ input.text }}' })
    const box = root.querySelectorAll('[role=textbox]')[1]!
    const described = box.getAttribute('aria-describedby')!.split(' ').map((id) => document.getElementById(id)?.textContent ?? '').join(' ')

    expect(labels(root)).toEqual(['feeds', 'extra'])
    expect(described).toContain('read_feed takes no argument named extra')
    expect(root.querySelectorAll('.cm-editor')).toHaveLength(2)
    await press(root, 'Remove extra')

    expect(sent).toEqual([{ feeds: '{{ input.text }}' }])
  })

  // Fails without: each argument drawn by the control of its type, with its description, and nothing sent by opening it.
  it('draws each argument by its type and sends nothing for it', async () => {
    const { root, sent } = await drawn(FILLED, { named: ALL })

    expect(control(root, 'limit Whole number').value).toBe('5')
    expect(control(root, 'status Text, one of open, paid').value).toBe('paid')
    expect(control(root, 'gift Yes or no').value).toBe('true')
    expect(labels(root)).toEqual(['customer', 'from'])
    expect([...root.querySelectorAll('legend')].map(words)).toEqual(['placed Group of fields'])
    for (const said of ['Whose orders are looked for.', 'How many at most.', 'Only gifts.', 'When it was placed.', 'The first day.', 'A tree of names.']) {
      expect(words(root)).toContain(said)
    }
    expect(sent).toEqual([])
  })

  // Fails without: the words of a choice left open said of the tool.
  it('says of a choice that the tool is not given it', async () => {
    const { root } = await drawn(undefined, { named: [ALL[3]!] })

    expect([...root.querySelectorAll('p')].map(words).filter((line) => /Left at|Only gifts/.test(line))).toEqual(['Left at "Not given", the tool is not given it.', 'Only gifts.'])
    const choice = root.querySelector('select')!
    expect((choice.getAttribute('aria-describedby') ?? '').split(' ').map((id) => words(root.querySelector(`[id="${id}"]`)!))).toEqual(['Left at "Not given", the tool is not given it.', 'Only gifts.'])
    expect(words(root)).not.toContain('the run is not given it')
  })

  // Fails without: an edit written as a text, with every argument nobody edited left as it was stored.
  it('writes an edited argument as a text and leaves the others as they were', async () => {
    const { root, sent } = await drawn(FILLED, { named: ALL })

    await type(control(root, 'limit Whole number'), '7')
    await choose(control<HTMLSelectElement>(root, 'gift Yes or no'), 'false')

    expect(sent.at(-1)).toEqual({ ...FILLED, limit: '7', gift: 'false' })
  })

  // Fails without: the switch to a value of the run and back, each side kept.
  it('turns an argument to a value from the run and back', async () => {
    const { sent } = await drawn({ limit: '5' }, { named: [ALL[2]!] })

    document.getElementById('arguments--field-limit--side-run')!.click()
    await settle()
    document.getElementById('arguments--field-limit')!.click()
    await settle()
    ;[...document.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes('amount'))!.click()
    await settle()
    expect(sent.at(-1)).toEqual({ limit: '{{ input.amount }}' })

    document.getElementById('arguments--field-limit--side-fixed')!.click()
    await settle()
    expect(sent.at(-1)).toEqual({ limit: '5' })
  })

  // Fails without: a stored text that is no value of the type shown as it is stored, with a way to start again.
  it('shows a text that does not read as its type as it is stored', async () => {
    const { root, sent } = await drawn({ limit: 'two' }, { named: [ALL[2]!], problems: ['The argument limit must be a whole number.'] })

    expect(root.querySelector('pre')!.textContent).toContain('two')
    expect(words(root)).toContain('This field cannot show the value as it is stored.')
    expect(words(root)).toContain('The argument limit must be a whole number.')
    expect(sent).toEqual([])
    await press(root, 'Start again')
    expect(sent).toEqual([undefined])
    expect(control(root, 'limit Whole number').value).toBe('')
  })

  // Fails without: an argument no form can hold given a value of the run alone, with no box to type in.
  it('gives an argument that is too deep a value from the run alone', async () => {
    const { root } = await drawn(undefined, { named: [ALL[6]!] })

    expect(root.querySelectorAll('input, textarea, [role=textbox], [role=radiogroup]')).toHaveLength(0)
    expect(words(root)).toContain('tree a value from the run')
    expect(words(document.getElementById('arguments--field-tree')!)).toBe('Choose a value')
  })

  // Fails without: the server's sentence of an argument printed under it, in a list and in a group too.
  it.each([
    ['limit', 'The argument limit must be a whole number.'],
    ['tags', 'The argument tags.1 must be a text.'],
    ['tags', 'arguments.tags must be a text, a path, a value or fields'],
    ['placed', 'The argument placed.from is required.'],
  ])('prints the fault of %s under it', async (name, sentence) => {
    const { root } = await drawn(FILLED, { named: ALL, problems: [sentence] })

    expect(words(document.getElementById(`arguments--field-${name}--row`)!)).toContain(sentence)
    expect(words(root).split(sentence)).toHaveLength(2)
  })

  // Fails without: an argument the tool does not name that is no text read and removed.
  it('reads a list stored for an argument the tool does not name, and removes it', async () => {
    const { root, sent } = await drawn({ extra: { value: ['a'] }, limit: '5' }, { named: [ALL[2]!] })

    expect(words(root)).toContain('read_feed takes no argument named extra')
    await press(root, 'Remove extra')
    expect(sent).toEqual([{ limit: '5' }])
    expect(words(root)).not.toContain('extra')
  })

  // Fails without: the same name read anew by the type the newly chosen tool gives it.
  it('reads the arguments anew for another tool', async () => {
    const { root, held, sent } = await drawn({ limit: '5' }, { named: [ALL[2]!] })

    held.named = [{ ...ALL[2]!, type: 'boolean' }]
    await settle()
    expect(root.querySelector('pre')!.textContent).toContain('5')
    held.named = [{ ...ALL[2]!, type: 'string' }]
    await settle()
    expect(labels(root)).toEqual(['limit'])
    held.named = null
    await settle()
    expect(labels(root)).toEqual(['limit'])
    expect(sent).toEqual([])
  })

  // Fails without: an emptied argument left out, and with none left the key not written.
  it('writes no emptied argument, and no key with none left', async () => {
    const { root, sent } = await drawn({ feeds: 'tech' })

    await typeAll(root, 0, '')

    expect(sent).toEqual([undefined])
  })

  // Fails without: the box and button by which an argument is added where the tool's arguments are not said.
  it('where the tool says no arguments, draws the stored ones and adds one by its name, written once it holds a text', async () => {
    const { root, sent } = await drawn({ feeds: 'tech' }, { named: null })

    expect(root.textContent).toContain("This tool's arguments are not said here. Add one by its name.")
    expect(labels(root)).toEqual(['feeds'])

    const box = document.getElementById(root.querySelector<HTMLLabelElement>('label')!.htmlFor) as HTMLInputElement
    box.value = 'q'
    box.dispatchEvent(new Event('input'))
    await press(root, 'Add an argument')

    expect(labels(root)).toEqual(['feeds', 'q'])
    expect(sent).toEqual([])

    await typeAll(root, 1, 'news')

    expect(sent).toEqual([{ feeds: 'tech', q: 'news' }])
  })

  // Fails without: an empty name said under the box, and a name already held taking the focus to its own editor.
  it('says under the box that an argument needs a name, and goes to the editor of a name already held', async () => {
    const { root } = await drawn({ feeds: 'tech' }, { named: null })
    const box = document.getElementById(root.querySelector<HTMLLabelElement>('label')!.htmlFor) as HTMLInputElement

    await press(root, 'Add an argument')
    const line = root.querySelector('[role=alert]')!

    expect(line.textContent!.trim()).toBe('Type the name of the argument first.')
    expect(box.getAttribute('aria-describedby')!.split(' ')).toContain(line.id)

    box.value = 'feeds'
    box.dispatchEvent(new Event('input'))
    await press(root, 'Add an argument')
    await nextTick()

    expect(labels(root)).toEqual(['feeds'])
    expect(document.activeElement).toBe(root.querySelector('[role=textbox]'))
    expect(root.querySelector('[role=alert]')).toBeNull()
  })

  // Fails without: the stored value rows cannot draw shown as stored, and its button sending the config without the key.
  it('shows a stored value that is no map of texts as stored, and Start with rows empties it', async () => {
    const { root, sent } = await drawn(['feeds'])

    expect(root.querySelector('[role=textbox]')).toBeNull()
    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
  })

  // Fails without: the read-only arguments drawn as names and their texts, with no box to type in.
  it('read only, draws each stored argument by its name with its text', async () => {
    const { root } = await drawn({ feeds: 'tech' }, { readOnly: true })

    expect(root.querySelector('[role=textbox]')).toBeNull()
    expect(words(root.querySelector('dt')!)).toBe('feeds Text, required')
    expect(words(root.querySelector('dd')!)).toBe('tech')
  })

  // Fails without: a list, a group and a value of the run read under their names, with no box and no JSON.
  it('read only, draws each type in words', async () => {
    const { root } = await drawn(FILLED, { named: ALL, readOnly: true })
    const said = words(root)

    expect(root.querySelector('input, textarea, select, button, [role=textbox]')).toBeNull()
    expect([...root.querySelectorAll('li')].map(words)).toEqual(['a', 'b'])
    expect(said).toContain('from Text, required2026-01-01')
    expect(said).toContain('gift Yes or noYes')
    expect(said).not.toContain('{')
  })

  // Fails without: an argument of a tool that says none read by its name alone.
  it('read only, draws the arguments of a tool that does not say them', async () => {
    const { root } = await drawn({ q: 'news', tags: { value: ['a'] } }, { named: null, readOnly: true })

    expect([...root.querySelectorAll('dt')].map(words)).toEqual(['q', 'tags'])
  })
})

describe('a whole number with allowed values', () => {
  // Fails without: the stored text of a number taken as the choice made, with no fault said of it.
  it('opens as the one chosen', async () => {
    const { root, sent } = await drawn({ size: '512' }, { named: [{ name: 'size', description: null, type: 'integer', required: true, one_of: ['256', '512'] }] })

    expect(root.querySelector('select')!.selectedOptions[0]!.textContent!.trim()).toBe('512')
    await choose(root.querySelector('select')!, '256')

    expect(sent).toEqual([{ size: '256' }])
    expect(root.querySelector('[aria-invalid="true"]')).toBeNull()
  })
})

describe('a tool that names no argument', () => {
  // Fails without: an empty list of arguments drawn as one not said, as the server takes any argument of such a tool.
  it('shows the stored one with no fault and can be given another by its name', async () => {
    const { root } = await drawn({ to: 'x' }, { named: [] })

    expect(words(root)).toContain("This tool's arguments are not said here. Add one by its name.")
    expect(words(root)).toContain('Add an argument')
    expect(words(root)).not.toContain('takes no argument named')
  })
})
