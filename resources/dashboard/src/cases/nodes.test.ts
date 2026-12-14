import { effectScope, ref, watch } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resetConfig } from '../config'
import type { ResourceState } from '../resource'
import type { FlowShown } from '../types'
import { useApprovalNodes } from './nodes'

beforeEach(() => {
  resetConfig()
  document.body.innerHTML = `<script type="application/json" id="plexus-config">{"path":"/plexus"}</script>`
})

afterEach(() => {
  vi.unstubAllGlobals()
})

/** Every answer that has come taken in, a refused one too, whose body is read as well. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 20))

const flowAt = (version: number | null, newest = version) =>
  ({ flow: { slug: 'reviewed', name: 'Reviewed', active_version: version === null ? null : { id: version }, latest_version: newest === null ? null : { id: newest } } }) as unknown as FlowShown
/** The approval nodes of each version there is to read, by its id. */
const REVIEWED: Record<number, string[]> = { 7: ['review'] }
const graphOf = (id: number, approvals: string[]) => ({ version: { id, graph: { nodes: [{ id: 'start', type: 'trigger.manual' }, ...approvals.map((node) => ({ id: node, type: 'approval' }))] } } })

/** Every answer given from the flow still being read to the flow as it settles, the versions answering with `status`, and one not among them with a 500. */
async function told(settled: { flow: FlowShown | null; state: ResourceState }, status = 200, wanted = true, versions = REVIEWED) {
  const fetched = vi.fn(async (address: string) => {
    const id = Number(address.split('/').at(-1))
    const approvals = versions[id]

    return new Response(JSON.stringify(graphOf(id, approvals ?? [])), { status: approvals === undefined ? 500 : status })
  })
  vi.stubGlobal('fetch', fetched)
  const flow = ref<FlowShown | null>(null)
  const state = ref<ResourceState>('loading')
  const given: (readonly string[] | null)[] = []
  const scope = effectScope()
  scope.run(() => watch(useApprovalNodes(flow, state, () => wanted), (nodes) => given.push(nodes), { immediate: true }))

  flow.value = settled.flow
  state.value = settled.state
  await settle()
  scope.stop()

  return { given, reads: fetched.mock.calls.length }
}

describe('useApprovalNodes', () => {
  // Fails without: the form held until the version's approvals are known, since one made before would draw none of them.
  it('gives nothing until the graph of the active version is read, then its approval nodes', async () => {
    expect(await told({ flow: flowAt(7), state: 'ready' })).toEqual({ given: [null, ['review']], reads: 1 })
  })

  // Fails without: a case of a flow whose version cannot say its approvals still given to edit.
  it.each<[string, { flow: FlowShown | null; state: ResourceState }, number, number]>([
    ['a flow with no active version', { flow: flowAt(null), state: 'ready' }, 200, 0],
    ['a flow that cannot be read', { flow: null, state: 'failed' }, 200, 0],
    ['a graph that cannot be read', { flow: flowAt(7), state: 'ready' }, 500, 1],
  ])('gives no node for %s', async (_, settled, status, reads) => {
    expect(await told(settled, status)).toEqual({ given: [null, []], reads })
  })

  // Fails without: the newest version read too; a flow never activated could not say what the person answers.
  it("gives the newest version's approval nodes when the flow has no active version", async () => {
    expect(await told({ flow: flowAt(null, 7), state: 'ready' })).toEqual({ given: [null, ['review']], reads: 1 })
  })

  // Fails without: both graphs waited for, the active version's nodes first, and an id that both have given once.
  it.each([
    [['review'], ['review', 'legal'], ['review', 'legal']],
    [['review'], ['approve'], ['review', 'approve']],
  ])("gives the active version's nodes, then those of the newest version that it lacks, each once: %j and %j", async (active, newest, nodes) => {
    expect(await told({ flow: flowAt(7, 8), state: 'ready' }, 200, true, { 7: active, 8: newest })).toEqual({ given: [null, nodes], reads: 2 })
  })

  // Fails without: the newest version asked for only where it is another one.
  it('reads one graph when the newest version is the active one', async () => {
    expect(await told({ flow: flowAt(7, 7), state: 'ready' })).toEqual({ given: [null, ['review']], reads: 1 })
  })

  // Fails without: a graph that cannot be read counted as one with no approval, beside the other's nodes.
  it.each([
    ['the newest', { 7: ['review'] }, ['review']],
    ['the active one', { 8: ['legal'] }, ['legal']],
  ])('gives what it could read when one of the two graphs cannot be read: %s', async (_, versions, nodes) => {
    expect(await told({ flow: flowAt(7, 8), state: 'ready' }, 200, true, versions)).toEqual({ given: [null, nodes], reads: 2 })
  })

  // Fails without: a reader's page, and the form of a set that has cases, reading no graph.
  it('reads no graph while its nodes are not wanted', async () => {
    expect(await told({ flow: flowAt(7), state: 'ready' }, 200, false)).toEqual({ given: [[]], reads: 0 })
  })
})
