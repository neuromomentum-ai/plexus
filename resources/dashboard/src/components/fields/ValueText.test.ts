import { EditorView } from '@codemirror/view'
import { beforeAll, describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, Given } from '../../types'
import type { PieceState } from '../../values/offered'
import { askedFrom } from '../../values/refocus'
import { stubLayout } from '../../values/fixture'
import ValueText from './ValueText.vue'
import { mountsApps, press } from '../../testing'
import { nodeOfType } from '../../graph/testing'

const PROMPT: Field = { key: 'prompt', label: 'Prompt', kind: 'long_text', help: 'The message the model is asked.', template: true, default: '{{ input.text }}' }

const AGENT: Given[] = [{ path: 'text', type: 'string' }]

/** A chat trigger, then the agent `sort`, then the agent `draft` whose Prompt is drawn. */
const graph = (states: Record<string, PieceState> = {}): Graph => ({
  nodes: [nodeOfType('start', 'trigger.chat', { trigger: true }), nodeOfType('sort', 'agent', { gives: AGENT }), nodeOfType('draft', 'agent', { gives: AGENT, states })],
  edges: [
    { from: 'start', port: 'out', to: 'sort' },
    { from: 'sort', port: 'out', to: 'draft' },
  ],
})

beforeAll(() => {
  stubLayout()
})

const { mount } = mountsApps()

interface Sent {
  updates: unknown[]
  seals: number
  steps: string[]
}

async function drawn(value: unknown, more: { graph?: Graph; problems?: string[]; under?: string } = {}): Promise<{ root: HTMLElement; sent: Sent }> {
  const sent: Sent = { updates: [], seals: 0, steps: [] }
  const { root } = mount({
    render: () =>
      h(ValueText, {
        field: PROMPT,
        value,
        id: 'prompt',
        describedBy: '',
        nodeId: 'draft',
        help: PROMPT.help!,
        changed: null,
        graph: more.graph ?? graph(),
        problems: more.problems ?? [],
        onUpdate: (text: unknown) => sent.updates.push(text),
        onSeal: () => sent.seals++,
        onHistory: (step: string) => sent.steps.push(step),
      }, more.under === undefined ? undefined : () => h('b', { id: 'under' }, more.under)),
  })
  await nextTick()

  return { root, sent }
}

const pieces = (root: HTMLElement): HTMLElement[] => [...root.querySelectorAll<HTMLElement>('.cm-piece')]

describe('ValueText', () => {
  // Fails without: the field's editor, whose stored placeholder is drawn as one piece in words.
  it('draws a stored placeholder as one piece, its path in words', async () => {
    const { root } = await drawn('Sort {{ nodes.sort.text }}')

    expect(pieces(root).map((piece) => piece.firstElementChild!.textContent)).toEqual(['sort › text'])
    expect(root.querySelector('[role=textbox]')!.getAttribute('aria-labelledby')).toBe('prompt-label')
    expect(root.querySelector('#prompt-label')!.textContent).toBe('Prompt')
  })

  // Fails without: the node's problem that names a path of the field said under it, with the label and the path in words.
  it('says a gone piece under the field, and draws it gone', async () => {
    const problem = 'reads nodes.sorted.text, and the graph has no node sorted'
    const { root } = await drawn('Sort {{ nodes.sorted.text }}', { graph: graph({ 'nodes.sorted.text': 'gone' }), problems: [problem, 'instructions must be a non-empty string'] })
    const alerts = [...root.querySelectorAll('[role=alert]')].map((alert) => alert.textContent!.trim())
    const box = root.querySelector('[role=textbox]')!

    expect(alerts).toEqual(['Prompt reads sorted › text, and the graph has no node sorted'])
    expect(pieces(root)[0]!.classList.contains('cm-piece-gone')).toBe(true)
    expect(box.getAttribute('aria-describedby')!.split(' ').map((id) => root.querySelector(`[id="${id}"]`)!.textContent).join(' ')).toContain('Prompt reads sorted › text')
  })

  // Fails without: a problem said between the box and the help, and named before the help to assistive technology.
  it('says a problem above its help', async () => {
    const { root } = await drawn('Sort {{ nodes.sorted.text }}', { problems: ['reads nodes.sorted.text, and the graph has no node sorted'] })
    const alert = root.querySelector('[role=alert]')!
    const help = root.querySelector('#prompt-help')!
    const said = root.querySelector('[role=textbox]')!.getAttribute('aria-describedby')!.split(' ')

    expect(alert.compareDocumentPosition(help) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(said.indexOf(alert.parentElement!.id)).toBeGreaterThanOrEqual(0)
    expect(said.indexOf(alert.parentElement!.id)).toBeLessThan(said.indexOf('prompt-help'))
  })

  // Fails without: the default drawn where nothing is stored, and nothing sent for it.
  it('shows the default where nothing is stored, and sends nothing', async () => {
    const { root, sent } = await drawn(undefined)

    expect(pieces(root).map((piece) => piece.firstElementChild!.textContent)).toEqual(['input › text'])
    expect(sent.updates).toEqual([])
  })

  // Fails without: a text that had nothing stored writing no key once it holds its default again.
  it('writes no key for a text that had nothing stored and holds its default again', async () => {
    const { root, sent } = await drawn(undefined)
    const view = EditorView.findFromDOM(root.querySelector<HTMLElement>('.cm-editor')!)!

    view.dispatch({ changes: { from: 0, insert: 'x' } })
    view.dispatch({ changes: { from: 0, to: 1 } })
    await nextTick()

    expect(sent.updates).toEqual(['x{{ input.text }}', undefined])
  })

  // Fails without: the button that opens the list, and a row chosen put in as a placeholder and sent as a step of its own.
  it('opens the list from its button, and sends the text with the placeholder of the row chosen', async () => {
    const { root, sent } = await drawn('Hello ')
    await press(root, 'Insert a value')
    const row = [...root.querySelectorAll<HTMLElement>('[role=option]')].find((option) => option.textContent!.startsWith('text') && option.closest('[role=group]')!.textContent!.startsWith('sort'))!

    row.click()
    await nextTick()

    expect(sent.updates).toEqual(['Hello {{ nodes.sort.text }}'])
    expect(sent.seals).toBeGreaterThanOrEqual(2)
    expect(root.querySelector('[role=dialog]')).toBeNull()
  })

  // Fails without: "Insert a value" drawn under the editor and above the help, in the field and in the wide view.
  it('draws "Insert a value" under the editor, in the field and in the wide view', async () => {
    const { root } = await drawn('Hello')
    const follows = (first: Element, second: Element): boolean => (first.compareDocumentPosition(second) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
    const insert = (within: Element): HTMLElement => [...within.querySelectorAll<HTMLElement>('button')].find((button) => button.textContent!.trim() === 'Insert a value')!
    const field = root.querySelector('.cm-editor')!

    expect(follows(field, insert(root))).toBe(true)
    expect(follows(insert(root), root.querySelector('#prompt-help')!)).toBe(true)

    await press(root, 'Open Prompt wide')
    const dialog = root.querySelector('dialog')!

    expect(follows(dialog.querySelector('.cm-editor')!, insert(dialog))).toBe(true)
  })

  // Fails without: the line of a node not every run passes, said once for that node.
  it('says once of a node a piece reads that not every run passes before this one', async () => {
    const branched: Graph = {
      nodes: [...graph().nodes, nodeOfType('other', 'agent', { gives: AGENT })],
      edges: [...graph().edges, { from: 'start', port: 'out', to: 'other' }, { from: 'other', port: 'out', to: 'draft' }],
    }
    const { root } = await drawn('{{ nodes.sort.text }} and {{ nodes.sort.text }}', { graph: branched })

    expect(root.textContent!.split('Not every run passes sort before this node; where it has not run, this is empty.')).toHaveLength(2)
    expect(root.textContent).not.toContain('passes other')
  })

  // Fails without: the field that asked for an Undo given the focus back, its caret where the text changed, when drawn again.
  it('takes the focus back after an Undo it asked for, its caret where the text changed', async () => {
    askedFrom('draft', 'prompt', 'Hello {{ nodes.sort.text }} there', 'field')
    const { root } = await drawn('Hello  there')
    const box = root.querySelector<HTMLElement>('[role=textbox]')!

    expect(document.activeElement).toBe(box)
    expect(EditorView.findFromDOM(root.querySelector<HTMLElement>('.cm-editor')!)!.state.selection.main.head).toBe(6)
  })

  // Fails without: an Undo asked from the wide view opening it again when the form is drawn, its caret at the change.
  it('opens the wide view again after an Undo asked from it, its caret where the text changed', async () => {
    askedFrom('draft', 'prompt', 'Hello {{ nodes.sort.text }} there', 'wide')
    const { root } = await drawn('Hello  there')
    await nextTick()
    await nextTick()
    const dialog = root.querySelector('dialog')!

    expect(dialog.hasAttribute('open')).toBe(true)
    expect(document.activeElement).toBe(dialog.querySelector('[role=textbox]'))
    expect(EditorView.findFromDOM(dialog.querySelector<HTMLElement>('.cm-editor')!)!.state.selection.main.head).toBe(6)
  })
})

describe('what a form puts under the name of a text with values', () => {
  // Fails without: the slot between the name and the box, where a field's switch stands.
  it('draws it after the name and before the box', async () => {
    const { root } = await drawn('', { under: 'The switch' })
    const under = root.querySelector('#under')!

    expect(root.querySelector('#prompt-label')!.compareDocumentPosition(under) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(under.compareDocumentPosition(root.querySelector('[role=textbox]')!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })
})
