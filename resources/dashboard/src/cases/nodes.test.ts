import { effectScope, ref, watch } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ResourceState } from '../resource'
import type { FlowShown } from '../types'
import { useCaseNodes } from './nodes'
import { NO_NODES, type CaseNodes } from './form'
import { askedAt } from './testing'
import { configuredAt, settleSlowly } from '../testing'

beforeEach(() => {
  configuredAt()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

const flowAt = (version: number | null, newest = version) =>
  ({ flow: { slug: 'reviewed', name: 'Reviewed', active_version: version === null ? null : { id: version }, latest_version: newest === null ? null : { id: newest } } }) as unknown as FlowShown
/** What a version asks a case at: its approvals, those of the flows it calls, and its sub-flow nodes, each with the slug its settings name and the flow of it there is. */
interface Asks {
  approvals?: string[]
  called?: { node: string; name: string }[]
  calls?: { node: string; slug: string; name: string | null }[]
}

/** What each version there is to read asks, by its id. */
const REVIEWED: Record<number, Asks> = { 7: { approvals: ['review'] } }
const versionOf = (id: number, { approvals = [], called = [], calls = [] }: Asks) => ({
  version: {
    id,
    graph: {
      nodes: [
        { id: 'start', type: 'trigger.manual', config: {} },
        ...approvals.map((node) => ({ id: node, type: 'approval', config: {} })),
        ...calls.map(({ node, slug }) => ({ id: node, type: 'subflow', config: { flow: slug } })),
      ],
    },
    called_approvals: called.map(({ node, name }) => ({ node, flow: { slug: 'called', name } })),
    calls: calls.map(({ node, slug, name }) => ({ node, flow: name === null ? null : { slug, name }, version: null, active: null, behind: false })),
  },
})

/** Every answer given from the flow still being read to the flow as it settles, the versions answering with `status`, and one not among them with a 500. */
async function told(settled: { flow: FlowShown | null; state: ResourceState }, status = 200, wanted = true, versions = REVIEWED) {
  const fetched = vi.fn(async (address: string) => {
    const id = Number(address.split('/').at(-1))
    const asks = versions[id]

    return new Response(JSON.stringify(versionOf(id, asks ?? {})), { status: asks === undefined ? 500 : status })
  })
  vi.stubGlobal('fetch', fetched)
  const flow = ref<FlowShown | null>(null)
  const state = ref<ResourceState>('loading')
  const given: (CaseNodes | null)[] = []
  const scope = effectScope()
  scope.run(() => watch(useCaseNodes(flow, state, () => wanted), (nodes) => given.push(nodes), { immediate: true }))

  flow.value = settled.flow
  state.value = settled.state
  await settleSlowly()
  scope.stop()

  return { given, reads: fetched.mock.calls.length }
}

describe('useCaseNodes', () => {
  // Fails without: the form held until the version's approvals are known, since one made before would draw none of them.
  it('gives nothing until the graph of the active version is read, then its approval nodes', async () => {
    expect(await told({ flow: flowAt(7), state: 'ready' })).toEqual({ given: [null, askedAt(['review'])], reads: 1 })
  })

  // Fails without: a case of a flow whose version cannot say its approvals still given to edit.
  it.each<[string, { flow: FlowShown | null; state: ResourceState }, number, number]>([
    ['a flow with no active version', { flow: flowAt(null), state: 'ready' }, 200, 0],
    ['a flow that cannot be read', { flow: null, state: 'failed' }, 200, 0],
    ['a graph that cannot be read', { flow: flowAt(7), state: 'ready' }, 500, 1],
  ])('gives no node for %s', async (_, settled, status, reads) => {
    expect(await told(settled, status)).toEqual({ given: [null, NO_NODES], reads })
  })

  // Fails without: the newest version read too; a flow never activated could not say what the person answers.
  it("gives the newest version's approval nodes when the flow has no active version", async () => {
    expect(await told({ flow: flowAt(null, 7), state: 'ready' })).toEqual({ given: [null, askedAt(['review'])], reads: 1 })
  })

  // Fails without: both graphs waited for, the active version's nodes first, and an id that both have given once.
  it.each([
    [['review'], ['review', 'legal'], ['review', 'legal']],
    [['review'], ['approve'], ['review', 'approve']],
  ])("gives the active version's nodes, then those of the newest version that it lacks, each once: %j and %j", async (active, newest, nodes) => {
    expect(await told({ flow: flowAt(7, 8), state: 'ready' }, 200, true, { 7: { approvals: active }, 8: { approvals: newest } })).toEqual({ given: [null, askedAt(nodes)], reads: 2 })
  })

  // Fails without: the approvals of the versions called, after the flow's own, and the sub-flow nodes with the flow each calls, of both versions.
  it('gives the approvals of called flows after the own ones, and the sub-flow nodes, each id once and as the active version has it', async () => {
    const note = { node: 'note', slug: 'customer-note', name: 'Customer note' }
    const versions = {
      7: { approvals: ['review'], called: [{ node: 'sign', name: 'Customer note' }, { node: 'review', name: 'Customer note' }], calls: [note] },
      8: { approvals: ['legal'], called: [{ node: 'sign', name: 'Restock' }], calls: [{ ...note, name: 'Restock' }, { node: 'stock', slug: 'restock', name: 'Restock' }] },
    }

    expect((await told({ flow: flowAt(7, 8), state: 'ready' }, 200, true, versions)).given.at(-1)).toEqual({
      approvals: [{ id: 'review', flow: null }, { id: 'legal', flow: null }, { id: 'sign', flow: 'Customer note' }],
      subflows: [{ id: 'note', name: 'Customer note' }, { id: 'stock', name: 'Restock' }],
    })
  })

  // Fails without: a node whose flow is not here left out of the form, or drawn with no name.
  it('names the flow of a sub-flow node by its slug where no flow has it', async () => {
    const versions = { 7: { calls: [{ node: 'note', slug: 'customer-note', name: null }] } }

    expect((await told({ flow: flowAt(7), state: 'ready' }, 200, true, versions)).given.at(-1)?.subflows).toEqual([{ id: 'note', name: 'customer-note' }])
  })

  // Fails without: the newest version asked for only where it is another one.
  it('reads one graph when the newest version is the active one', async () => {
    expect(await told({ flow: flowAt(7, 7), state: 'ready' })).toEqual({ given: [null, askedAt(['review'])], reads: 1 })
  })

  // Fails without: a graph that cannot be read counted as one with no approval, beside the other's nodes.
  it.each([
    ['the newest', { 7: { approvals: ['review'] } }, ['review']],
    ['the active one', { 8: { approvals: ['legal'] } }, ['legal']],
  ])('gives what it could read when one of the two graphs cannot be read: %s', async (_, versions, nodes) => {
    expect(await told({ flow: flowAt(7, 8), state: 'ready' }, 200, true, versions)).toEqual({ given: [null, askedAt(nodes)], reads: 2 })
  })

  // Fails without: a reader's page, and the form of a set that has cases, reading no graph.
  it('reads no graph while its nodes are not wanted', async () => {
    expect(await told({ flow: flowAt(7), state: 'ready' }, 200, false)).toEqual({ given: [NO_NODES], reads: 0 })
  })
})
