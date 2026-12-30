import { describe, expect, it } from 'vitest'
import { h, reactive } from 'vue'
import type { Step } from '../cases/examples'
import type { Graph } from '../graph/edit'
import StepRows from './StepRows.vue'
import { button, choicesOf, choose, mountsApps, settle } from '../testing'
import { portedNode } from '../graph/testing'

const GRAPH = { nodes: [portedNode('ask', 'agent', ['yes', 'no']), portedNode('plain', 'agent', []), portedNode('other', 'agent', ['a', 'b']), portedNode('done', 'output', [])], edges: [] } as Graph

const { mount } = mountsApps()

async function drawn(steps: Step[], graph: Graph | null = GRAPH, number: number | null = 3, stored: Step[] = []) {
  const held = reactive<{ steps: Step[] }>({ steps })
  const invalid: boolean[] = []
  const { root } = mount({
    render: () => h(StepRows, { id: 'steps', steps: held.steps, stored, graph, number, onUpdate: (next: Step[]) => (held.steps = next), onInvalid: (is: boolean) => invalid.push(is) }),
  })
  await settle()

  return { root, held, invalid }
}

const selectByAriaLabel = (root: HTMLElement, label: string): HTMLSelectElement => root.querySelector(`select[aria-label="${label}"]`) as HTMLSelectElement
const HALF = 'Choose the port ask was left by, or remove the step.'

describe('StepRows: a step\'s port, every way into the state', () => {
  // Fails without: a node with ports and no port chosen would be whole, and the case would save it.
  it('says a node with ports and none chosen is half made, and holds the save', async () => {
    const { root, invalid } = await drawn([{ node: 'ask', port: '' }])

    expect(choicesOf(selectByAriaLabel(root, 'Port of step 1'))).toEqual(['Choose a port', 'yes', 'no'])
    expect(root.textContent).toContain(HALF)
    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: an output or a node with no ports would ask for a port, and hold the save.
  it('draws no port for an output or a node with none, and is whole', async () => {
    const { root, invalid } = await drawn([{ node: 'plain', port: '' }, { node: 'done', port: '' }])

    expect(root.querySelectorAll('select[aria-label^="Port of step"]')).toHaveLength(0)
    expect(root.textContent).not.toContain('was left by')
    expect(invalid.at(-1) ?? false).toBe(false)
  })

  // Fails without: a port of the first node would stay on the second, which may not have it.
  it('empties the port when the node changes, and waits for another', async () => {
    const { root, held, invalid } = await drawn([{ node: 'ask', port: 'yes' }])

    expect(invalid.at(-1) ?? false).toBe(false)
    await choose(selectByAriaLabel(root, 'Node of step 1'), 'other')

    expect(held.steps).toEqual([{ node: 'other', port: '' }])
    expect(root.textContent).toContain('Choose the port other was left by, or remove the step.')
    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: a node the newest version lacks would be dropped from the choice or its port asked for, or the select would not name both sentences.
  it('keeps a stored node the version lacks, as stored, with no port to choose', async () => {
    const { root, held, invalid } = await drawn([{ node: 'ghost', port: 'x' }])
    const node = selectByAriaLabel(root, 'Node of step 1')

    expect(choicesOf(node)).toContain('Stored in this example: ghost')
    expect(node.value).toBe('ghost')
    const said = node.getAttribute('aria-describedby')!.split(' ').map((id) => root.querySelector(`#${id}`)!.textContent)
    expect(said).toEqual(['ghost is gone from version 3.', 'x is not a port of ghost.'])
    expect(root.querySelectorAll('select[aria-label^="Port of step"]')).toHaveLength(0)
    expect(held.steps).toEqual([{ node: 'ghost', port: 'x' }])
    expect(invalid.at(-1) ?? false).toBe(false)
  })

  // Fails without: a stored node of a flow with no version said to be gone from one, or its sentence not tied to the select.
  it('says under the row that a stored node is in no version when the flow has none', async () => {
    const { root } = await drawn([{ node: 'ghost', port: '' }], null, null)
    const node = selectByAriaLabel(root, 'Node of step 1')

    expect(root.querySelector(`#${node.getAttribute('aria-describedby')}`)!.textContent).toBe('ghost is in no version.')
  })

  // Fails without: a node the version holds, or a port that node has, given a sentence it does not need.
  it('says nothing under the row of a node the version holds', async () => {
    const { root } = await drawn([{ node: 'ask', port: 'yes' }])

    expect(selectByAriaLabel(root, 'Node of step 1').hasAttribute('aria-describedby')).toBe(false)
    expect(root.textContent).not.toContain(' is gone from')
    expect(selectByAriaLabel(root, 'Port of step 1').hasAttribute('aria-describedby')).toBe(false)
    expect(root.textContent).not.toContain(' is not a port of ')
  })

  // Fails without: the port's sentence named by the node select where its node has no port select to name it.
  it('ties a stored port of a node with no ports to the node select', async () => {
    const { root } = await drawn([{ node: 'plain', port: 'x' }])
    const node = selectByAriaLabel(root, 'Node of step 1')

    expect(selectByAriaLabel(root, 'Port of step 1')).toBeNull()
    expect(root.querySelector(`#${node.getAttribute('aria-describedby')}`)!.textContent).toBe('x is not a port of plain.')
  })

  // Fails without: a port the node lacks said inside its option, or its sentence not tied to the port select.
  it('keeps a stored port its node lacks, said so under the row', async () => {
    const { root } = await drawn([{ node: 'ask', port: 'maybe' }])
    const port = selectByAriaLabel(root, 'Port of step 1')

    expect(choicesOf(port)).toContain('Stored in this example: maybe')
    expect(port.value).toBe('maybe')
    expect(root.querySelector(`#${port.getAttribute('aria-describedby')}`)!.textContent).toBe('maybe is not a port of ask.')
  })

  // Fails without: the port `error` of a step that its loop skipped offered and said nothing of, and still refused where the loop ends the run.
  it.each([
    ['takes', 'skip', ['Choose a port', 'out', 'error'], null],
    ['refuses', undefined, ['Choose a port', 'Stored in this example: error', 'out'], 'error is not a port of summarize.'],
  ])('%s the port error of a step whose loop is set to %s', async (_, itemFails, choices, said) => {
    const loop = portedNode('each_item', 'foreach', ['each', 'done'], itemFails === undefined ? {} : { item_fails: itemFails })
    const graph = { nodes: [loop, { ...portedNode('summarize', 'agent'), loop: 'each_item' }], edges: [] } as Graph
    const { root, invalid } = await drawn([{ node: 'summarize', port: 'error' }], graph)
    const port = selectByAriaLabel(root, 'Port of step 1')

    expect([port.value, choicesOf(port)]).toEqual(['error', choices])
    expect(root.querySelector('#steps-0-port-lacks')?.textContent ?? null).toBe(said)
    expect(invalid.at(-1) ?? false).toBe(false)
  })
})

describe('StepRows: rows', () => {
  // Fails without: a step could not be added or removed, or would hold a port before a node is chosen.
  it('adds a step with nothing chosen, and removes one', async () => {
    const { root, held } = await drawn([{ node: 'done', port: '' }])

    button(root, 'Add a step').click()
    await settle()
    expect(held.steps).toEqual([{ node: 'done', port: '' }, { node: '', port: '' }])
    expect(selectByAriaLabel(root, 'Node of step 2').value).toBe('')
    expect(choicesOf(selectByAriaLabel(root, 'Node of step 2'))[0]).toBe('Not said')

    button(root, 'Remove step 1').click()
    await settle()
    expect(held.steps).toEqual([{ node: '', port: '' }])
  })

  // Fails without: a step removed would leave the case held while no half made step is left.
  it('stops holding the save when the half made step is removed', async () => {
    const { root, invalid } = await drawn([{ node: 'ask', port: '' }])

    expect(invalid.at(-1)).toBe(true)
    button(root, 'Remove step 1').click()
    await settle()
    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: the nodes drawn without the output nodes first.
  it('lists the output nodes first', async () => {
    const { root } = await drawn([{ node: '', port: '' }])

    expect(choicesOf(selectByAriaLabel(root, 'Node of step 1'))).toEqual(['Not said', 'Output nodes: done', 'Other nodes: ask', 'Other nodes: other', 'Other nodes: plain'])
  })

  // Fails without: a chosen port would not be written.
  it('writes the port chosen', async () => {
    const { root, held } = await drawn([{ node: 'ask', port: '' }])

    await choose(selectByAriaLabel(root, 'Port of step 1'), 'no')
    expect(held.steps).toEqual([{ node: 'ask', port: 'no' }])
    expect(root.textContent).not.toContain(HALF)
  })
})

describe('StepRows: a step with no node', () => {
  // Fails without: a step added and left at "Not said" would not hold the save, and would say nothing.
  it('says to choose a node, and holds the save, until one is chosen or the step is removed', async () => {
    const { root, invalid } = await drawn([{ node: 'done', port: '' }])

    expect(invalid.at(-1) ?? false).toBe(false)
    button(root, 'Add a step').click()
    await settle()
    expect(root.textContent).toContain('Step 2 has no node. Choose one or remove the step.')
    expect(root.textContent).not.toContain('Step 1 has no node')
    expect(invalid.at(-1)).toBe(true)

    await choose(selectByAriaLabel(root, 'Node of step 2'), 'done')
    expect(root.textContent).not.toContain(' has no node')
    expect(invalid.at(-1)).toBe(false)
  })
})

describe('StepRows: a step stored with no port', () => {
  // Fails without: an untouched stored step with no port would lock the save and draw the half-step line, or the same step added by hand would draw none.
  it('is whole while it is the stored step, and half made where it was added by hand', async () => {
    const stored = [{ node: 'ask', port: '' }]
    const { root, invalid } = await drawn([{ node: 'ask', port: '' }], GRAPH, 3, stored)

    expect(root.textContent).not.toContain(HALF)
    expect(selectByAriaLabel(root, 'Port of step 1').hasAttribute('aria-invalid')).toBe(false)
    expect(invalid.at(-1) ?? false).toBe(false)

    const lone = await drawn([{ node: 'ask', port: '' }], GRAPH, 3, [])
    expect(lone.root.textContent).toContain(HALF)
    expect(selectByAriaLabel(lone.root, 'Port of step 1').getAttribute('aria-invalid')).toBe('true')
  })

  // Fails without: removing a row above the stored step would make it a wait, as the match followed the place.
  it('stays whole when a row above it is removed', async () => {
    const stored = [{ node: 'done', port: '' }, { node: 'ask', port: '' }]
    const { root, invalid } = await drawn(stored, GRAPH, 3, stored)

    button(root, 'Remove step 1').click()
    await settle()

    expect(root.textContent).not.toContain(HALF)
    expect(invalid.at(-1) ?? false).toBe(false)
  })
})

describe('StepRows: a step with no node', () => {
  // Fails without: a held save would have no faulty control to move focus to for a step of no node.
  it('marks the node faulty while it is not said', async () => {
    const { root } = await drawn([{ node: '', port: '' }])

    expect(selectByAriaLabel(root, 'Node of step 1').getAttribute('aria-invalid')).toBe('true')
    await choose(selectByAriaLabel(root, 'Node of step 1'), 'plain')
    expect(selectByAriaLabel(root, 'Node of step 1').hasAttribute('aria-invalid')).toBe(false)
  })
})
