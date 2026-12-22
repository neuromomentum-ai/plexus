import { effectScope, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resetConfig } from '../config'
import { useNewest } from './newest'

beforeEach(() => {
  resetConfig()
  document.body.innerHTML = `<script type="application/json" id="plexus-config">{"path":"/plexus"}</script>`
})

afterEach(() => {
  vi.unstubAllGlobals()
})

const settle = () => new Promise((resolve) => setTimeout(resolve, 20))

/** Answers the flow, and each version that is read by its id; a version not in `versions` is refused. */
function answering(newest: number | null, versions: Record<number, unknown>) {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (address: string) => {
      if (address.includes('flows/')) {
        return new Response(JSON.stringify({ flow: { slug: 'f', name: 'F', active_version: null, latest_version: newest === null ? null : { id: newest, number: 3 } } }))
      }

      const body = versions[Number(address.split('/').at(-1))]

      return body === undefined ? new Response('{}', { status: 500 }) : new Response(JSON.stringify({ version: body }))
    }),
  )
  const scope = effectScope()

  return scope.run(() => useNewest(() => 'f'))!
}

describe('reading the newest version', () => {
  // Fails without: useNewest reading the flow's latest version and its graph.
  it('holds the graph and number of the newest version', async () => {
    const read = answering(9, { 9: { id: 9, number: 3, graph: { nodes: [{ id: 'a', type: 'output' }], edges: [] } } })
    await settle()

    expect(read.state.value).toBe('ready')
    expect(read.number.value).toBe(3)
    expect(read.graph.value?.nodes.map((n) => n.id)).toEqual(['a'])
  })

  // Fails without: useNewest being ready with no graph for a flow with no version.
  it('is ready with no graph when the flow has no version', async () => {
    const read = answering(null, {})
    await settle()

    expect(read.state.value).toBe('ready')
    expect(read.graph.value).toBeNull()
    expect(read.number.value).toBeNull()
  })

  // Fails without: useNewest treating a version that cannot be read as none, and still opening.
  it('is ready with no graph when the version cannot be read', async () => {
    const read = answering(9, {})
    await settle()

    expect(read.state.value).toBe('ready')
    expect(read.graph.value).toBeNull()
    expect(read.number.value).toBeNull()
  })

  // Fails without: state staying loading until the reads are done.
  it('is loading before the answers come', () => {
    vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})))
    const read = effectScope().run(() => useNewest(() => ref('f').value))!

    expect(read.state.value).toBe('loading')
  })
})
