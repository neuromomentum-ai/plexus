import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import type { RunMarks } from '../graph/marks'
import { stepNode } from '../graph/testing'
import { mountsApps, words } from '../testing'
import type { GraphNode, NodeCall } from '../types'
import NodeList from './NodeList.vue'

const { mount } = mountsApps()

const call: NodeCall = {
  node: 'note',
  flow: { slug: 'customer-note', name: 'Customer note' },
  version: { number: 4, hash: '9c1e77a0ffffffff' },
  active: { number: 4, hash: '9c1e77a0ffffffff' },
  behind: false,
}

/** The row of one node: what its button says, and what of it is in the warning's ink. */
async function row(node: GraphNode): Promise<{ said: string; warned: string[] }> {
  const { root } = mount({ render: () => h(NodeList, { graph: { nodes: [node], edges: [] }, chosen: [] }) })
  await nextTick()
  const button = root.querySelector('[data-row]')!

  return { said: words(button.lastElementChild!), warned: [...button.querySelectorAll('.text-warn-ink')].map(words) }
}

const subflow = (config: Record<string, unknown>, held?: NodeCall): GraphNode => ({ ...stepNode('subflow', config), call: held })

describe('a sub-flow in the list of nodes', () => {
  // Fails without: the row saying the flow and the version after the words of the type, with nothing in warning.
  it('says which flow and version it calls', async () => {
    expect(await row(subflow({ flow: 'customer-note' }, call))).toEqual({ said: 'Sub-flow, calls customer-note, version 4', warned: [] })
  })

  // Fails without: the later active version said, and it alone in the warning's ink.
  it('says in warning that another version is active', async () => {
    const behind = { ...call, active: { number: 5, hash: '41d0b6e2ffffffff' }, behind: true }

    expect(await row(subflow({ flow: 'customer-note' }, behind))).toEqual({ said: 'Sub-flow, calls customer-note, version 4 (5 is active)', warned: ['(5 is active)'] })
  })

  // Fails without: the slug alone where the called flow is gone, so no version can be named.
  it('says the slug alone where there is no version to name', async () => {
    expect((await row(subflow({ flow: 'customer-note' }, { ...call, flow: null, version: null, active: null }))).said).toBe('Sub-flow, calls customer-note')
  })

  // Fails without: the flow said as soon as it is chosen, before any call is known, and the type alone with none set, where the card says "Not set".
  it('says the type alone with no flow set, and the flow once one is', async () => {
    expect((await row(subflow({}))).said).toBe('Sub-flow')
    expect((await row(subflow({ flow: 'customer-note' }))).said).toBe('Sub-flow, calls customer-note')
  })
})

describe('a run in the list of nodes', () => {
  const nodes = ['start', 'collect', 'write_report', 'send'].map((id) => ({ ...stepNode('tool', {}), id, trigger: id === 'start' }))
  const marks: RunMarks = { lit: { nodes: new Set(['start', 'collect', 'write_report']), edges: new Set() }, running: { node: 'write_report', words: 'running 4 s' }, flowing: null }

  /** The word of the run on each row, in the rows' order. */
  async function said(shown?: RunMarks): Promise<(string | null)[]> {
    const edges = nodes.slice(1).map((node, at) => ({ from: nodes[at]!.id, port: nodes[at]!.ports[0]!, to: node.id }))
    const { root } = mount({ render: () => h(NodeList, { graph: { nodes, edges }, chosen: [], marks: shown }) })
    await nextTick()

    return [...root.querySelectorAll('[data-row]')].map((found) => found.querySelector('[data-run-word]')?.textContent?.trim() ?? null)
  }

  // Fails without: the run said on the rows of the list, in words.
  it('says on each row what the run did there', async () => {
    expect(await said(marks)).toEqual(['played', 'played', 'running 4 s', null])
    expect((await said()).every((word) => word === null)).toBe(true)
  })
})
