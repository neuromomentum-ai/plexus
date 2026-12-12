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

const flowAt = (version: number | null) => ({ flow: { slug: 'reviewed', name: 'Reviewed', active_version: version === null ? null : { id: version } } }) as unknown as FlowShown
const graph = { version: { id: 7, graph: { nodes: [{ id: 'start', type: 'trigger.manual' }, { id: 'review', type: 'approval' }] } } }

/** Every answer given from the flow still being read to the flow as it settles, the versions answering with `status`. */
async function told(settled: { flow: FlowShown | null; state: ResourceState }, status = 200, wanted = true) {
  const fetched = vi.fn(async () => new Response(JSON.stringify(graph), { status }))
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

  // Fails without: a reader's page, and the form of a set that has cases, reading no graph.
  it('reads no graph while its nodes are not wanted', async () => {
    expect(await told({ flow: flowAt(7), state: 'ready' }, 200, false)).toEqual({ given: [[]], reads: 0 })
  })
})
